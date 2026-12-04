<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/**
 * Universal multi-tenant Chat Engine supporting direct, group, organization, and domain-context rooms,
 * editing, per-user/for-all deletion, forwarding, pinning, drafts sync, search, reactions, receipts, and Realtime delivery.
 */
final readonly class ChatService
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
        private ChatContextPolicyInterface $contextPolicy,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listRooms(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $tab = is_string($query['tab'] ?? null) ? $query['tab'] : 'all';
        $rawQ = $query['q'] ?? null;
        $search = is_string($rawQ) ? trim($rawQ) : '';
        $rawCtxType = $query['contextType'] ?? null;
        $contextType = is_string($rawCtxType) && $rawCtxType !== '' ? $rawCtxType : null;
        $rawCtxId = $query['contextId'] ?? null;
        $contextId = is_string($rawCtxId) && $rawCtxId !== ''
            ? RealtimeService::assertUuid($rawCtxId, 'contextId') : null;

        $where = 'r.organization_id = CAST(:org AS uuid) AND me.person_id = CAST(:person AS uuid) AND me.left_at IS NULL';
        $params = [':org' => $orgId, ':person' => $personId, ':limit' => $limit + 1, ':offset' => $offset];

        if ($tab === 'archived') {
            $where .= ' AND (me.archived_at IS NOT NULL OR r.archived_at IS NOT NULL)';
        } else {
            $where .= ' AND me.archived_at IS NULL AND r.archived_at IS NULL';
        }
        if (in_array($tab, ['direct', 'group', 'organization', 'context', 'support'], true)) {
            $where .= ' AND r.room_type = :roomType';
            $params[':roomType'] = $tab;
        }
        if ($contextType !== null) {
            $where .= ' AND r.context_type = :ctxType';
            $params[':ctxType'] = $contextType;
        }
        if ($contextId !== null) {
            $where .= ' AND r.context_id = CAST(:ctxId AS uuid)';
            $params[':ctxId'] = $contextId;
        }
        if ($search !== '') {
            $where .= " AND (
                r.title ILIKE :q
                OR EXISTS (
                    SELECT 1 FROM chat.active_members pm
                    JOIN core.persons pp ON pp.id = pm.person_id
                    WHERE pm.room_id = r.id AND pm.left_at IS NULL
                      AND (pp.display_name ILIKE :q OR pp.given_name ILIKE :q OR pp.family_name ILIKE :q)
                )
            )";
            $params[':q'] = '%' . $search . '%';
        }

        $unreadFilter = $tab === 'unread' ? ' AND unread.cnt > 0' : '';

        $rows = $this->db->createCommand(
            "SELECT
                r.id::text,
                r.room_type AS \"roomType\",
                r.title,
                r.title AS subject,
                r.description,
                r.context_type AS \"contextType\",
                r.context_id::text AS \"contextId\",
                r.pinned_message_id::text AS \"pinnedMessageId\",
                r.last_activity_at::text AS \"lastActivityAt\",
                r.created_at::text AS \"createdAt\",
                me.role AS \"myRole\",
                me.can_write AS \"canWrite\",
                me.muted_until::text AS \"mutedUntil\",
                me.archived_at::text AS \"archivedAt\",
                me.pinned_order AS \"pinnedOrder\",
                me.draft_text AS \"draftText\",
                me.draft_reply_to_id::text AS \"draftReplyToId\",
                COALESCE(mc.cnt, 0) AS \"memberCount\",
                peer.person_id AS \"peerPersonId\",
                peer.name AS \"peerName\",
                lm.body AS \"lastMessageBody\",
                lm.kind AS \"lastMessageKind\",
                lm.created_at AS \"lastMessageAt\",
                lm.sender_person_id AS \"lastMessageSenderId\",
                COALESCE(unread.cnt, 0) AS \"unreadCount\"
             FROM chat.rooms r
             JOIN chat.active_members me ON me.room_id = r.id AND me.organization_id = r.organization_id
             LEFT JOIN LATERAL (
                SELECT count(*)::int AS cnt
                FROM chat.active_members m2
                WHERE m2.room_id = r.id AND m2.left_at IS NULL
             ) mc ON true
             LEFT JOIN LATERAL (
                SELECT
                    p2.person_id::text AS person_id,
                    COALESCE(NULLIF(p.display_name, ''), CONCAT_WS(' ', p.given_name, p.family_name)) AS name
                FROM chat.active_members p2
                JOIN core.persons p ON p.id = p2.person_id
                WHERE p2.room_id = r.id AND p2.left_at IS NULL AND p2.person_id <> CAST(:person AS uuid)
                ORDER BY p2.joined_at ASC
                LIMIT 1
             ) peer ON true
             LEFT JOIN LATERAL (
                SELECT lm2.body, lm2.kind, lm2.created_at::text AS created_at, lm2.sender_person_id::text AS sender_person_id
                FROM chat.visible_messages lm2
                WHERE lm2.room_id = r.id
                  AND lm2.deleted_at IS NULL
                  AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = lm2.id AND md.person_id = CAST(:person AS uuid))
                ORDER BY lm2.created_at DESC, lm2.id DESC
                LIMIT 1
             ) lm ON true
             LEFT JOIN LATERAL (
                SELECT count(*)::int AS cnt
                FROM chat.visible_messages m
                WHERE m.room_id = r.id
                  AND m.deleted_at IS NULL
                  AND m.sender_person_id <> CAST(:person AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = m.id AND md.person_id = CAST(:person AS uuid))
                  AND (me.last_read_at IS NULL OR (m.created_at, m.id) > (me.last_read_at, COALESCE(me.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid)))
             ) unread ON true
             WHERE {$where} {$unreadFilter}
             ORDER BY (me.pinned_order IS NOT NULL) DESC, me.pinned_order ASC NULLS LAST, r.last_activity_at DESC, r.id DESC
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        // Batch hydrate peer online presence from Redis
        $peerIds = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            if (!empty($r['peerPersonId']) && is_string($r['peerPersonId'])) {
                $peerIds[] = $r['peerPersonId'];
            }
        }
        $presences = [];
        foreach ($this->realtime->getPresences($orgId, $peerIds) as $p) {
            $presences[$p['personId']] = $p;
        }
        foreach ($rows as &$r) {
            $rawPeer = $r['peerPersonId'] ?? null;
            $pid = is_string($rawPeer) ? $rawPeer : null;
            $r['peerPresence'] = $pid !== null && isset($presences[$pid])
                ? $presences[$pid]
                : ($pid !== null ? ['personId' => $pid, 'status' => 'offline', 'lastSeenAt' => null] : null);
        }
        unset($r);

        return ['items' => $rows, 'hasMore' => $hasMore, 'offset' => $offset];
    }

    /** @return array<string, mixed> */
    public function getRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $context = []): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');

        $room = $this->db->createCommand(
            'SELECT
                r.id::text, r.room_type AS "roomType", r.title, r.title AS subject, r.description,
                r.context_type AS "contextType", r.context_id::text AS "contextId",
                r.pinned_message_id::text AS "pinnedMessageId",
                r.last_activity_at::text AS "lastActivityAt", r.created_at::text AS "createdAt",
                me.role AS "myRole", me.can_write AS "canWrite",
                me.muted_until::text AS "mutedUntil", me.archived_at::text AS "archivedAt",
                me.pinned_order AS "pinnedOrder", me.draft_text AS "draftText",
                me.draft_reply_to_id::text AS "draftReplyToId"
             FROM chat.rooms r
             JOIN chat.active_members me ON me.room_id = r.id AND me.organization_id = r.organization_id
             WHERE r.id = CAST(:room AS uuid)
               AND r.organization_id = CAST(:org AS uuid)
               AND me.person_id = CAST(:person AS uuid)
               AND me.left_at IS NULL',
            [':room' => $rid, ':org' => $orgId, ':person' => $personId],
        )->queryOne();

        if (!is_array($room)) {
            throw new HttpError(404, 'room_not_found');
        }
        $this->assertContext($room, $context);

        $members = $this->db->createCommand(
            "SELECT
                m.person_id::text AS \"personId\",
                COALESCE(NULLIF(p.display_name, ''), NULLIF(CONCAT_WS(' ', p.given_name, p.family_name), ''), 'Member') AS name,
                m.role,
                m.can_write AS \"canWrite\",
                m.last_read_at::text AS \"lastReadAt\",
                m.joined_at::text AS \"joinedAt\"
             FROM chat.active_members m
             JOIN core.persons p ON p.id = m.person_id
             WHERE m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid)
               AND m.left_at IS NULL
             ORDER BY m.role = 'owner' DESC, name ASC",
            [':room' => $rid, ':org' => $orgId],
        )->queryAll();

        $presences = [];
        foreach ($this->realtime->getPresences($orgId, array_map(static fn(array $m): string => (string) $m['personId'], $members)) as $p) {
            $presences[$p['personId']] = $p;
        }
        foreach ($members as &$m) {
            $pid = (string) $m['personId'];
            $m['presence'] = $presences[$pid] ?? ['personId' => $pid, 'status' => 'offline', 'lastSeenAt' => null];
        }
        unset($m);

        $room['members'] = $members;
        $room['memberCount'] = count($members);
        if ($room['roomType'] === 'direct') {
            foreach ($members as $member) {
                if ($member['personId'] !== $personId) {
                    $room['peerPersonId'] = $member['personId'];
                    $room['peerName'] = $member['name'];
                    $room['peerPresence'] = $member['presence'];
                    break;
                }
            }
        }
        $room['pinnedMessage'] = null;
        if (!empty($room['pinnedMessageId'])) {
            $pinned = $this->db->createCommand(
                'SELECT id::text, sender_person_id::text AS "senderPersonId", body, kind, created_at::text AS "createdAt"
                 FROM chat.visible_messages message
                 WHERE message.id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND deleted_at IS NULL
                   AND NOT EXISTS (
                       SELECT 1 FROM chat.message_deletions d WHERE d.message_id = message.id
                       AND d.person_id = CAST(:person AS uuid)
                   )',
                [':id' => (string) $room['pinnedMessageId'], ':room' => $rid, ':person' => $personId],
            )->queryOne();
            if (is_array($pinned)) {
                $room['pinnedMessage'] = $pinned;
            }
        }

        return $room;
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function createRoom(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $roomType = is_string($input['roomType'] ?? null) ? $input['roomType'] : 'direct';
        if (!in_array($roomType, ['direct', 'group', 'organization', 'support', 'context'], true)) {
            throw new HttpError(422, 'invalid_room_type');
        }

        $requiredPerm = match ($roomType) {
            'direct', 'support', 'context' => 'chat.rooms.direct',
            'group' => 'chat.rooms.group',
            'organization' => 'chat.rooms.organization',
        };
        if (!$this->permissions->hasPermission($identity->accountId, $requiredPerm)) {
            throw new HttpError(403, 'access_denied');
        }

        $rawInputMembers = $input['memberPersonIds'] ?? null;
        /** @var list<mixed> $rawMembers */
        $rawMembers = is_array($rawInputMembers) ? array_values($rawInputMembers) : [];
        if (isset($input['recipientPersonId']) && is_string($input['recipientPersonId']) && $input['recipientPersonId'] !== '') {
            $rawMembers[] = $input['recipientPersonId'];
        }
        $memberPersonIds = [];
        foreach ($rawMembers as $mid) {
            $uuid = RealtimeService::assertUuid(is_scalar($mid) ? (string) $mid : '', 'memberPersonId');
            if ($uuid !== $personId) {
                $memberPersonIds[] = $uuid;
            }
        }
        $memberPersonIds = array_values(array_unique($memberPersonIds));

        if (in_array($roomType, ['direct', 'support', 'context'], true) && count($memberPersonIds) === 0) {
            throw new HttpError(422, 'recipient_required');
        }
        if ($roomType === 'direct' && count($memberPersonIds) !== 1) {
            throw new HttpError(422, 'direct_requires_one_recipient');
        }

        $rawCtxType = $input['contextType'] ?? null;
        $contextType = is_string($rawCtxType) && trim($rawCtxType) !== ''
            ? mb_substr(trim($rawCtxType), 0, 40) : null;
        $rawCtxId = $input['contextId'] ?? null;
        $contextId = is_string($rawCtxId) && $rawCtxId !== ''
            ? RealtimeService::assertUuid($rawCtxId, 'contextId') : null;

        if (($contextType === null) !== ($contextId === null) || ($roomType === 'context') !== ($contextType !== null)) {
            throw new HttpError(422, 'invalid_chat_context');
        }
        if (!$this->contextPolicy->canCreateRoomWith($identity, $orgId, $roomType, $memberPersonIds, $contextType, $contextId)) {
            throw new HttpError(403, 'chat_context_denied');
        }

        $title = trim((string) ($input['title'] ?? $input['subject'] ?? ''));
        if ($title === '') {
            $title = $roomType === 'organization' ? 'Organization channel' : 'Direct chat';
        }
        $title = mb_substr($title, 0, 180);
        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 10000);
        $initialBody = trim((string) ($input['body'] ?? $input['initialMessage'] ?? ''));
        if (mb_strlen($initialBody) > 10000) {
            throw new HttpError(422, 'message_too_long');
        }

        $allMembers = array_values(array_unique([$personId, ...$memberPersonIds]));
        // For org channels without explicit member list, enroll active org members (capped at 500)
        if ($roomType === 'organization' && count($allMembers) === 1 && !empty($input['includeAllOrgMembers'])) {
            $orgMembers = $this->db->createCommand(
                "SELECT person_id::text FROM core.organization_memberships
                 WHERE organization_id = CAST(:org AS uuid) AND status = 'active' LIMIT 500",
                [':org' => $orgId],
            )->queryColumn();
            foreach ($orgMembers as $om) {
                if (is_string($om)) {
                    $allMembers[] = $om;
                }
            }
            $allMembers = array_values(array_unique($allMembers));
        }

        $rawKey = $input['clientKey'] ?? null;
        $clientKey = is_string($rawKey) && trim($rawKey) !== '' ? mb_substr(trim($rawKey), 0, 128) : null;
        $roomId = '';
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (
            &$roomId,
            &$publishedEvents,
            $identity,
            $orgId,
            $personId,
            $roomType,
            $title,
            $description,
            $contextType,
            $contextId,
            $allMembers,
            $clientKey,
            $initialBody,
            $memberPersonIds,
            $input,
        ): void {
            $lockKey = null;
            if ($roomType === 'direct' && empty($input['forceNew'])) {
                $pair = [$personId, $memberPersonIds[0]];
                sort($pair, SORT_STRING);
                $lockKey = implode(':', $pair);
            } elseif ($clientKey !== null) {
                $lockKey = $personId . ':' . $clientKey;
            }
            if ($lockKey !== null) {
                $this->db->createCommand(
                    "SELECT pg_advisory_xact_lock(hashtextextended(:key, 22))",
                    [':key' => $orgId . ':' . $lockKey],
                )->queryScalar();
            }

            if ($clientKey !== null) {
                $existing = $this->db->createCommand(
                    'SELECT id::text FROM chat.rooms WHERE organization_id = CAST(:org AS uuid)
                       AND created_by_person_id = CAST(:person AS uuid) AND client_key = :key',
                    [':org' => $orgId, ':person' => $personId, ':key' => $clientKey],
                )->queryScalar();
                if (is_string($existing)) {
                    $roomId = $existing;
                    return;
                }
            }

            if ($roomType === 'direct' && empty($input['forceNew'])) {
                $existing = $this->db->createCommand(
                    "SELECT r.id::text FROM chat.rooms r
                     JOIN chat.active_members actor ON actor.room_id = r.id AND actor.person_id = CAST(:actor AS uuid) AND actor.left_at IS NULL
                     JOIN chat.active_members peer ON peer.room_id = r.id AND peer.person_id = CAST(:peer AS uuid) AND peer.left_at IS NULL
                     WHERE r.organization_id = CAST(:org AS uuid) AND r.room_type = 'direct' AND r.archived_at IS NULL
                       AND (SELECT count(*) FROM chat.active_members m WHERE m.room_id = r.id AND m.left_at IS NULL) = 2
                     ORDER BY r.last_activity_at DESC LIMIT 1",
                    [':org' => $orgId, ':actor' => $personId, ':peer' => $memberPersonIds[0]],
                )->queryScalar();
                if (is_string($existing)) {
                    $roomId = $existing;
                    if ($initialBody !== '') {
                        array_push($publishedEvents, ...$this->persistMessage($identity, $orgId, $roomId, ['body' => $initialBody, 'clientKey' => $clientKey])['events']);
                    }
                    return;
                }
            }

            $roomId = (string) $this->db->createCommand(
                'INSERT INTO chat.rooms (
                    organization_id, room_type, title, description, context_type, context_id,
                    created_by_person_id, created_by_account_id, last_activity_at, client_key
                 ) VALUES (
                    CAST(:org AS uuid), :type, :title, :desc, :ctxType, CAST(:ctxId AS uuid),
                    CAST(:creatorPerson AS uuid), CAST(:creatorAccount AS uuid), now(), :clientKey
                 ) RETURNING id::text',
                [
                    ':org' => $orgId,
                    ':type' => $roomType,
                    ':title' => $title,
                    ':desc' => $description,
                    ':ctxType' => $contextType,
                    ':ctxId' => $contextId,
                    ':creatorPerson' => $personId,
                    ':creatorAccount' => $identity->accountId,
                    ':clientKey' => $clientKey,
                ],
            )->queryScalar();

            $pgMembers = '{' . implode(',', $allMembers) . '}';
            $this->db->createCommand(
                "INSERT INTO chat.members (room_id, organization_id, person_id, role, can_write)
                 SELECT CAST(:room AS uuid), CAST(:org AS uuid), person_id,
                        CASE WHEN person_id = CAST(:owner AS uuid) THEN 'owner' ELSE 'member' END, true
                 FROM unnest(CAST(:members AS uuid[])) AS people(person_id)",
                [':room' => $roomId, ':org' => $orgId, ':owner' => $personId, ':members' => $pgMembers],
            )->execute();

            $specs = [];
            foreach ($allMembers as $memberPid) {
                $specs[] = [
                    'organizationId' => $orgId,
                    'channel' => 'user:' . $memberPid,
                    'eventType' => 'chat.room.created',
                    'payload' => [
                        'roomId' => $roomId,
                        'roomType' => $roomType,
                        'title' => $title,
                        'contextType' => $contextType,
                        'contextId' => $contextId,
                    ],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $personId,
                    'targetPersonIds' => [$memberPid],
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $roomId,
                ];
            }
            $publishedEvents = $this->realtime->publishBatch($specs);
            if ($initialBody !== '') {
                array_push($publishedEvents, ...$this->persistMessage($identity, $orgId, $roomId, ['body' => $initialBody, 'clientKey' => $clientKey])['events']);
            }
        });

        $this->pushAfterCommit($publishedEvents);

        return $this->getRoom($identity, $orgId, $roomId);
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listMessages(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $query = []): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->assertRoomMember($orgId, $rid, $personId);
        if (isset($query['contextType']) || isset($query['contextId'])) {
            $this->assertContext($this->roomContext($orgId, $rid), $query);
        }

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $beforeSeq = isset($query['beforeSeq']) && is_numeric($query['beforeSeq']) ? (int) $query['beforeSeq'] : null;
        $rawAround = $query['aroundMessageId'] ?? null;
        $aroundMessageId = is_string($rawAround) && $rawAround !== ''
            ? RealtimeService::assertUuid($rawAround, 'aroundMessageId') : null;

        $where = 'm.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = m.id AND md.person_id = CAST(:person AS uuid))';
        $params = [':room' => $rid, ':org' => $orgId, ':person' => $personId, ':limit' => $limit + 1, ':offset' => $offset];
        if ($aroundMessageId !== null || ($beforeSeq !== null && $beforeSeq > 0)) {
            $around = $aroundMessageId !== null;
            $anchor = $around ? 'm.id = CAST(:anchor AS uuid)' : 'm.seq = :anchor';
            $target = $this->db->createCommand(
                "SELECT m.id::text, m.created_at::text AS at FROM chat.visible_messages m WHERE {$where} AND {$anchor}",
                [':anchor' => $aroundMessageId ?? $beforeSeq, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->queryOne();
            if (!is_array($target)) {
                throw new HttpError(404, 'message_not_found');
            }
            if ($around) {
                $target = $this->db->createCommand(
                    "SELECT m.id::text, m.created_at::text AS at FROM chat.visible_messages m
                     WHERE {$where} AND (m.created_at, m.id) >= (CAST(:at AS timestamptz), CAST(:message AS uuid))
                     ORDER BY m.created_at, m.id LIMIT 1 OFFSET :after",
                    [':at' => $target['at'], ':message' => $target['id'], ':after' => intdiv($limit - 1, 2),
                        ':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryOne() ?: $this->db->createCommand(
                    "SELECT m.id::text, m.created_at::text AS at FROM chat.visible_messages m
                     WHERE {$where} ORDER BY m.created_at DESC, m.id DESC LIMIT 1",
                    [':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryOne();
            }
            if (!is_array($target)) {
                return ['items' => [], 'hasMore' => false, 'offset' => 0];
            }
            $operator = $around ? '<=' : '<';
            $where .= " AND (m.created_at, m.id) {$operator} (CAST(:at AS timestamptz), CAST(:anchorId AS uuid))";
            $params[':at'] = $target['at'];
            $params[':anchorId'] = $target['id'];
            $params[':offset'] = 0;
        }

        $rows = $this->db->createCommand(
            "SELECT
                m.id::text,
                m.room_id::text AS \"roomId\",
                m.seq, m.client_key AS \"clientKey\",
                m.sender_person_id::text AS \"senderPersonId\",
                COALESCE(NULLIF(sp.display_name, ''), NULLIF(CONCAT_WS(' ', sp.given_name, sp.family_name), ''), 'User') AS \"senderName\",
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
                ma.kind AS \"mediaKind\",
                ma.original_name AS \"mediaName\",
                COALESCE(ma.verified_mime, ma.original_mime) AS \"mediaMime\",
                ma.size_bytes AS \"mediaSize\",
                ma.duration_seconds AS \"mediaDuration\",
                ma.status AS \"mediaStatus\",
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
             LEFT JOIN core.persons sp ON sp.id = m.sender_person_id
             LEFT JOIN media.assets ma ON ma.id = m.media_asset_id
             LEFT JOIN chat.visible_messages rm ON rm.id = m.reply_to_id
                AND rm.room_id = m.room_id AND rm.organization_id = m.organization_id AND rm.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = rm.id AND d.person_id = CAST(:person AS uuid))
             WHERE {$where}
             ORDER BY m.created_at DESC, m.id DESC
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        if ($rows === []) {
            return ['items' => [], 'hasMore' => false, 'offset' => $offset];
        }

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

        $items = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $items[] = $this->formatMessageRow($row, $byMsg[(string) $row['id']] ?? []);
        }

        return ['items' => $items, 'hasMore' => $hasMore, 'offset' => $offset];
    }

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function sendMessage(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $result = $this->persistMessage($identity, $organizationId, $roomId, $input);
        $this->pushAfterCommit($result['events']);
        return $result['message'];
    }

    /**
     * @param array<string, mixed> $input
     * @return array{message: array<string, mixed>, events: list<RealtimeEvent>}
     */
    private function persistMessage(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $member = $this->assertRoomMember($orgId, $rid, $personId);

        if (!$member['canWrite']) {
            throw new HttpError(403, 'room_read_only');
        }

        $rawKind = $input['kind'] ?? null;
        $kind = is_string($rawKind) && trim($rawKind) !== '' ? trim($rawKind) : 'text';
        $allowedKinds = ['text', 'voice', 'video_note', 'video', 'audio', 'image', 'file', 'activity_card', 'assessment_card', 'homework_card', 'poll', 'system'];
        if (!in_array($kind, $allowedKinds, true)) {
            throw new HttpError(422, 'invalid_message_kind');
        }

        $rawBody = $input['body'] ?? null;
        $body = is_string($rawBody) ? trim($rawBody) : null;
        if ($body === '') {
            $body = null;
        }
        $rawMediaId = $input['mediaAssetId'] ?? null;
        $mediaAssetId = is_string($rawMediaId) && $rawMediaId !== ''
            ? RealtimeService::assertUuid($rawMediaId, 'mediaAssetId') : null;
        $rawReplyId = $input['replyToId'] ?? null;
        $replyToId = is_string($rawReplyId) && $rawReplyId !== ''
            ? RealtimeService::assertUuid($rawReplyId, 'replyToId') : null;
        $rawFwdId = $input['forwardedFromMessageId'] ?? null;
        $forwardedMsgId = is_string($rawFwdId) && $rawFwdId !== ''
            ? RealtimeService::assertUuid($rawFwdId, 'forwardedFromMessageId') : null;
        $rawCk = $input['clientKey'] ?? null;
        $clientKey = is_string($rawCk) && trim($rawCk) !== ''
            ? mb_substr(trim($rawCk), 0, 128) : null;

        /** @var array<string, mixed> $metadata */
        $metadata = is_array($input['metadata'] ?? null) ? $input['metadata'] : [];
        unset($metadata['playbackUrl'], $metadata['streamUrl'], $metadata['url'], $metadata['clientKey']);
        if ($metadata !== [] && (array_is_list($metadata) || strlen(json_encode($metadata, JSON_THROW_ON_ERROR)) > 16384)) {
            throw new HttpError(422, 'invalid_message_metadata');
        }

        $forwardedMediaId = null;
        if ($forwardedMsgId !== null) {
            $src = $this->db->createCommand(
                'SELECT m.id::text, m.room_id::text AS "roomId", m.body, m.kind, m.media_asset_id::text AS "mediaAssetId",
                        m.metadata::text AS "metadataJson"
                 FROM chat.visible_messages m
                 JOIN chat.active_members srcm ON srcm.room_id = m.room_id AND srcm.person_id = CAST(:person AS uuid) AND srcm.left_at IS NULL
                 WHERE m.id = CAST(:id AS uuid) AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
                   AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid))',
                [':id' => $forwardedMsgId, ':org' => $orgId, ':person' => $personId],
            )->queryOne();
            if (!is_array($src)) {
                throw new HttpError(404, 'forwarded_message_not_found');
            }
            $rawSrcBody = $src['body'] ?? null;
            if ($body === null && is_string($rawSrcBody) && $rawSrcBody !== '') {
                $body = $rawSrcBody;
            }
            $forwardedMediaId = is_string($src['mediaAssetId'] ?? null) ? $src['mediaAssetId'] : null;
            if ($mediaAssetId === null && $forwardedMediaId !== null) {
                $mediaAssetId = $forwardedMediaId;
                $kind = (string) ($src['kind'] ?? $kind);
            }
            $forwardedRoomId = (string) $src['roomId'];
        } else {
            $forwardedRoomId = null;
        }

        $cardKinds = ['activity_card', 'assessment_card', 'homework_card', 'poll', 'system'];
        if ($body === null && $mediaAssetId === null && !in_array($kind, $cardKinds, true)) {
            throw new HttpError(422, 'empty_message');
        }
        $bodyText = is_string($body) ? $body : null;
        if ($bodyText !== null && mb_strlen($bodyText) > 10000) {
            throw new HttpError(422, 'message_too_long');
        }
        $body = $bodyText;

        if ($mediaAssetId !== null && $mediaAssetId !== $forwardedMediaId) {
            $mediaValid = $this->db->createCommand(
                "SELECT 1 FROM media.assets
                 WHERE id = CAST(:mId AS uuid)
                   AND organization_id = CAST(:org AS uuid)
                   AND owner_person_id = CAST(:person AS uuid)
                   AND status = 'READY'",
                [':mId' => $mediaAssetId, ':org' => $orgId, ':person' => $personId],
            )->queryScalar();
            if ($mediaValid === false) {
                throw new HttpError(403, 'media_asset_unavailable');
            }
        }

        if ($replyToId !== null) {
            $replyExists = $this->db->createCommand(
                'SELECT 1 FROM chat.visible_messages m WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid)
                   AND m.deleted_at IS NULL AND NOT EXISTS (
                     SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid)
                   )',
                [':id' => $replyToId, ':room' => $rid, ':person' => $personId],
            )->queryScalar();
            if ($replyExists === false) {
                throw new HttpError(404, 'reply_target_not_found');
            }
        }

        $formatted = null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (
            &$formatted,
            &$publishedEvents,
            $identity,
            $orgId,
            $rid,
            $personId,
            $body,
            $clientKey,
            $kind,
            $mediaAssetId,
            $replyToId,
            $forwardedMsgId,
            $forwardedRoomId,
            $metadata,
        ): void {
            // Serialize sends with membership changes and concurrent retries in this room.
            $this->db->createCommand(
                'SELECT id FROM chat.rooms WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
                [':room' => $rid, ':org' => $orgId],
            )->queryScalar();
            $membership = $this->assertRoomMember($orgId, $rid, $personId);
            if (!$membership['canWrite']) {
                throw new HttpError(403, 'room_read_only');
            }
            if ($clientKey !== null) {
                $existing = $this->db->createCommand(
                    'SELECT id::text FROM chat.messages
                     WHERE room_id = CAST(:room AS uuid) AND sender_person_id = CAST(:person AS uuid) AND client_key = :ck',
                    [':room' => $rid, ':person' => $personId, ':ck' => $clientKey],
                )->queryScalar();
                if (is_string($existing)) {
                    $formatted = $this->fetchSingleMessage($orgId, $rid, $personId, $existing);
                    return;
                }
            }

            $inserted = $this->db->createCommand(
                'INSERT INTO chat.messages (
                    room_id, organization_id, sender_person_id, sender_account_id, kind, body,
                    media_asset_id, reply_to_id, forwarded_from_message_id, forwarded_from_room_id,
                    metadata, client_key, created_at
                ) VALUES (
                    CAST(:room AS uuid), CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), :kind, :body,
                    CAST(:media AS uuid), CAST(:reply AS uuid), CAST(:fwdMsg AS uuid), CAST(:fwdRoom AS uuid),
                    CAST(:meta AS jsonb), :ck, clock_timestamp()
                ) RETURNING id::text, seq, created_at::text AS "createdAt"',
                [
                    ':room' => $rid,
                    ':org' => $orgId,
                    ':person' => $personId,
                    ':account' => $identity->accountId,
                    ':kind' => $kind,
                    ':body' => $body,
                    ':media' => $mediaAssetId,
                    ':reply' => $replyToId,
                    ':fwdMsg' => $forwardedMsgId,
                    ':fwdRoom' => $forwardedRoomId,
                    ':meta' => $metadata === [] ? '{}' : json_encode($metadata, JSON_THROW_ON_ERROR),
                    ':ck' => $clientKey,
                ],
            )->queryOne();

            if (!is_array($inserted)) {
                throw new \RuntimeException('Failed to insert chat message.');
            }
            $insertedId = (string) $inserted['id'];

            if ($mediaAssetId === null && $replyToId === null) {
                $senderNameRaw = $this->db->createCommand(
                    "SELECT COALESCE(NULLIF(display_name, ''), NULLIF(CONCAT_WS(' ', given_name, family_name), ''), 'User')
                     FROM core.persons WHERE id = CAST(:person AS uuid)",
                    [':person' => $personId],
                )->queryScalar();
                $senderName = is_string($senderNameRaw) && $senderNameRaw !== '' ? $senderNameRaw : 'User';
                $formatted = [
                    'id' => $insertedId,
                    'roomId' => $rid,
                    'clientKey' => $clientKey,
                    'seq' => (int) ($inserted['seq'] ?? 0),
                    'senderPersonId' => $personId,
                    'senderName' => $senderName,
                    'body' => $body,
                    'kind' => $kind,
                    'mediaAssetId' => null,
                    'replyToId' => null,
                    'forwardedFromMessageId' => $forwardedMsgId,
                    'forwardedFromRoomId' => $forwardedRoomId,
                    'editedAt' => null,
                    'deletedAt' => null,
                    'deletedForAll' => false,
                    'pinnedAt' => null,
                    'createdAt' => (string) ($inserted['createdAt'] ?? ''),
                    'isReadByPeer' => false,
                    'reactions' => [],
                    'media' => null,
                    'replyTo' => null,
                    'metadata' => $metadata,
                ];
            } else {
                $formatted = $this->fetchSingleMessage($orgId, $rid, $personId, $insertedId);
            }

            $this->db->createCommand(
                'UPDATE chat.members SET draft_text = NULL, draft_reply_to_id = NULL, draft_updated_at = NULL
                 WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)
                   AND (draft_text IS NOT NULL OR draft_reply_to_id IS NOT NULL)',
                [':room' => $rid, ':person' => $personId],
            )->execute();

            $roomMeta = $this->db->createCommand(
                'SELECT title AS "roomTitle" FROM chat.rooms
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':room' => $rid, ':org' => $orgId],
            )->queryScalar();
            $roomTitle = is_string($roomMeta) && $roomMeta !== '' ? $roomMeta : 'New message';

            $peerRows = $this->db->createCommand(
                'SELECT person_id::text, muted_until > clock_timestamp() AS muted
                 FROM chat.active_members
                 WHERE room_id = CAST(:room AS uuid)
                   AND organization_id = CAST(:org AS uuid) AND person_id <> CAST(:person AS uuid)',
                [':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->queryAll();

            $peerIds = [];
            $notified = [];
            foreach ($peerRows as $peer) {
                $id = (string) $peer['person_id'];
                $peerIds[] = $id;
                if (!(bool) $peer['muted']) {
                    $notified[] = $id;
                }
            }

            $eventSpecs = [
                [
                    'organizationId' => $orgId,
                    'channel' => 'room:' . $rid,
                    'eventType' => 'chat.message.created',
                    'payload' => ['roomId' => $rid, 'message' => $formatted],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $personId,
                    'targetPersonIds' => null,
                    'aggregateType' => 'chat_message',
                    'aggregateId' => $insertedId,
                ],
            ];
            foreach ($peerIds as $peerId) {
                $eventSpecs[] = [
                    'organizationId' => $orgId,
                    'channel' => 'user:' . $peerId,
                    'eventType' => 'chat.room.updated',
                    'payload' => [
                        'roomId' => $rid,

                    ],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $personId,
                    'targetPersonIds' => [$peerId],
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $rid,
                ];
            }
            $publishedEvents = $this->realtime->publishBatch($eventSpecs);

            if ($notified !== []) {
                $previewText = $body !== null ? mb_substr($body, 0, 140) : '[' . $kind . ']';
                $notifEvents = $this->notifications->notifyRoomMessage($orgId, $notified, $rid, $insertedId, $personId, $roomTitle, $previewText);
                foreach ($notifEvents as $ne) {
                    $publishedEvents[] = $ne;
                }
            }

            // Update room summary last to minimize exclusive row lock hold time on chat.rooms
            $this->db->createCommand(
                'UPDATE chat.rooms SET last_activity_at = now(), last_message_id = CAST(:mid AS uuid), updated_at = now()
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':mid' => $insertedId, ':room' => $rid, ':org' => $orgId],
            )->execute();
        });

        return ['message' => $formatted ?? [], 'events' => $publishedEvents];
    }

    /** @return array<string, mixed> */
    public function editMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $newBody,
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $this->assertRoomMember($orgId, $rid, $personId);

        $trimmed = trim($newBody);
        if ($trimmed === '' || mb_strlen($trimmed) > 10000) {
            throw new HttpError(422, 'invalid_message_body');
        }

        $updated = null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$updated, &$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $trimmed): void {
            $existing = $this->db->createCommand(
                'SELECT sender_person_id::text AS "senderPersonId", body, deleted_at
                 FROM chat.visible_messages message
                 WHERE message.id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                 FOR UPDATE',
                [':id' => $mid, ':room' => $rid, ':org' => $orgId],
            )->queryOne();

            if (!is_array($existing) || $existing['deleted_at'] !== null) {
                throw new HttpError(404, 'message_not_found');
            }
            if ((string) $existing['senderPersonId'] !== $personId) {
                throw new HttpError(403, 'cannot_edit_foreign_message');
            }

            $this->db->createCommand(
                'INSERT INTO chat.message_edits (message_id, editor_person_id, previous_body, new_body)
                 VALUES (CAST(:mid AS uuid), CAST(:person AS uuid), :prev, :next)',
                [':mid' => $mid, ':person' => $personId, ':prev' => $existing['body'], ':next' => $trimmed],
            )->execute();

            $this->db->createCommand(
                'UPDATE chat.messages SET body = :body, edited_at = now(), updated_at = now()
                 WHERE id = CAST(:mid AS uuid)',
                [':body' => $trimmed, ':mid' => $mid],
            )->execute();

            $updated = $this->fetchSingleMessage($orgId, $rid, $personId, $mid);
            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.message.updated',
                payload: ['roomId' => $rid, 'message' => $updated],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_message',
                aggregateId: $mid,
            );
        });

        $this->pushAfterCommit($publishedEvents);
        return $updated ?? [];
    }

    /** @return array{deleted: true, mode: string} */
    public function deleteMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $mode = 'for_me',
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $member = $this->assertRoomMember($orgId, $rid, $personId);
        $deleteMode = $mode === 'for_all' ? 'for_all' : 'for_me';

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $member, $deleteMode): void {
            $msg = $this->db->createCommand(
                'SELECT sender_person_id::text AS "senderPersonId" FROM chat.visible_messages message
                 WHERE message.id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':id' => $mid, ':room' => $rid, ':org' => $orgId],
            )->queryOne();
            if (!is_array($msg)) {
                throw new HttpError(404, 'message_not_found');
            }

            if ($deleteMode === 'for_all') {
                $isModerator = in_array($member['role'], ['owner', 'admin', 'moderator'], true);
                if ((string) $msg['senderPersonId'] !== $personId && !$isModerator) {
                    throw new HttpError(403, 'cannot_delete_for_all');
                }
                $this->db->createCommand(
                    'UPDATE chat.messages SET deleted_at = now(), deleted_for_all = true, body = NULL, updated_at = now()
                     WHERE id = CAST(:mid AS uuid)',
                    [':mid' => $mid],
                )->execute();
                $publishedEvents[] = $this->realtime->publish(
                    organizationId: $orgId,
                    channel: 'room:' . $rid,
                    eventType: 'chat.message.deleted',
                    payload: ['roomId' => $rid, 'messageId' => $mid, 'mode' => 'for_all'],
                    actorAccountId: $identity->accountId,
                    actorPersonId: $personId,
                    aggregateType: 'chat_message',
                    aggregateId: $mid,
                );
            } else {
                $this->db->createCommand(
                    'INSERT INTO chat.message_deletions (message_id, person_id) VALUES (CAST(:mid AS uuid), CAST(:person AS uuid))
                     ON CONFLICT (message_id, person_id) DO NOTHING',
                    [':mid' => $mid, ':person' => $personId],
                )->execute();
                $publishedEvents[] = $this->realtime->publish(
                    organizationId: $orgId,
                    channel: 'user:' . $personId,
                    eventType: 'chat.message.deleted',
                    payload: ['roomId' => $rid, 'messageId' => $mid, 'mode' => 'for_me'],
                    actorAccountId: $identity->accountId,
                    actorPersonId: $personId,
                    targetPersonIds: [$personId],
                    aggregateType: 'chat_message',
                    aggregateId: $mid,
                );
            }
        });

        $this->pushAfterCommit($publishedEvents);
        return ['deleted' => true, 'mode' => $deleteMode];
    }

    /** @return array{reacted: bool, reactions: list<array{emoji: string, count: int, reacted: bool}>} */
    public function toggleReaction(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $messageId,
        string $emoji,
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $mid = RealtimeService::assertUuid($messageId, 'messageId');
        $this->assertRoomMember($orgId, $rid, $personId);

        $cleanEmoji = trim($emoji);
        if ($cleanEmoji === '' || mb_strlen($cleanEmoji) > 16) {
            throw new HttpError(422, 'invalid_emoji');
        }

        $result = ['reacted' => false, 'reactions' => []];
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$result, &$publishedEvents, $identity, $orgId, $rid, $mid, $personId, $cleanEmoji): void {
            $existsMsg = $this->db->createCommand(
                'SELECT 1 FROM chat.messages WHERE id = CAST(:id AS uuid) AND room_id = CAST(:room AS uuid) AND deleted_at IS NULL',
                [':id' => $mid, ':room' => $rid],
            )->queryScalar();
            if ($existsMsg === false) {
                throw new HttpError(404, 'message_not_found');
            }

            $existing = $this->db->createCommand(
                'SELECT id::text FROM chat.reactions WHERE message_id = CAST(:mid AS uuid) AND person_id = CAST(:person AS uuid) AND emoji = :emoji',
                [':mid' => $mid, ':person' => $personId, ':emoji' => $cleanEmoji],
            )->queryScalar();

            if (is_string($existing)) {
                $this->db->createCommand('DELETE FROM chat.reactions WHERE id = CAST(:id AS uuid)', [':id' => $existing])->execute();
                $reacted = false;
            } else {
                $this->db->createCommand(
                    'INSERT INTO chat.reactions (message_id, organization_id, person_id, emoji)
                     VALUES (CAST(:mid AS uuid), CAST(:org AS uuid), CAST(:person AS uuid), :emoji)',
                    [':mid' => $mid, ':org' => $orgId, ':person' => $personId, ':emoji' => $cleanEmoji],
                )->execute();
                $reacted = true;
            }

            $rows = $this->db->createCommand(
                'SELECT emoji, count(*)::int AS count, bool_or(person_id = CAST(:person AS uuid)) AS reacted
                 FROM chat.reactions WHERE message_id = CAST(:mid AS uuid) GROUP BY emoji ORDER BY count DESC, emoji',
                [':mid' => $mid, ':person' => $personId],
            )->queryAll();

            $reactions = array_map(static fn(array $r): array => [
                'emoji' => (string) $r['emoji'],
                'count' => (int) $r['count'],
                'reacted' => (bool) $r['reacted'],
            ], $rows);

            $result = ['reacted' => $reacted, 'reactions' => $reactions];
            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.reaction.updated',
                payload: ['roomId' => $rid, 'messageId' => $mid, 'reactions' => $reactions, 'actorPersonId' => $personId],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_message',
                aggregateId: $mid,
            );
        });

        $this->pushAfterCommit($publishedEvents);
        return $result;
    }

    /** @return array{read: true, lastReadMessageId: ?string} */
    public function markRead(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $lastSeenMessageId = null,
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->assertRoomMember($orgId, $rid, $personId);

        $msgId = $lastSeenMessageId !== null && $lastSeenMessageId !== ''
            ? RealtimeService::assertUuid($lastSeenMessageId, 'lastSeenMessageId') : null;

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $personId, &$msgId): void {
            $params = [':room' => $rid, ':org' => $orgId, ':person' => $personId];
            $targetFilter = '';
            if ($msgId !== null) {
                $targetFilter = 'AND m.id = CAST(:message AS uuid)';
                $params[':message'] = $msgId;
            }
            $target = $this->db->createCommand(
                "SELECT m.id::text, m.created_at::text AS \"createdAt\" FROM chat.visible_messages m
                 WHERE m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)
                   AND m.deleted_at IS NULL {$targetFilter}
                   AND NOT EXISTS (
                       SELECT 1 FROM chat.message_deletions d
                       WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid)
                   )
                 ORDER BY m.created_at DESC, m.id DESC LIMIT 1",
                $params,
            )->queryOne();
            if (!is_array($target)) {
                if ($msgId !== null) {
                    throw new HttpError(404, 'message_not_found');
                }
                return;
            }
            $msgId = (string) $target['id'];
            $at = (string) $target['createdAt'];
            $advanced = $this->db->createCommand(
                "UPDATE chat.members SET last_read_message_id = CAST(:mid AS uuid), last_read_at = CAST(:at AS timestamptz)
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid) AND left_at IS NULL
                   AND (last_read_at IS NULL OR
                       (last_read_at, COALESCE(last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))
                       < (CAST(:at AS timestamptz), CAST(:mid AS uuid)))",
                [':room' => $rid, ':org' => $orgId, ':person' => $personId, ':mid' => $msgId, ':at' => $at],
            )->execute();
            if ($advanced === 0) {
                return;
            }

            $invalidation = $this->notifications->markRoomRead($orgId, $personId, $rid, $msgId, $at);
            if ($invalidation !== null) {
                $publishedEvents[] = $invalidation;
            }

            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.read',
                payload: ['roomId' => $rid, 'personId' => $personId, 'lastReadMessageId' => $msgId, 'lastReadAt' => $at],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_room',
                aggregateId: $rid,
            );
        });

        $this->pushAfterCommit($publishedEvents);
        return ['read' => true, 'lastReadMessageId' => $msgId];
    }

    /** Records the newest message received by this client using a monotonic per-member cursor. */
    public function acknowledgeDelivery(AuthenticatedIdentity $identity, string $organizationId, string $roomId, string $messageId): array
    {
        $person = $this->assertAccess($identity, $organizationId, 'chat.use');
        $org = RealtimeService::assertUuid($organizationId, 'organizationId');
        $room = RealtimeService::assertUuid($roomId, 'roomId');
        $message = RealtimeService::assertUuid($messageId, 'messageId');
        $this->assertRoomMember($org, $room, $person);
        $changed = $this->db->createCommand(
            'UPDATE chat.members member
             SET last_delivered_at = m.created_at, last_delivered_message_id = m.id
             FROM chat.visible_messages m
             WHERE m.id = CAST(:message AS uuid) AND m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
               AND member.room_id = m.room_id AND member.organization_id = m.organization_id
               AND member.person_id = CAST(:person AS uuid) AND member.left_at IS NULL
               AND NOT EXISTS (
                   SELECT 1 FROM chat.message_deletions d WHERE d.message_id = m.id AND d.person_id = member.person_id
               )
               AND (member.last_delivered_at IS NULL OR
                   (member.last_delivered_at, member.last_delivered_message_id) < (m.created_at, m.id))
             RETURNING m.created_at::text',
            [':message' => $message, ':org' => $org, ':room' => $room, ':person' => $person],
        )->queryScalar();
        if (is_string($changed)) {
            $this->realtime->publish(
                organizationId: $org,
                channel: 'room:' . $room,
                eventType: 'chat.delivered',
                payload: ['roomId' => $room, 'personId' => $person, 'lastDeliveredMessageId' => $message, 'lastDeliveredAt' => $changed],
                actorAccountId: $identity->accountId,
                actorPersonId: $person,
                aggregateType: 'chat_room',
                aggregateId: $room,
            );
        }
        return ['acknowledged' => true];
    }

    /** @return array{roomId: string, pinnedMessageId: ?string, previousPinnedMessageId: ?string} */
    public function pinMessage(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        ?string $messageId,
        ?array $expected = null,
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');

        $mid = $messageId !== null && $messageId !== '' ? RealtimeService::assertUuid($messageId, 'messageId') : null;
        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $previous = $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $personId, $mid, $expected): ?string {
            $room = $this->db->createCommand(
                'SELECT pinned_message_id::text AS pinned FROM chat.rooms
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
                [':room' => $rid, ':org' => $orgId],
            )->queryOne();
            $this->assertRoomMember($orgId, $rid, $personId);
            if (!is_array($room)) {
                throw new HttpError(404, 'room_not_found');
            }
            $previous = is_string($room['pinned']) ? $room['pinned'] : null;
            if ($expected !== null && $previous !== ($expected['pinnedMessageId'] ?? null)) {
                throw new HttpError(409, 'operation_conflict');
            }
            if ($mid !== null) {
                $exists = $this->db->createCommand(
                    'SELECT 1 FROM chat.visible_messages m WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid)
                       AND m.organization_id = CAST(:org AS uuid) AND m.deleted_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d
                           WHERE d.message_id = m.id AND d.person_id = CAST(:person AS uuid))',
                    [':id' => $mid, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
                )->queryScalar();
                if ($exists === false) {
                    throw new HttpError(404, 'message_not_found');
                }
            }
            if ($mid === $previous) {
                return $previous;
            }
            if ($previous !== null) {
                $this->db->createCommand(
                    'UPDATE chat.messages SET pinned_at = NULL, pinned_by_person_id = NULL
                     WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid) AND room_id = CAST(:room AS uuid)',
                    [':id' => $previous, ':org' => $orgId, ':room' => $rid],
                )->execute();
            }
            $this->db->createCommand(
                'UPDATE chat.rooms SET pinned_message_id = CAST(:mid AS uuid), updated_at = now()
                 WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
                [':mid' => $mid, ':room' => $rid, ':org' => $orgId],
            )->execute();

            if ($mid !== null) {
                $this->db->createCommand(
                    'UPDATE chat.messages SET pinned_at = now(), pinned_by_person_id = CAST(:person AS uuid)
                     WHERE id = CAST(:mid AS uuid)',
                    [':person' => $personId, ':mid' => $mid],
                )->execute();
            }

            $publishedEvents[] = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'room:' . $rid,
                eventType: 'chat.room.pinned',
                payload: ['roomId' => $rid, 'pinnedMessageId' => $mid],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                aggregateType: 'chat_room',
                aggregateId: $rid,
            );
            return $previous;
        });

        $this->pushAfterCommit($publishedEvents);
        return ['roomId' => $rid, 'pinnedMessageId' => $mid, 'previousPinnedMessageId' => $previous];
    }

    /** @param array<string, mixed> $input */
    public function saveDraft(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->assertRoomMember($orgId, $rid, $personId);

        $text = isset($input['draftText']) && is_string($input['draftText']) ? mb_substr($input['draftText'], 0, 10000) : null;
        if ($text === '') {
            $text = null;
        }
        $replyToId = isset($input['replyToId']) && is_string($input['replyToId']) && $input['replyToId'] !== ''
            ? RealtimeService::assertUuid($input['replyToId'], 'replyToId') : null;

        $this->db->createCommand(
            'UPDATE chat.members SET draft_text = :text, draft_reply_to_id = CAST(:reply AS uuid), draft_updated_at = now()
             WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)',
            [':text' => $text, ':reply' => $replyToId, ':room' => $rid, ':person' => $personId],
        )->execute();

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'chat.draft.updated',
            payload: ['roomId' => $rid, 'draftText' => $text, 'replyToId' => $replyToId],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'chat_room',
            aggregateId: $rid,
        );

        return ['saved' => true, 'draftText' => $text, 'replyToId' => $replyToId];
    }

    /**
     * Adds a member to a room, enforcing domain contact policy and moderator permissions.
     *
     * @return array{added: true, roomId: string, personId: string}
     */
    public function addMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
    ): array {
        $actorPersonId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $targetPid = RealtimeService::assertUuid($targetPersonId, 'targetPersonId');

        $member = $this->assertRoomMember($orgId, $rid, $actorPersonId);
        $isModerator = in_array($member['role'], ['owner', 'admin', 'moderator'], true)
            || $this->permissions->hasPermission($identity->accountId, 'chat.manage');
        if (!$isModerator) {
            throw new HttpError(403, 'cannot_add_member');
        }

        $room = $this->db->createCommand(
            'SELECT room_type AS "roomType", title, context_type AS "contextType", context_id::text AS "contextId"
             FROM chat.rooms WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
            [':room' => $rid, ':org' => $orgId],
        )->queryOne();
        if (!is_array($room)) {
            throw new HttpError(404, 'room_not_found');
        }

        $roomType = (string) ($room['roomType'] ?? 'group');
        if ($roomType === 'direct') {
            throw new HttpError(422, 'cannot_add_to_direct_room');
        }
        $contextType = $room['contextType'] ?? null;
        $contextId = $room['contextId'] ?? null;
        $ctxType = is_string($contextType) ? $contextType : null;
        $ctxId = is_string($contextId) ? $contextId : null;
        if (!$this->contextPolicy->canCreateRoomWith($identity, $orgId, $roomType, [$targetPid], $ctxType, $ctxId)) {
            throw new HttpError(403, 'chat_context_denied');
        }

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $actorPersonId, $targetPid, $room, $roomType, $ctxType, $ctxId): void {
            $this->db->createCommand(
                "INSERT INTO chat.members (room_id, organization_id, person_id, role, can_write, left_at)
                 VALUES (CAST(:room AS uuid), CAST(:org AS uuid), CAST(:target AS uuid), 'member', true, NULL)
                 ON CONFLICT (room_id, person_id) DO UPDATE SET left_at = NULL",
                [':room' => $rid, ':org' => $orgId, ':target' => $targetPid],
            )->execute();

            $publishedEvents = $this->realtime->publishBatch([
                [
                    'organizationId' => $orgId,
                    'channel' => 'room:' . $rid,
                    'eventType' => 'chat.member.added',
                    'payload' => ['roomId' => $rid, 'personId' => $targetPid],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $actorPersonId,
                    'targetPersonIds' => null,
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $rid,
                ],
                [
                    'organizationId' => $orgId,
                    'channel' => 'user:' . $targetPid,
                    'eventType' => 'chat.room.created',
                    'payload' => [
                        'roomId' => $rid,
                        'roomType' => $roomType,
                        'title' => (string) ($room['title'] ?? ''),
                        'contextType' => $ctxType,
                        'contextId' => $ctxId,
                    ],
                    'actorAccountId' => $identity->accountId,
                    'actorPersonId' => $actorPersonId,
                    'targetPersonIds' => [$targetPid],
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $rid,
                ],
            ]);
        });

        $this->pushAfterCommit($publishedEvents);
        return ['added' => true, 'roomId' => $rid, 'personId' => $targetPid];
    }

    /** The owner can delegate moderation or make another participant read-only. */
    public function updateMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
        string $role,
    ): array {
        $person = $this->assertAccess($identity, $organizationId, 'chat.use');
        $org = RealtimeService::assertUuid($organizationId, 'organizationId');
        $room = RealtimeService::assertUuid($roomId, 'roomId');
        $target = RealtimeService::assertUuid($targetPersonId, 'personId');
        if (!in_array($role, ['member', 'moderator', 'readonly'], true)) {
            throw new HttpError(422, 'invalid_chat_member_role');
        }
        $this->db->transaction(function () use ($identity, $org, $room, $person, $target, $role): void {
            $kind = $this->db->createCommand(
                'SELECT room_type FROM chat.rooms WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
                [':room' => $room, ':org' => $org],
            )->queryScalar();
            $member = $this->assertRoomMember($org, $room, $person);
            if ($kind === 'direct' || $member['role'] !== 'owner' || $target === $person) {
                throw new HttpError(403, 'cannot_update_member');
            }
            $changed = $this->db->createCommand(
                "UPDATE chat.members SET role = :role, can_write = :write
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:target AS uuid) AND left_at IS NULL AND role <> 'owner'",
                [':role' => $role, ':write' => $role !== 'readonly', ':room' => $room, ':org' => $org, ':target' => $target],
            )->execute();
            if ($changed === 0) {
                throw new HttpError(404, 'member_not_found');
            }
            $this->realtime->publish(
                organizationId: $org,
                channel: 'room:' . $room,
                eventType: 'chat.member.updated',
                payload: ['roomId' => $room, 'personId' => $target, 'role' => $role, 'canWrite' => $role !== 'readonly'],
                actorAccountId: $identity->accountId,
                actorPersonId: $person,
                aggregateType: 'chat_room',
                aggregateId: $room,
            );
        });
        return ['personId' => $target, 'role' => $role, 'canWrite' => $role !== 'readonly'];
    }

    /**
     * Removes a member from a chat room, immediately revoking access (`left_at = now()`)
     * and emitting `chat.member.removed` so WebSocket servers drop `room:{id}` subscriptions.
     *
     * @return array{removed: true, roomId: string, personId: string}
     */
    public function removeMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
    ): array {
        $actorPersonId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $targetPid = RealtimeService::assertUuid($targetPersonId, 'targetPersonId');

        if ($targetPid === $actorPersonId) {
            $this->leaveRoom($identity, $orgId, $rid);
            return ['removed' => true, 'roomId' => $rid, 'personId' => $targetPid];
        }

        $member = $this->assertRoomMember($orgId, $rid, $actorPersonId);
        $isModerator = in_array($member['role'], ['owner', 'admin', 'moderator'], true)
            || $this->permissions->hasPermission($identity->accountId, 'chat.manage');
        $targetMembership = $this->assertRoomMember($orgId, $rid, $targetPid);
        if (!$isModerator || $targetMembership['role'] === 'owner'
            || ($targetMembership['role'] === 'admin' && $member['role'] === 'moderator')) {
            throw new HttpError(403, 'cannot_remove_member');
        }

        if (!$this->revokeMemberAccess($orgId, $rid, $targetPid, $identity->accountId, $actorPersonId)) {
            throw new HttpError(404, 'member_not_found');
        }
        return ['removed' => true, 'roomId' => $rid, 'personId' => $targetPid];
    }

    /**
     * Allows the authenticated member to leave a room immediately, revoking their access.
     *
     * @return array{left: true, roomId: string, personId: string}
     */
    public function leaveRoom(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->assertRoomMember($orgId, $rid, $personId);

        $this->revokeMemberAccess($orgId, $rid, $personId, $identity->accountId, $personId);
        return ['left' => true, 'roomId' => $rid, 'personId' => $personId];
    }

    /**
     * Immediately revokes a member's access to a chat room and emits `chat.member.removed`
     * so connected WebSocket sessions drop the `room:{id}` subscription.
     */
    private function revokeMemberAccess(
        string $organizationId,
        string $roomId,
        string $personId,
        ?string $actorAccountId = null,
        ?string $actorPersonId = null,
    ): bool {
        $events = $this->db->transaction(function () use (
            $organizationId,
            $roomId,
            $personId,
            $actorAccountId,
            $actorPersonId,
        ): ?array {
            $this->db->createCommand(
                'SELECT id FROM chat.rooms WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid) FOR UPDATE',
                [':room' => $roomId, ':org' => $organizationId],
            )->queryScalar();
            $revoked = $this->db->createCommand(
                'UPDATE chat.members SET left_at = now()
                 WHERE room_id = CAST(:room AS uuid)
                   AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid)
                   AND left_at IS NULL
                 RETURNING person_id::text',
                [':room' => $roomId, ':org' => $organizationId, ':person' => $personId],
            )->queryScalar();
            if (!is_string($revoked)) {
                return null;
            }
            return $this->realtime->publishBatch([
                [
                    'organizationId' => $organizationId,
                    'channel' => 'room:' . $roomId,
                    'eventType' => 'chat.member.removed',
                    'payload' => ['roomId' => $roomId, 'personId' => $personId],
                    'actorAccountId' => $actorAccountId,
                    'actorPersonId' => $actorPersonId,
                    'targetPersonIds' => null,
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $roomId,
                ],
                [
                    'organizationId' => $organizationId,
                    'channel' => 'user:' . $personId,
                    'eventType' => 'chat.member.removed',
                    'payload' => ['roomId' => $roomId, 'personId' => $personId],
                    'actorAccountId' => $actorAccountId,
                    'actorPersonId' => $actorPersonId,
                    'targetPersonIds' => [$personId],
                    'aggregateType' => 'chat_room',
                    'aggregateId' => $roomId,
                ],
            ]);
        });
        if ($events === null) {
            return false;
        }
        $this->pushAfterCommit($events);
        return true;
    }

    /** Revokes domain-scoped memberships inside the relationship update transaction. */
    public function revokeContextAccess(
        string $organizationId,
        string $contextType,
        string $contextId,
        string $personId,
        string $actorAccountId,
        string $actorPersonId,
    ): void {
        $roomIds = $this->db->createCommand(
            'SELECT r.id::text FROM chat.rooms r JOIN chat.members m
               ON m.room_id = r.id AND m.organization_id = r.organization_id
             WHERE r.organization_id = CAST(:org AS uuid) AND r.context_type = :type
               AND r.context_id = CAST(:context AS uuid) AND m.person_id = CAST(:person AS uuid) AND m.left_at IS NULL',
            [':org' => $organizationId, ':type' => $contextType, ':context' => $contextId, ':person' => $personId],
        )->queryColumn();
        foreach ($roomIds as $roomId) {
            if (is_string($roomId)) {
                $this->revokeMemberAccess($organizationId, $roomId, $personId, $actorAccountId, $actorPersonId);
            }
        }
    }

    /** @param array<string, mixed> $input */
    public function updateRoomPreferences(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $input): array
    {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rid = RealtimeService::assertUuid($roomId, 'roomId');
        $this->assertRoomMember($orgId, $rid, $personId);

        if (array_key_exists('archived', $input)) {
            $this->db->createCommand(
                'UPDATE chat.members SET archived_at = CASE WHEN :arch THEN now() ELSE NULL END
                 WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)',
                [':arch' => (bool) $input['archived'], ':room' => $rid, ':person' => $personId],
            )->execute();
        }
        if (array_key_exists('mutedMinutes', $input)) {
            $mins = (int) $input['mutedMinutes'];
            $mutedUntil = $mins > 0 ? gmdate(DATE_ATOM, time() + ($mins * 60)) : null;
            $this->db->createCommand(
                'UPDATE chat.members SET muted_until = CAST(:until AS timestamptz)
                 WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)',
                [':until' => $mutedUntil, ':room' => $rid, ':person' => $personId],
            )->execute();
        }
        if (array_key_exists('pinnedOrder', $input)) {
            $order = $input['pinnedOrder'] === null ? null : (int) $input['pinnedOrder'];
            $this->db->createCommand(
                'UPDATE chat.members SET pinned_order = :ord
                 WHERE room_id = CAST(:room AS uuid) AND person_id = CAST(:person AS uuid)',
                [':ord' => $order, ':room' => $rid, ':person' => $personId],
            )->execute();
        }

        return $this->getRoom($identity, $orgId, $rid);
    }

    /** @return array<string, mixed> */
    public function searchMessages(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $queryText,
        ?string $roomId = null,
        array $query = [],
    ): array {
        $personId = $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $q = trim($queryText);
        if ($q === '') {
            return ['items' => []];
        }

        $params = [':org' => $orgId, ':person' => $personId, ':q' => '%' . $q . '%'];
        $roomFilter = '';
        if ($roomId !== null && $roomId !== '') {
            $roomFilter = ' AND m.room_id = CAST(:room AS uuid)';
            $params[':room'] = RealtimeService::assertUuid($roomId, 'roomId');
        }

        $contextType = $query['contextType'] ?? null;
        $contextId = $query['contextId'] ?? null;
        if (is_string($contextType) && $contextType !== '' && is_string($contextId) && $contextId !== '') {
            $roomFilter .= ' AND r.context_type = :contextType AND r.context_id = CAST(:contextId AS uuid)';
            $params[':contextType'] = $contextType;
            $params[':contextId'] = RealtimeService::assertUuid($contextId, 'contextId');
        }

        $rows = $this->db->createCommand(
            "SELECT
                m.id::text, m.room_id::text AS \"roomId\", r.title AS \"roomTitle\",
                m.sender_person_id::text AS \"senderPersonId\",
                COALESCE(NULLIF(p.display_name, ''), CONCAT_WS(' ', p.given_name, p.family_name)) AS \"senderName\",
                m.body, m.kind, m.created_at::text AS \"createdAt\"
             FROM chat.visible_messages m
             JOIN chat.rooms r ON r.id = m.room_id AND r.organization_id = m.organization_id
             JOIN chat.active_members mem ON mem.room_id = r.id AND mem.person_id = CAST(:person AS uuid) AND mem.left_at IS NULL
             LEFT JOIN core.persons p ON p.id = m.sender_person_id
             WHERE m.organization_id = CAST(:org AS uuid)
               AND m.deleted_at IS NULL
               AND NOT EXISTS (SELECT 1 FROM chat.message_deletions md WHERE md.message_id = m.id AND md.person_id = CAST(:person AS uuid))
               AND m.body ILIKE :q
               {$roomFilter}
             ORDER BY m.created_at DESC
             LIMIT 50",
            $params,
        )->queryAll();

        return ['items' => $rows];
    }

    /** @return array{items: list<array{id: string, name: string}>, personId: string} */
    public function myOrganizations(AuthenticatedIdentity $identity, ?string $roomId = null): array
    {
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $room = $roomId === null ? null : RealtimeService::assertUuid($roomId, 'roomId');
        $rows = $this->db->createCommand(
            "SELECT o.id::text, o.name
             FROM core.organization_memberships om
             JOIN core.organizations o ON o.id = om.organization_id
             LEFT JOIN chat.active_members m ON m.organization_id = o.id AND m.person_id = om.person_id
                AND m.room_id = CAST(:room AS uuid) AND m.left_at IS NULL
             WHERE om.person_id = CAST(:person AS uuid)
               AND om.status = 'active'
               AND o.status = 'active'
             ORDER BY (m.room_id IS NULL), o.name ASC",
            [':person' => $personId, ':room' => $room],
        )->queryAll();

        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $items[] = [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
            ];
        }
        return ['items' => $items, 'personId' => $personId];
    }

    /** @return array{items: list<array<string, mixed>>} */
    public function contacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        array $context = [],
    ): array {
        $this->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $contextType = $context['contextType'] ?? null;
        $rawContextId = $context['contextId'] ?? null;
        $contextId = is_string($rawContextId) ? RealtimeService::assertUuid($rawContextId, 'contextId') : null;
        return ['items' => $this->contextPolicy->listAvailableContacts(
            $identity,
            $orgId,
            $query,
            is_string($contextType) ? $contextType : null,
            $contextId,
        )];
    }

    /** @param list<RealtimeEvent> $events */
    private function pushAfterCommit(array $events): void
    {
        if ($this->db instanceof PdoConnectionInterface && $this->db->getActivePdo()->inTransaction()) {
            return;
        }
        $this->realtime->tryPushEvents($events);
    }

    private function roomContext(string $org, string $room): array
    {
        $context = $this->db->createCommand(
            'SELECT context_type AS "contextType", context_id::text AS "contextId" FROM chat.rooms
             WHERE id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)',
            [':room' => $room, ':org' => $org],
        )->queryOne();
        return is_array($context) ? $context : [];
    }

    private function assertContext(array $room, array $context): void
    {
        if ((isset($context['contextType']) || isset($context['contextId']))
            && (($room['contextType'] ?? null) !== ($context['contextType'] ?? null)
                || ($room['contextId'] ?? null) !== ($context['contextId'] ?? null))) {
            throw new HttpError(404, 'room_not_found');
        }
    }

    private function assertAccess(AuthenticatedIdentity $identity, string $organizationId, string $permission): string
    {
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->organizations->activeMember($personId, $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        if (!$this->permissions->hasPermission($identity->accountId, $permission)) {
            throw new HttpError(403, 'access_denied');
        }
        return $personId;
    }

    /** @return array{role: string, canWrite: bool} */
    private function assertRoomMember(string $organizationId, string $roomId, string $personId): array
    {
        $row = $this->db->createCommand(
            'SELECT role, can_write AS "canWrite" FROM chat.active_members
             WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
               AND person_id = CAST(:person AS uuid) AND left_at IS NULL',
            [':room' => $roomId, ':org' => $organizationId, ':person' => $personId],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'room_not_found');
        }
        return ['role' => (string) $row['role'], 'canWrite' => (bool) $row['canWrite']];
    }

    /** @return array<string, mixed> */
    private function fetchSingleMessage(string $orgId, string $roomId, string $personId, string $messageId): array
    {
        $row = $this->db->createCommand(
            'SELECT
                m.id::text, m.room_id::text AS "roomId", m.seq, m.client_key AS "clientKey",
                m.sender_person_id::text AS "senderPersonId",
                COALESCE(NULLIF(sp.display_name, \'\'), CONCAT_WS(\' \', sp.given_name, sp.family_name), \'User\') AS "senderName",
                CASE WHEN m.deleted_at IS NOT NULL THEN NULL ELSE m.body END AS body,
                m.kind, m.media_asset_id::text AS "mediaAssetId",
                m.reply_to_id::text AS "replyToId",
                m.forwarded_from_message_id::text AS "forwardedFromMessageId",
                m.forwarded_from_room_id::text AS "forwardedFromRoomId",
                m.metadata::text AS "metadataJson",
                m.edited_at::text AS "editedAt", m.deleted_at::text AS "deletedAt",
                m.deleted_for_all AS "deletedForAll", m.pinned_at::text AS "pinnedAt",
                m.created_at::text AS "createdAt",
                ma.kind AS "mediaKind", ma.original_name AS "mediaName",
                COALESCE(ma.verified_mime, ma.original_mime) AS "mediaMime",
                ma.size_bytes AS "mediaSize", ma.duration_seconds AS "mediaDuration", ma.status AS "mediaStatus",
                rm.body AS "replyBody", rm.sender_person_id::text AS "replySenderPersonId",
                false AS "isReadByPeer"
             FROM chat.visible_messages m
             LEFT JOIN core.persons sp ON sp.id = m.sender_person_id
             LEFT JOIN media.assets ma ON ma.id = m.media_asset_id
             LEFT JOIN chat.visible_messages rm ON rm.id = m.reply_to_id
                AND rm.room_id = m.room_id AND rm.organization_id = m.organization_id AND rm.deleted_at IS NULL
                AND NOT EXISTS (SELECT 1 FROM chat.message_deletions d WHERE d.message_id = rm.id AND d.person_id = CAST(:person AS uuid))
             WHERE m.id = CAST(:id AS uuid) AND m.room_id = CAST(:room AS uuid) AND m.organization_id = CAST(:org AS uuid)',
            [':id' => $messageId, ':room' => $roomId, ':org' => $orgId, ':person' => $personId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'message_not_found');
        }
        return $this->formatMessageRow($row, []);
    }

    /**
     * @param array<string, mixed> $row
     * @param list<array{emoji: string, count: int, reacted: bool}> $reactions
     * @return array<string, mixed>
     */
    private function formatMessageRow(array $row, array $reactions): array
    {
        $row['reactions'] = $reactions;
        if (($row['deletedAt'] ?? null) !== null) {
            $row['body'] = null;
            $row['mediaAssetId'] = null;
            $row['metadataJson'] = '{}';
            $row['replyToId'] = null;
        }
        $mediaAssetId = $row['mediaAssetId'] ?? null;
        if ($mediaAssetId !== null && ($row['deletedAt'] ?? null) === null) {
            $row['media'] = [
                'id' => $mediaAssetId,
                'kind' => $row['mediaKind'] ?? ($row['kind'] ?? ''),
                'name' => $row['mediaName'] ?? '',
                'mime' => $row['mediaMime'] ?? '',
                'size' => (int) ($row['mediaSize'] ?? 0),
                'duration' => isset($row['mediaDuration']) && $row['mediaDuration'] !== null ? (float) $row['mediaDuration'] : null,
                'status' => $row['mediaStatus'] ?? 'READY',
            ];
        } else {
            $row['media'] = null;
        }
        $replyToId = $row['replyToId'] ?? null;
        if ($replyToId !== null && ($row['replySenderPersonId'] ?? null) !== null) {
            $row['replyTo'] = [
                'id' => $replyToId,
                'body' => $row['replyBody'] ?? null,
                'senderPersonId' => $row['replySenderPersonId'] ?? null,
            ];
        } else {
            $row['replyTo'] = null;
        }
        $meta = json_decode((string) ($row['metadataJson'] ?? '{}'), true);
        $row['metadata'] = is_array($meta) ? $meta : [];
        unset(
            $row['metadataJson'],
            $row['mediaKind'],
            $row['mediaName'],
            $row['mediaMime'],
            $row['mediaSize'],
            $row['mediaDuration'],
            $row['mediaStatus'],
            $row['replyBody'],
            $row['replySenderPersonId'],
        );
        return $row;
    }
}
