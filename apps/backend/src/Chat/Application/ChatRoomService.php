<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Api\Shared\Uuid;
use App\Core\Audit\Application\AuditWriter;
use App\Core\Audit\Application\WriteAuditEventCommand;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Internationalization\Application\TranslationService;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Chat room application service: room listing/reading, creation, membership management,
 * context-scoped revocation and per-member room preferences.
 */
final readonly class ChatRoomService
{
    public function __construct(
        private ConnectionInterface $db,
        private PermissionService $permissions,
        private RealtimeService $realtime,
        private ChatContextPolicyInterface $contextPolicy,
        private ChatAccess $access,
        private ChatMessageService $messages,
        private ChatAfterCommit $afterCommit,
        private AuditWriter $audit,
        private TranslationService $translations,
        private ChatOwnershipRecovery $recovery,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listRooms(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $tabs = ['all', 'unread', 'archived', 'group', 'direct', 'organization', 'context', 'support'];
        $tab = is_string($query['tab'] ?? null) ? $query['tab'] : 'all';
        if (!in_array($tab, $tabs, true)) {
            throw new HttpError(422, 'invalid_room_tab');
        }
        $rawQ = $query['q'] ?? null;
        $search = is_string($rawQ) ? ChatContactSearch::normalize($rawQ) : '';
        $rawCtxType = $query['contextType'] ?? null;
        $contextType = is_string($rawCtxType) && trim($rawCtxType) !== ''
            ? mb_substr(trim($rawCtxType), 0, 40) : null;
        $rawCtxId = $query['contextId'] ?? null;
        $contextId = is_string($rawCtxId) && $rawCtxId !== ''
            ? Uuid::assertAny($rawCtxId, 'contextId') : null;
        if (($contextType === null) !== ($contextId === null)) {
            throw new HttpError(422, 'invalid_chat_context');
        }

        $where = 'r.organization_id = CAST(:org AS uuid) AND r.archived_at IS NULL
                  AND me.person_id = CAST(:person AS uuid) AND me.left_at IS NULL';
        $params = [':org' => $orgId, ':person' => $personId, ':limit' => $limit + 1, ':offset' => $offset];

        $directory = $this->access->visibility->directory(
            $identity->accountId,
            $personId,
            $orgId,
            pattern: $search === '' ? null : ChatContactSearch::likePattern($search),
        );
        $params[':directory'] = json_encode($directory, JSON_THROW_ON_ERROR);
        $where .= $tab === 'archived' ? ' AND me.archived_at IS NOT NULL' : ' AND me.archived_at IS NULL';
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
            $where .= " AND (peers.matched OR ((r.room_type <> 'direct' OR COALESCE(peers.name, '') = '') AND r.title ILIKE :q ESCAPE '!'))";
            $params[':q'] = ChatContactSearch::likePattern($search);
        }

        $unreadFilter = $tab === 'unread' ? ' AND unread.cnt > 0' : '';

        $rows = $this->db->createCommand(
            "WITH peers AS (
                SELECT d.room, count(*)::int AS cnt, bool_or(d.matched AND d.person <> CAST(:person AS uuid)) AS matched,
                    (array_agg(d.person::text ORDER BY m.joined_at, d.person)
                        FILTER (WHERE d.person <> CAST(:person AS uuid)))[1] AS person_id,
                    (array_agg(d.name ORDER BY m.joined_at, d.person)
                        FILTER (WHERE d.person <> CAST(:person AS uuid)))[1] AS name
                FROM jsonb_to_recordset(CAST(:directory AS jsonb)) d(room uuid, person uuid, name text, matched boolean)
                JOIN chat.active_members m ON m.room_id=d.room AND m.person_id=d.person
                GROUP BY d.room
            )
             SELECT
                r.id::text,
                r.room_type AS \"roomType\",
                r.title,
                r.description,
                r.context_type AS \"contextType\",
                r.context_id::text AS \"contextId\",
                r.pinned_message_id::text AS \"pinnedMessageId\",
                r.last_activity_at::text AS \"lastActivityAt\",
                me.role AS \"myRole\",
                me.can_write AS \"canWrite\",
                me.muted_until::text AS \"mutedUntil\",
                me.archived_at::text AS \"archivedAt\",
                me.pinned_order AS \"pinnedOrder\",
                me.draft_text AS \"draftText\",
                me.draft_reply_to_id::text AS \"draftReplyToId\",
                peers.cnt AS \"memberCount\",
                peers.person_id AS \"peerPersonId\",
                peers.name AS \"peerName\",
                lm.body AS \"lastMessageBody\",
                lm.kind AS \"lastMessageKind\",
                lm.created_at AS \"lastMessageAt\",
                lm.sender_person_id AS \"lastMessageSenderId\",
                COALESCE(unread.cnt, 0) AS \"unreadCount\"
             FROM chat.rooms r
             JOIN chat.active_members me ON me.room_id = r.id AND me.organization_id = r.organization_id
             JOIN peers ON peers.room=r.id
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
        foreach ($this->realtime->getPresences($orgId, $peerIds, $personId) as $p) {
            $presences[$p['personId']] = $p;
        }
        foreach ($rows as &$r) {
            $rawPeer = $r['peerPersonId'] ?? null;
            $pid = is_string($rawPeer) ? $rawPeer : null;
            $r['peerPresence'] = $pid === null ? null : $presences[$pid];
        }
        unset($r);

        return ['items' => $rows, 'hasMore' => $hasMore, 'offset' => $offset];
    }

    /** @return array<string, mixed> */
    public function getRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId, array $context = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');

        $room = $this->db->createCommand(
            'SELECT
                r.id::text, r.room_type AS "roomType", r.title, r.description,
                r.context_type AS "contextType", r.context_id::text AS "contextId",
                r.pinned_message_id::text AS "pinnedMessageId",
                r.last_activity_at::text AS "lastActivityAt",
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

        $directory = $this->access->visibility->directory($identity->accountId, $personId, $orgId, $rid);
        if (!is_array($room) || $directory === []) {
            throw new HttpError(404, 'room_not_found');
        }
        $this->access->assertContext($room, $context);

        $members = $this->db->createCommand(
            "SELECT
                m.person_id::text AS \"personId\",
                d.name,
                m.role,
                m.can_write AS \"canWrite\",
                m.last_read_at::text AS \"lastReadAt\",
                m.joined_at::text AS \"joinedAt\"
             FROM chat.active_members m
             JOIN jsonb_to_recordset(CAST(:directory AS jsonb)) d(person uuid, name text) ON d.person=m.person_id
             WHERE m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid)
               AND m.left_at IS NULL
             ORDER BY m.role = 'owner' DESC, name ASC, m.person_id ASC",
            [':room' => $rid, ':org' => $orgId, ':directory' => json_encode($directory, JSON_THROW_ON_ERROR)],
        )->queryAll();

        $presences = [];
        foreach ($this->realtime->getPresences($orgId, array_map(static fn(array $m): string => (string) $m['personId'], $members), $personId) as $p) {
            $presences[$p['personId']] = $p;
        }
        foreach ($members as &$m) {
            $m['presence'] = $presences[(string) $m['personId']];
        }
        unset($m);

        $room['members'] = $members;
        $room['memberCount'] = count($members);
        if ($this->recovery->canDelegate((string) $room['myRole'])) {
            $version = $this->recovery->version($orgId, $rid, $personId);
            if ($version !== null) {
                $room['ownershipRecoveryVersion'] = $version;
            }
        }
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
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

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
            $uuid = Uuid::assertAny(is_scalar($mid) ? (string) $mid : '', 'memberPersonId');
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
            ? Uuid::assertAny($rawCtxId, 'contextId') : null;

        if (($contextType === null) !== ($contextId === null) || ($roomType === 'context') !== ($contextType !== null)) {
            throw new HttpError(422, 'invalid_chat_context');
        }
        if (!$this->contextPolicy->canCreateRoomWith($identity, $orgId, $roomType, $memberPersonIds, $contextType, $contextId)) {
            throw new HttpError(403, 'chat_context_denied');
        }

        $title = trim((string) ($input['title'] ?? ''));
        if ($title === '') {
            $title = $this->translations->forAccount(
                $roomType === 'organization' ? 'chat.room.organization' : 'chat.room.direct',
                $identity->locale,
            );
        }
        $title = mb_substr($title, 0, 180);
        $description = mb_substr(trim((string) ($input['description'] ?? '')), 0, 10000);
        $initialBody = trim((string) ($input['body'] ?? ''));
        if (mb_strlen($initialBody) > 10000) {
            throw new HttpError(422, 'message_too_long');
        }

        $allMembers = array_values(array_unique([$personId, ...$memberPersonIds]));
        // Apply the same domain and account restrictions to bulk enrollment as to explicit recipients.
        if ($roomType === 'organization' && count($allMembers) === 1 && !empty($input['includeAllOrgMembers'])) {
            $offset = 0;
            do {
                $page = $this->contextPolicy->listAvailableContacts($identity, $orgId, limit: 100, offset: $offset);
                foreach ($page as $contact) {
                    if (($contact['contextType'] ?? null) !== 'student') {
                        $allMembers[] = $contact['personId'];
                    }
                }
                $offset += count($page);
            } while (count($page) === 100);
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
        ): void {
            $pairRoom = $roomType === 'direct'
                || ($roomType === 'context' && $contextType === 'student' && count($memberPersonIds) === 1);
            $lockKey = null;
            if ($pairRoom) {
                $pair = [$personId, $memberPersonIds[0]];
                sort($pair, SORT_STRING);
                $lockKey = ($contextId === null ? '' : $contextId . ':') . implode(':', $pair);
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
                    'SELECT id::text, room_type, context_type, context_id::text FROM chat.rooms
                     WHERE organization_id=CAST(:org AS uuid)
                       AND created_by_person_id=CAST(:person AS uuid) AND client_key=:key',
                    [':org' => $orgId, ':person' => $personId, ':key' => $clientKey],
                )->queryOne();
                if (is_array($existing)) {
                    if ($existing['room_type'] !== $roomType || $existing['context_type'] !== $contextType
                        || $existing['context_id'] !== $contextId) {
                        throw new HttpError(403, 'chat_context_denied');
                    }
                    $roomId = (string) $existing['id'];
                    return;
                }
            }

            if ($pairRoom) {
                $existing = $this->db->createCommand(
                    "SELECT r.id::text FROM chat.rooms r
                     JOIN chat.active_members actor ON actor.room_id = r.id AND actor.person_id = CAST(:actor AS uuid) AND actor.left_at IS NULL
                     JOIN chat.active_members peer ON peer.room_id = r.id AND peer.person_id = CAST(:peer AS uuid) AND peer.left_at IS NULL
                     WHERE r.organization_id = CAST(:org AS uuid) AND r.room_type = :type AND r.archived_at IS NULL
                       AND r.context_type IS NOT DISTINCT FROM CAST(:contextType AS text)
                       AND r.context_id IS NOT DISTINCT FROM CAST(:contextId AS uuid)
                       AND (SELECT count(*) FROM chat.members m WHERE m.room_id = r.id AND m.left_at IS NULL) = 2
                     ORDER BY r.last_activity_at DESC, r.id DESC LIMIT 1",
                    [':org' => $orgId, ':actor' => $personId, ':peer' => $memberPersonIds[0],
                        ':type' => $roomType, ':contextType' => $contextType, ':contextId' => $contextId],
                )->queryScalar();
                if (is_string($existing)) {
                    $roomId = $existing;
                    if ($initialBody !== '') {
                        array_push($publishedEvents, ...$this->messages->persistMessage($identity, $orgId, $roomId, ['body' => $initialBody, 'clientKey' => $clientKey])['events']);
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
                array_push($publishedEvents, ...$this->messages->persistMessage($identity, $orgId, $roomId, ['body' => $initialBody, 'clientKey' => $clientKey])['events']);
            }
        });

        $this->afterCommit->push($publishedEvents);

        return $this->getRoom($identity, $orgId, $roomId, $contextType === null ? [] : ['contextType' => $contextType, 'contextId' => $contextId]);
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
        $actorPersonId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');
        $targetPid = Uuid::assertAny($targetPersonId, 'targetPersonId');

        if ($targetPid === $actorPersonId) {
            throw new HttpError(422, 'cannot_add_self');
        }

        $this->access->assertRoomMember($identity, $orgId, $rid);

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

        /** @var list<RealtimeEvent> $publishedEvents */
        $publishedEvents = [];
        $this->db->transaction(function () use (&$publishedEvents, $identity, $orgId, $rid, $actorPersonId, $targetPid, $room, $roomType, $ctxType, $ctxId): void {
            $this->access->lockRoom($orgId, $rid);
            $member = $this->access->assertRoomMember($identity, $orgId, $rid);
            if (!in_array($member['role'], ['owner', 'admin', 'moderator'], true)
                && !$this->permissions->hasPermission($identity->accountId, 'chat.manage')) {
                throw new HttpError(403, 'cannot_add_member');
            }
            if (!$this->contextPolicy->canCreateRoomWith($identity, $orgId, $roomType, [$targetPid], $ctxType, $ctxId)) {
                throw new HttpError(403, 'chat_context_denied');
            }
            $added = $this->db->createCommand(
                "INSERT INTO chat.members (room_id, organization_id, person_id, role, can_write, left_at)
                 VALUES (CAST(:room AS uuid), CAST(:org AS uuid), CAST(:target AS uuid), 'member', true, NULL)
                 ON CONFLICT (room_id, person_id) DO UPDATE
                 SET left_at = NULL, joined_at = now(), archived_at = NULL, role = EXCLUDED.role, can_write = EXCLUDED.can_write
                 WHERE chat.members.left_at IS NOT NULL",
                [':room' => $rid, ':org' => $orgId, ':target' => $targetPid],
            )->execute();
            if ($added === 0) {
                return;
            }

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

        $this->afterCommit->push($publishedEvents);
        return ['added' => true, 'roomId' => $rid, 'personId' => $targetPid];
    }

    /** @return array{ownershipRecoveryVersion:string} No room metadata or membership is returned. */
    public function recoveryVersion(AuthenticatedIdentity $identity, string $organizationId, string $roomId): array
    {
        $org = Uuid::assertAny($organizationId, 'organizationId');
        $room = Uuid::assertAny($roomId, 'roomId');
        $actor = $this->access->assertAccess($identity, $org, 'chat.use');
        $this->recovery->assertAdministrator($org, $identity->accountId);
        $version = $this->recovery->version($org, $room, $actor);
        if ($version === null) {
            throw new HttpError(404, 'room_not_found');
        }
        return ['ownershipRecoveryVersion' => $version];
    }

    public function transferOwnership(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
        ?string $recoveryVersion = null,
        bool $asOrganizationAdmin = false,
    ): array {
        $person = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $org = Uuid::assertAny($organizationId, 'organizationId');
        $room = Uuid::assertAny($roomId, 'roomId');
        $target = Uuid::assertAny($targetPersonId, 'personId');
        if ($asOrganizationAdmin) {
            $this->recovery->assertAdministrator($org, $identity->accountId);
            if ($recoveryVersion === null) {
                throw new HttpError(422, 'invalid_ownership_recovery_version');
            }
        }
        $this->db->transaction(function () use ($identity, $org, $room, $person, $target, $recoveryVersion, $asOrganizationAdmin): void {
            $lockedOwner = $this->recovery->lockPeople($org, $room, $person, $target);
            $kind = $this->access->lockRoom($org, $room)['type'];
            if (!$asOrganizationAdmin) {
                $role = $this->access->assertRoomMember($identity, $org, $room)['role'];
                if ($recoveryVersion === null ? $role !== 'owner' : !$this->recovery->canDelegate($role)) {
                    throw $role === 'owner'
                        ? new HttpError(409, 'room_ownership_changed')
                        : new HttpError(403, 'cannot_update_member');
                }
            }
            if ($kind === 'direct' || $target === $person) {
                throw new HttpError(403, 'cannot_update_member');
            }
            $owner = $person;
            if ($recoveryVersion !== null) {
                $owner = $this->recovery->resolve($org, $room, $person, $lockedOwner, $recoveryVersion);
                if ($asOrganizationAdmin) {
                    $this->access->assertAccess($identity, $org, 'chat.use');
                    $this->recovery->assertAdministrator($org, $identity->accountId);
                } else {
                    $this->access->assertRoomMember($identity, $org, $room);
                }
            }
            if (!isset($this->access->visibility->participants($org, $room, ['chat.use'])[$target])) {
                throw new HttpError(404, 'member_not_found');
            }
            $this->changeRole($identity, $org, $room, $target, 'owner');
            $this->changeRole($identity, $org, $room, $owner, 'member', demoteOwner: true);
            $this->audit->write(new WriteAuditEventCommand(
                actorType: 'account',
                actorAccountId: $identity->accountId,
                action: 'chat.room.ownership_transferred',
                resourceType: 'chat.room',
                resourceId: $room,
                metadata: [
                    'organizationId' => $org,
                    'personId' => $target,
                    'previousOwnerPersonId' => $owner,
                    'recovery' => $recoveryVersion !== null,
                ],
            ));
        });
        return ['roomId' => $room, 'ownerPersonId' => $target];
    }

    /** The owner can delegate moderation or make another participant read-only. */
    public function updateMember(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomId,
        string $targetPersonId,
        string $role,
    ): array {
        $person = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $org = Uuid::assertAny($organizationId, 'organizationId');
        $room = Uuid::assertAny($roomId, 'roomId');
        $target = Uuid::assertAny($targetPersonId, 'personId');
        if (!in_array($role, ['member', 'moderator', 'readonly'], true)) {
            throw new HttpError(422, 'invalid_chat_member_role');
        }
        $this->db->transaction(function () use ($identity, $org, $room, $person, $target, $role): void {
            $kind = $this->access->lockRoom($org, $room)['type'];
            $member = $this->access->assertRoomMember($identity, $org, $room);
            if ($kind === 'direct' || $member['role'] !== 'owner' || $target === $person) {
                throw new HttpError(403, 'cannot_update_member');
            }
            $this->changeRole($identity, $org, $room, $target, $role);
        });
        return ['personId' => $target, 'role' => $role, 'canWrite' => $role !== 'readonly'];
    }

    private function changeRole(
        AuthenticatedIdentity $actor,
        string $org,
        string $room,
        string $target,
        string $role,
        bool $demoteOwner = false,
    ): void {
        $changed = $this->db->createCommand(
            "UPDATE chat.members SET role = :role, can_write = :write
             WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
               AND person_id = CAST(:target AS uuid) AND left_at IS NULL
               AND (role = 'owner') = :demoteOwner",
            [':role' => $role, ':write' => $role !== 'readonly', ':room' => $room, ':org' => $org,
                ':target' => $target, ':demoteOwner' => $demoteOwner],
        )->execute();
        if ($changed === 0) {
            throw new HttpError(404, 'member_not_found');
        }
        // The new owner's update refreshes the directory. Do not broadcast an inaccessible former member's ID.
        if ($demoteOwner && $target !== $actor->personId) {
            return;
        }
        $this->realtime->publish(
            organizationId: $org,
            channel: 'room:' . $room,
            eventType: 'chat.member.updated',
            payload: ['roomId' => $room, 'personId' => $target, 'role' => $role, 'canWrite' => $role !== 'readonly'],
            actorAccountId: $actor->accountId,
            actorPersonId: $actor->personId,
            aggregateType: 'chat_room',
            aggregateId: $room,
        );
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
        $actorPersonId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');
        $targetPid = Uuid::assertAny($targetPersonId, 'targetPersonId');

        if ($targetPid === $actorPersonId) {
            $this->leaveRoom($identity, $orgId, $rid);
            return ['removed' => true, 'roomId' => $rid, 'personId' => $targetPid];
        }

        if (!$this->revokeMemberAccess($orgId, $rid, $targetPid, $identity->accountId, $actorPersonId, $identity)) {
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
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');
        $this->revokeMemberAccess($orgId, $rid, $personId, $identity->accountId, $personId, $identity);
        return ['left' => true, 'roomId' => $rid, 'personId' => $personId];
    }

    public function deleteRoom(AuthenticatedIdentity $identity, string $organizationId, string $roomId, bool $confirmed): array
    {
        $person = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $org = Uuid::assertAny($organizationId, 'organizationId');
        $room = Uuid::assertAny($roomId, 'roomId');
        if (!$confirmed) {
            throw new HttpError(422, 'confirmation_required');
        }
        $this->revokeMemberAccess($org, $room, $person, $identity->accountId, $person, $identity, deleteRoom: true);
        return ['deleted' => true, 'roomId' => $room];
    }

    /**
     * Immediately revokes a member's access to a chat room and emits `chat.member.removed`
     * so connected WebSocket sessions drop the `room:{id}` subscription.
     */
    private function revokeMemberAccess(
        string $organizationId,
        string $roomId,
        string $personId,
        string $actorAccountId,
        string $actorPersonId,
        ?AuthenticatedIdentity $actor = null,
        bool $deleteRoom = false,
    ): bool {
        $events = $this->db->transaction(function () use (
            $organizationId,
            $roomId,
            $personId,
            $actorAccountId,
            $actorPersonId,
            $actor,
            $deleteRoom,
        ): ?array {
            if ($deleteRoom) {
                $this->recovery->lockPeople($organizationId, $roomId, $actorPersonId, $personId);
            }
            $kind = $this->access->lockRoom($organizationId, $roomId)['type'];
            // Mandatory context revocations have no voluntary actor and must never restore access.
            $member = $actor === null ? null : $this->access->assertRoomMember($actor, $organizationId, $roomId);
            if ($deleteRoom) {
                if ($kind === 'direct' || ($member['role'] ?? null) !== 'owner') {
                    throw new HttpError(403, 'cannot_delete_room');
                }
                if ($this->access->visibility->hasOtherMembers($organizationId, $roomId, $personId)) {
                    throw new HttpError(409, 'room_not_empty');
                }
                $this->db->createCommand(
                    'UPDATE chat.rooms SET archived_at = now() WHERE organization_id = CAST(:org AS uuid) AND id = CAST(:room AS uuid)',
                    [':org' => $organizationId, ':room' => $roomId],
                )->execute();
                $this->audit->write(new WriteAuditEventCommand(
                    actorType: 'account',
                    actorAccountId: $actorAccountId,
                    action: 'chat.room.deleted',
                    resourceType: 'chat.room',
                    resourceId: $roomId,
                    metadata: ['organizationId' => $organizationId],
                ));
            } elseif ($actor !== null && $member !== null && $personId !== $actorPersonId) {
                $target = $this->access->memberState($organizationId, $roomId, $personId);
                $canRemove = in_array($member['role'], ['owner', 'admin', 'moderator'], true)
                    || $this->permissions->hasPermission($actor->accountId, 'chat.manage');
                if (!$canRemove || $target['role'] === 'owner' || ($target['role'] === 'admin' && $member['role'] === 'moderator')) {
                    throw new HttpError(403, 'cannot_remove_member');
                }
            } elseif ($kind !== 'direct' && ($member['role'] ?? null) === 'owner') {
                if (!$this->access->visibility->hasOtherOwner($organizationId, $roomId, $personId)) {
                    throw new HttpError(409, 'room_owner_required');
                }
            }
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
        $this->afterCommit->push($events);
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
        $personId = $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $rid = Uuid::assertAny($roomId, 'roomId');
        $this->access->assertRoomMember($identity, $orgId, $rid);

        if (array_key_exists('archived', $input)) {
            $this->db->createCommand(
                'UPDATE chat.members SET archived_at = CASE WHEN :arch THEN now() ELSE NULL END
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid) AND left_at IS NULL',
                [':arch' => (bool) $input['archived'], ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->execute();
        }
        if (array_key_exists('mutedMinutes', $input)) {
            $mins = max(0, (int) $input['mutedMinutes']);
            $mutedUntil = $mins > 0 ? gmdate(DATE_ATOM, time() + ($mins * 60)) : null;
            $this->db->createCommand(
                'UPDATE chat.members SET muted_until = CAST(:until AS timestamptz)
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid) AND left_at IS NULL',
                [':until' => $mutedUntil, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->execute();
        }
        if (array_key_exists('pinnedOrder', $input)) {
            $order = $input['pinnedOrder'] === null ? null : (int) $input['pinnedOrder'];
            $this->db->createCommand(
                'UPDATE chat.members SET pinned_order = :ord
                 WHERE room_id = CAST(:room AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND person_id = CAST(:person AS uuid) AND left_at IS NULL',
                [':ord' => $order, ':room' => $rid, ':org' => $orgId, ':person' => $personId],
            )->execute();
        }

        return $this->getRoom($identity, $orgId, $rid);
    }
}
