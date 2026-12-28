<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Person\Application\PublicPersonNames;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Read-only Chat message queries: pageable history (cursor and offset based) and
 * full-text search. Message rows, replies, attachments and reactions are hydrated
 * through the shared {@see ChatAccess::formatMessageRows()} helper.
 */
final readonly class ChatMessageQueryService
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatAccess $access,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listMessages(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');
        $this->access->assertRoomMember($identity, $orgId, $rid);
        if (isset($query['contextType']) || isset($query['contextId'])) {
            $this->access->assertContext($this->access->roomContext($orgId, $rid), $query);
        }

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $beforeSeq = isset($query['beforeSeq']) && is_numeric($query['beforeSeq']) ? (int) $query['beforeSeq'] : null;
        $afterSeq = isset($query['afterSeq']) && is_numeric($query['afterSeq']) ? (int) $query['afterSeq'] : null;
        if ($beforeSeq !== null && $beforeSeq <= 0) {
            $beforeSeq = null;
        }
        if ($afterSeq !== null && $afterSeq <= 0) {
            $afterSeq = null;
        }
        if ($beforeSeq !== null && $afterSeq !== null) {
            throw new HttpError(422, 'conflicting_message_cursors');
        }
        $rawAround = $query['aroundMessageId'] ?? null;
        $aroundMessageId = is_string($rawAround) && $rawAround !== ''
            ? Uuid::assertAny($rawAround, 'aroundMessageId') : null;

        $where = 'm.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = m.id AND md.person_id = CAST(:person AS uuid))';
        $params = [':room' => $rid, ':org' => $orgId, ':person' => $personId, ':limit' => $limit + 1, ':offset' => $offset];
        $baseWhere = $where;
        $baseParams = $params;
        $ascending = false;
        if ($aroundMessageId !== null || $beforeSeq !== null) {
            $around = $aroundMessageId !== null;
            $anchor = $around ? 'm.id = CAST(:anchor AS uuid)' : 'm.seq = :anchor';
            $target = $this->db->createCommand(
                "SELECT m.id::text, m.seq FROM chat.visible_messages m WHERE {$where} AND {$anchor}",
                [':anchor' => $aroundMessageId ?? $beforeSeq, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->queryOne();
            if (!is_array($target)) {
                throw new HttpError(404, 'message_not_found');
            }
            if ($around) {
                $target = $this->db->createCommand(
                    "SELECT m.id::text, m.seq FROM chat.visible_messages m
                     WHERE {$where} AND m.seq >= :targetSeq
                     ORDER BY m.seq ASC LIMIT 1 OFFSET :after",
                    [':targetSeq' => (int) $target['seq'], ':after' => intdiv($limit - 1, 2),
                        ':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryOne() ?: $this->db->createCommand(
                    "SELECT m.id::text, m.seq FROM chat.visible_messages m
                     WHERE {$where} ORDER BY m.seq DESC LIMIT 1",
                    [':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryOne();
            }
            if (!is_array($target)) {
                return ['items' => [], 'hasMore' => false, 'hasNewer' => false, 'offset' => 0];
            }
            $operator = $around ? '<=' : '<';
            $where .= " AND m.seq {$operator} :anchorSeq";
            $params[':anchorSeq'] = (int) $target['seq'];
            $params[':offset'] = 0;
        } elseif ($afterSeq !== null) {
            $where .= ' AND m.seq > :afterSeq';
            $params[':afterSeq'] = $afterSeq;
            $params[':offset'] = 0;
            $ascending = true;
        }

        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->createCommand(
            "SELECT
                m.id::text,
                m.room_id::text AS \"roomId\",
                m.seq, m.client_key AS \"clientKey\",
                m.sender_person_id::text AS \"senderPersonId\",
                COALESCE(sp.public_name, '') AS \"senderName\",
                CASE WHEN m.deleted_at IS NOT NULL THEN NULL ELSE m.body END AS body,
                m.kind,
                m.media_asset_id::text AS \"mediaAssetId\",
                m.reply_to_id::text AS \"replyToId\",
                m.forwarded_from_message_id::text AS \"forwardedFromMessageId\",
                m.forwarded_from_room_id::text AS \"forwardedFromRoomId\",
                m.metadata::text AS \"metadataJson\",
                m.edited_at::text AS \"editedAt\",
                m.deleted_at::text AS \"deletedAt\",
                m.deleted_for_all AS \"deletedForAll\",
                m.pinned_at::text AS \"pinnedAt\",
                m.created_at::text AS \"createdAt\",
                rm.body AS \"replyBody\",
                rm.sender_person_id::text AS \"replySenderPersonId\",
                EXISTS (
                    SELECT 1 FROM chat.delivery_receipts dr
                    WHERE dr.message_id = m.id AND dr.person_id <> m.sender_person_id AND dr.read_at IS NOT NULL
                ) OR EXISTS (
                    SELECT 1 FROM chat.members reader
                    WHERE reader.room_id = m.room_id AND reader.organization_id = m.organization_id
                      AND reader.person_id <> m.sender_person_id
                      AND (reader.last_read_at, COALESCE(reader.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))
                        >= (m.created_at, m.id)
                ) AS \"isReadByPeer\",
                EXISTS (
                    SELECT 1 FROM chat.members receiver
                    WHERE receiver.room_id = m.room_id AND receiver.organization_id = m.organization_id
                      AND receiver.person_id <> m.sender_person_id
                      AND (receiver.last_delivered_at, receiver.last_delivered_message_id) >= (m.created_at, m.id)
                ) AS \"isDeliveredToPeer\"
             FROM chat.visible_messages m
             LEFT JOIN (" . PublicPersonNames::SQL . ") sp ON sp.id = m.sender_person_id
             LEFT JOIN chat.visible_messages rm ON rm.id = m.reply_to_id
                AND rm.room_id = m.room_id AND rm.organization_id = m.organization_id AND rm.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = rm.id AND d.person_id = CAST(:person AS uuid))
             WHERE {$where}
             ORDER BY m.seq " . ($ascending ? 'ASC' : 'DESC') . "
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMoreRows = count($rows) > $limit;
        if ($hasMoreRows) {
            array_pop($rows);
        }
        if ($rows === []) {
            return ['items' => [], 'hasMore' => false, 'hasNewer' => false, 'offset' => $offset];
        }

        $seqs = array_map(static fn(array $r): int => (int) ($r['seq'] ?? 0), $rows);
        $firstSeq = min($seqs);
        $lastSeq = max($seqs);
        $edgeParams = $baseParams;
        unset($edgeParams[':limit'], $edgeParams[':offset']);
        $edge = $this->db->createCommand(
            "SELECT
                EXISTS(
                    SELECT 1 FROM chat.visible_messages m
                    WHERE {$baseWhere} AND m.seq < :firstSeq
                ) AS has_older,
                EXISTS(
                    SELECT 1 FROM chat.visible_messages m
                    WHERE {$baseWhere} AND m.seq > :lastSeq
                ) AS has_newer",
            [...$edgeParams, ':firstSeq' => $firstSeq, ':lastSeq' => $lastSeq],
        )->queryOne();
        $hasMore = is_array($edge) ? (bool) $edge['has_older'] : $hasMoreRows;
        $hasNewer = is_array($edge) ? (bool) $edge['has_newer'] : false;

        $msgIds = array_map(static fn(array $r): string => (string) $r['id'], $rows);
        $reactionsRows = $this->db->createCommand(
            'SELECT r.message_id::text AS "messageId", r.emoji, count(*)::int AS count,
                    bool_or(r.person_id = CAST(:person AS uuid)) AS reacted
             FROM chat.reactions r
             JOIN chat.messages m ON m.id = r.message_id
             WHERE m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
               AND r.organization_id = m.organization_id AND r.message_id = ANY(CAST(:messages AS uuid[]))
             GROUP BY r.message_id, r.emoji
             ORDER BY count DESC, r.emoji',
            [':room' => $rid, ':org' => $orgId, ':person' => $personId, ':messages' => '{' . implode(',', $msgIds) . '}'],
        )->queryAll();

        /** @var array<string, list<array{emoji: string, count: int, reacted: bool}>> $byMsg */
        $byMsg = [];
        /** @var array<string, mixed> $rr */
        foreach ($reactionsRows as $rr) {
            $mid = (string) ($rr['messageId'] ?? '');
            if ($mid !== '' && in_array($mid, $msgIds, true)) {
                $byMsg[$mid][] = [
                    'emoji' => (string) $rr['emoji'],
                    'count' => (int) $rr['count'],
                    'reacted' => (bool) $rr['reacted'],
                ];
            }
        }

        $items = $this->access->formatMessageRows($identity, $orgId, $rows, $byMsg);

        return ['items' => $items, 'hasMore' => $hasMore, 'hasNewer' => $hasNewer, 'offset' => $offset];
    }

    /** @return array<string, mixed> */
    public function searchMessages(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $queryText,
        ?string $roomId = null,
        array $query = [],
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $q = trim($queryText);
        if ($q === '') {
            return ['items' => [], 'hasMore' => false, 'offset' => 0];
        }
        $terms = [];
        foreach (preg_split('/\s+/u', $q) ?: [] as $term) {
            $clean = preg_replace('/[^\p{L}\p{N}]+/u', '', $term) ?? '';
            if ($clean !== '') {
                $terms[] = $clean . ':*';
            }
        }
        if ($terms === []) {
            return ['items' => [], 'hasMore' => false, 'offset' => 0];
        }

        $params = [':org' => $orgId, ':person' => $personId, ':tsquery' => implode(' & ', $terms)];
        $roomFilter = ' AND m.room_id = ANY(CAST(:visibleRooms AS uuid[]))';
        $params[':visibleRooms'] = $this->access->visibility->roomList($identity->accountId, $personId, [$orgId]);
        if ($roomId !== null && $roomId !== '') {
            $roomFilter .= ' AND m.room_id = CAST(:room AS uuid)';
            $params[':room'] = Uuid::assertAny($roomId, 'roomId');
        }

        $rawContextType = $query['contextType'] ?? null;
        $rawContextId = $query['contextId'] ?? null;
        $contextType = is_string($rawContextType) && trim($rawContextType) !== ''
            ? mb_substr(trim($rawContextType), 0, 40) : null;
        $contextId = is_string($rawContextId) && $rawContextId !== ''
            ? Uuid::assertAny($rawContextId, 'contextId') : null;
        if (($contextType === null) !== ($contextId === null)) {
            throw new HttpError(422, 'invalid_chat_context');
        }
        if ($contextType !== null) {
            $roomFilter .= ' AND r.context_type = :contextType AND r.context_id = CAST(:contextId AS uuid)';
            $params[':contextType'] = $contextType;
            $params[':contextId'] = $contextId;
        }
        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $params[':limit'] = $limit + 1;
        $params[':offset'] = $offset;

        $rows = $this->db->createCommand(
            "SELECT
                m.id::text, m.room_id::text AS \"roomId\", r.title AS \"roomTitle\", r.room_type AS \"roomType\",
                m.sender_person_id::text AS \"senderPersonId\",
                COALESCE(p.public_name, '') AS \"senderName\",
                m.body, m.kind, m.created_at::text AS \"createdAt\"
             FROM chat.visible_messages m
             JOIN chat.rooms r ON r.id = m.room_id AND r.organization_id = m.organization_id
             JOIN chat.active_members mem ON mem.room_id = r.id AND mem.person_id = CAST(:person AS uuid) AND mem.left_at IS NULL
             LEFT JOIN (" . PublicPersonNames::SQL . ") p ON p.id = m.sender_person_id
             WHERE m.organization_id = CAST(:org AS uuid)
               AND m.deleted_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = m.id AND md.person_id = CAST(:person AS uuid))
               AND to_tsvector('simple', COALESCE(m.body, '')) @@ to_tsquery('simple', :tsquery)
               {$roomFilter}
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        // Only resolve peers for direct rooms on this page, using the same scoped
        // directory as the room list. Named context threads keep their own title.
        $direct = [];
        foreach ($rows as $row) {
            if ($row['roomType'] === 'direct') {
                $direct[(string) $row['roomId']] = true;
            }
        }
        $names = [];
        if ($direct !== []) {
            $directory = $this->access->visibility->directory($identity->accountId, $personId, $orgId, array_keys($direct));
            foreach ($directory as $member) {
                if ($member['person'] !== $personId && $member['name'] !== '') {
                    $names[$member['room']] = $member['name'];
                }
            }
        }
        foreach ($rows as &$row) {
            $row['roomTitle'] = $names[(string) $row['roomId']] ?? $row['roomTitle'];
            unset($row['roomType']);
        }
        unset($row);
        return ['items' => $rows, 'hasMore' => $hasMore, 'offset' => $offset];
    }
}
