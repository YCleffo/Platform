<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Universal platform Notifications Center with per-category preferences, Web Push registry, and Realtime sync.
 */
final readonly class NotificationsService
{
    private const ZERO_ORG = '00000000-0000-0000-0000-000000000000';
    public const CATEGORIES = ['message', 'homework', 'assessment', 'activity', 'schedule', 'family', 'security', 'system', 'general'];
    public const PERSONAL_VISIBILITY = 'parent_student_id IS NULL AND (room_id IS NULL OR EXISTS (
        SELECT 1 FROM chat.active_members cm
        WHERE cm.room_id = items.room_id AND cm.organization_id = items.organization_id
          AND cm.person_id = items.person_id AND cm.left_at IS NULL
    )) AND (room_id IS NULL OR message_id IS NULL OR EXISTS (
        SELECT 1 FROM chat.visible_messages message
        WHERE message.id = items.message_id AND message.room_id = items.room_id
          AND message.organization_id = items.organization_id AND message.deleted_at IS NULL
          AND NOT EXISTS (
              SELECT 1 FROM chat.message_deletions hidden
              WHERE hidden.message_id = message.id AND hidden.person_id = items.person_id
          )
    ))';

    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private RealtimeService $realtime,
        // Resolve the optional module only for family inbox requests.
        private ?\Closure $educationAccess = null,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, hasMore: bool, offset: int, unreadCount: int, pushStatus: array<string, mixed>, groups?: list<array<string, mixed>>}
     */
    public function listNotifications(AuthenticatedIdentity $identity, string $organizationId, array $query = [], ?string $studentId = null): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $unreadOnly = ($query['unreadOnly'] ?? '') === '1' || ($query['unreadOnly'] ?? false) === true || ($query['unreadOnly'] ?? '') === 'true';
        $grouped = ($query['grouped'] ?? '') === '1' || ($query['grouped'] ?? false) === true || ($query['grouped'] ?? '') === 'true';
        $includeArchived = ($query['includeArchived'] ?? '') === '1' || ($query['includeArchived'] ?? false) === true;
        $categoriesFilter = [];
        $rawCategoryQuery = $query['category'] ?? null;
        if (is_string($rawCategoryQuery) && $rawCategoryQuery !== '') {
            foreach (explode(',', $rawCategoryQuery) as $rawCat) {
                $trimmed = trim($rawCat);
                if (in_array($trimmed, self::CATEGORIES, true)) {
                    $categoriesFilter[] = $trimmed;
                }
            }
            $categoriesFilter = array_values(array_unique($categoriesFilter));
        }

        $where = $visibility;
        if (!$includeArchived) {
            $where .= ' AND archived_at IS NULL';
        }
        $params = [...$recipient, ':limit' => $limit + 1, ':offset' => $offset];
        if ($unreadOnly) {
            $where .= ' AND read_at IS NULL';
        }
        if ($categoriesFilter !== []) {
            $where .= ' AND category = ANY(CAST(:categories AS varchar[]))';
            $params[':categories'] = '{' . implode(',', $categoriesFilter) . '}';
        }

        if (isset($query['id']) && is_string($query['id'])) {
            $where .= ' AND id = CAST(:notificationId AS uuid)';
            $params[':notificationId'] = RealtimeService::assertUuid($query['id'], 'id');
        }

        $rows = $this->db->createCommand(
            "SELECT
                id::text, category, kind, title, body,
                room_id::text AS \"roomId\",
                message_id::text AS \"messageId\",
                resource_type AS \"resourceType\",
                resource_id::text AS \"resourceId\",
                resource_path AS \"resourcePath\",
                group_key AS \"groupKey\",
                parent_student_id::text AS \"parentStudentId\",
                priority,
                payload::text AS \"payloadJson\",
                created_at::text AS \"createdAt\",
                read_at::text AS \"readAt\",
                archived_at::text AS \"archivedAt\"
             FROM notifications.items
             WHERE {$where}
             ORDER BY created_at DESC, id DESC
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        /** @var list<array<string, mixed>> $typedRows */
        $typedRows = $rows;
        $availability = $this->resolveResourceAvailability($orgId, $typedRows);

        $items = [];
        foreach ($typedRows as $r) {
            $payload = json_decode((string) ($r['payloadJson'] ?? '{}'), true);
            $r['payload'] = is_array($payload) ? $payload : [];
            unset($r['payloadJson']);
            $rawRtype = $r['resourceType'] ?? null;
            $rawRid = $r['resourceId'] ?? null;
            $rawMid = $r['messageId'] ?? null;
            $rtype = is_string($rawRtype) ? $rawRtype : null;
            $rid = is_string($rawRid) ? $rawRid : null;
            $mid = is_string($rawMid) && $rawMid !== '' ? $rawMid : null;
            $resAvail = ($rtype !== null && $rid !== null)
                ? ($availability[$rtype . ':' . strtolower($rid)] ?? true)
                : true;
            if ($resAvail && $mid !== null) {
                $resAvail = $availability['chat_message:' . strtolower($mid)] ?? true;
            }
            if ($studentId !== null) {
                // Family notices use localized event labels and omit publisher-supplied private text.
                $r['title'] = '';
                $r['body'] = '';
                $r['payload'] = [];
                $r['roomId'] = $r['messageId'] = null;
            }
            $r['resourceAvailable'] = $resAvail;
            $items[] = $r;
        }

        $response = [
            'items' => $items,
            'hasMore' => $hasMore,
            'offset' => $offset,
            'unreadCount' => $this->countUnread($visibility, $recipient),
            'pushStatus' => $this->buildPushStatus(
                $identity->accountId,
                $orgId,
                is_string($query['subscriptionId'] ?? null) ? (string) $query['subscriptionId'] : null,
            ),
        ];

        if ($grouped) {
            /** @var array<string, array{groupKey: string, category: string, count: int, unreadCount: int, latestAt: string, items: list<array<string, mixed>>}> $groupsMap */
            $groupsMap = [];
            foreach ($items as $item) {
                $rawGroupKey = $item['groupKey'] ?? null;
                $gKey = is_string($rawGroupKey) && $rawGroupKey !== ''
                    ? $rawGroupKey
                    : (string) $item['category'];
                if (!isset($groupsMap[$gKey])) {
                    $groupsMap[$gKey] = [
                        'groupKey' => $gKey,
                        'category' => (string) $item['category'],
                        'count' => 0,
                        'unreadCount' => 0,
                        'latestAt' => (string) $item['createdAt'],
                        'items' => [],
                    ];
                }
                ++$groupsMap[$gKey]['count'];
                if (($item['readAt'] ?? null) === null) {
                    ++$groupsMap[$gKey]['unreadCount'];
                }
                $groupsMap[$gKey]['items'][] = $item;
            }
            $response['groups'] = array_values($groupsMap);
        }

        return $response;
    }

    public function unreadCount(string $organizationId, string $personId, ?string $accountId = null): int
    {
        return $this->countUnread(
            'organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
             AND (account_id IS NULL OR account_id = CAST(:account AS uuid)) AND ' . self::PERSONAL_VISIBILITY,
            [':org' => $organizationId, ':person' => $personId, ':account' => $accountId],
        );
    }

    public function inboxUnreadCount(AuthenticatedIdentity $identity, string $organizationId, ?string $studentId = null): int
    {
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $personId = $this->assertAccess($identity, $orgId);
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);
        return $this->countUnread($visibility, $recipient);
    }

    /** @param array<non-empty-string, string|null> $params */
    private function countUnread(string $visibility, array $params): int
    {
        $count = $this->db->createCommand(
            'SELECT count(*) FROM notifications.items WHERE ' . $visibility . ' AND read_at IS NULL AND archived_at IS NULL',
            $params,
        )->queryScalar();
        return is_numeric($count) ? (int) $count : 0;
    }

    /** @return array{string, array<non-empty-string, string>} */
    private function recipientFilter(AuthenticatedIdentity $identity, string $orgId, string $personId, ?string $studentId): array
    {
        $where = 'organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
                  AND (account_id IS NULL OR account_id = CAST(:account AS uuid))';
        $params = [':org' => $orgId, ':person' => $personId, ':account' => $identity->accountId];
        if ($studentId === null) {
            return [$where . ' AND ' . self::PERSONAL_VISIBILITY, $params];
        }
        $education = $this->educationAccess?->__invoke();
        if (!$education instanceof EducationAccess) {
            throw new HttpError(404, 'not_found');
        }
        try {
            $scope = $education->parentScope($identity, $orgId, $studentId);
        } catch (EducationError $error) {
            throw new HttpError($error->status, $error->reason);
        }

        $where .= ' AND parent_student_id = CAST(:student AS uuid)';
        $params[':student'] = $scope->studentId;
        $resourceTypes = [
            'parent_activity_finished' => 'attempt',
            'parent_achievement_unlocked' => 'achievement',
            'parent_homework_published' => 'homework',
            'parent_homework_reviewed' => 'homework',
            'parent_homework_returned' => 'homework',
            'parent_homework_deadline_changed' => 'homework',
            'parent_schedule_changed' => 'lesson',
        ];
        $resources = $this->db->createCommand(
            'SELECT DISTINCT kind, resource_id::text AS "resourceId" FROM notifications.items WHERE ' . $where
            . ' AND kind = ANY(CAST(:kinds AS text[]))',
            [...$params, ':kinds' => '{' . implode(',', array_keys($resourceTypes)) . '}'],
        )->queryAll();
        $blocked = [];
        foreach ($resources as $row) {
            $kind = (string) $row['kind'];
            $id = $row['resourceId'];
            $type = $resourceTypes[$kind];
            if (!is_string($id) || !$education->resourceAllowed($personId, $type, $id)
                || !$education->resourceAllowed($scope->studentPersonId, $type, $id)) {
                $blocked[] = $kind . ':' . (is_string($id) ? $id : '');
            }
        }
        if ($blocked !== []) {
            $where .= " AND (kind || ':' || COALESCE(resource_id::text, '')) <> ALL(CAST(:blocked AS text[]))";
            $params[':blocked'] = '{' . implode(',', $blocked) . '}';
        }
        return [$where, $params];
    }

    /**
     * Emits a persistent notification + real-time push event. Safe inside or outside caller transactions.
     *
     * @param array<string, mixed> $payload
     */
    public function notify(
        string $organizationId,
        string $personId,
        string $category,
        string $kind,
        string $title,
        string $body = '',
        ?string $roomId = null,
        ?string $messageId = null,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $resourcePath = null,
        ?string $parentStudentId = null,
        ?string $eventKey = null,
        string $priority = 'normal',
        array $payload = [],
        ?string $accountId = null,
        ?string $groupKey = null,
    ): ?array {
        $cat = in_array($category, self::CATEGORIES, true) ? $category : 'general';
        $prio = in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : 'normal';
        $resolvedGroupKey = $groupKey !== null && $groupKey !== '' ? mb_substr($groupKey, 0, 160) : $cat;

        $prefs = $this->resolveChannelPreferences($organizationId, [$personId], $cat);
        $personPref = $prefs[$personId] ?? ['inApp' => true, 'realtime' => true];
        if (!$personPref['inApp']) {
            return null;
        }

        return $this->db->transaction(function () use (
            $organizationId,
            $personId,
            $accountId,
            $cat,
            $kind,
            $title,
            $body,
            $roomId,
            $messageId,
            $resourceType,
            $resourceId,
            $resourcePath,
            $eventKey,
            $resolvedGroupKey,
            $parentStudentId,
            $prio,
            $payload,
            $personPref,
        ): ?array {
            $row = $this->db->createCommand(
                'INSERT INTO notifications.items (
                    organization_id, person_id, account_id, category, kind, title, body,
                    room_id, message_id, resource_type, resource_id, resource_path,
                    event_key, group_key, parent_student_id, priority, payload
                ) VALUES (
                    CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), :cat, :kind, :title, :body,
                    CAST(:room AS uuid), CAST(:msg AS uuid), :rtype, CAST(:rid AS uuid), :rpath,
                    :ek, :gkey, CAST(:parentStudent AS uuid), :prio, CAST(:payload AS jsonb)
                )
                ON CONFLICT (organization_id, person_id, event_key) WHERE event_key IS NOT NULL DO NOTHING
                RETURNING
                    id::text, category, kind, title, body,
                    room_id::text AS "roomId", message_id::text AS "messageId",
                    resource_type AS "resourceType", resource_id::text AS "resourceId",
                    resource_path AS "resourcePath", group_key AS "groupKey",
                    priority, created_at::text AS "createdAt"',
                [
                    ':org' => $organizationId,
                    ':person' => $personId,
                    ':account' => $accountId,
                    ':cat' => $cat,
                    ':kind' => $kind,
                    ':title' => mb_substr($title, 0, 255),
                    ':body' => $body,
                    ':room' => $roomId,
                    ':msg' => $messageId,
                    ':rtype' => $resourceType,
                    ':rid' => $resourceId,
                    ':rpath' => $resourcePath,
                    ':ek' => $eventKey,
                    ':gkey' => $resolvedGroupKey,
                    ':parentStudent' => $parentStudentId,
                    ':prio' => $prio,
                    ':payload' => $payload === [] ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR),
                ],
            )->queryOne();

            if (!is_array($row)) {
                return null;
            }

            $row['payload'] = $payload;
            $this->realtime->publish(
                organizationId: $organizationId,
                channel: 'user:' . $personId,
                eventType: 'notification.created',
                payload: ['priority' => $prio, 'family' => $parentStudentId !== null, 'category' => $cat, 'present' => $personPref['realtime'], 'targetAccountId' => $accountId],
                actorAccountId: $accountId,
                actorPersonId: null,
                targetPersonIds: [$personId],
                aggregateType: 'notification',
                aggregateId: (string) $row['id'],
            );

            return $row;
        });
    }

    /**
     * Batch-inserts notifications for multiple recipients and returns outbox event specs
     * so callers inside a transaction can publish them in one batch and push after commit.
     *
     * @param list<string> $personIds
     * @param array<string, mixed> $payload
     * @return list<\App\Realtime\Application\RealtimeEvent>
     */
    public function notifyBatch(
        string $organizationId,
        array $personIds,
        string $category,
        string $kind,
        string $title,
        string $body = '',
        ?string $roomId = null,
        ?string $messageId = null,
        ?string $resourceType = null,
        ?string $resourceId = null,
        ?string $resourcePath = null,
        string $priority = 'normal',
        array $payload = [],
        ?string $eventKey = null,
    ): array {
        $cleanPersonIds = array_values(array_unique(array_filter($personIds, static fn(string $p): bool => $p !== '')));
        if ($cleanPersonIds === []) {
            return [];
        }

        $cat = in_array($category, self::CATEGORIES, true) ? $category : 'general';
        $prio = in_array($priority, ['low', 'normal', 'high', 'urgent'], true) ? $priority : 'normal';
        $cleanTitle = mb_substr($title, 0, 255);
        $payloadJson = $payload === [] ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR);

        $prefs = $this->resolveChannelPreferences($organizationId, $cleanPersonIds, $cat);
        $allowedInAppIds = array_values(array_filter(
            $cleanPersonIds,
            static fn(string $pid): bool => ($prefs[$pid]['inApp'] ?? true) === true,
        ));
        if ($allowedInAppIds === []) {
            return [];
        }

        $valuesSql = [];
        $params = [
            ':org' => $organizationId,
            ':cat' => $cat,
            ':kind' => $kind,
            ':title' => $cleanTitle,
            ':body' => $body,
            ':room' => $roomId,
            ':msg' => $messageId,
            ':rtype' => $resourceType,
            ':rid' => $resourceId,
            ':rpath' => $resourcePath,
            ':prio' => $prio,
            ':payload' => $payloadJson,
            ':ek' => $eventKey,
        ];
        foreach ($allowedInAppIds as $i => $pid) {
            $valuesSql[] = sprintf(
                '(CAST(:org AS uuid), CAST(:person%d AS uuid), :cat, :kind, :title, :body, CAST(:room AS uuid), CAST(:msg AS uuid), :rtype, CAST(:rid AS uuid), :rpath, :prio, CAST(:payload AS jsonb), :ek)',
                $i,
            );
            $params[':person' . $i] = $pid;
        }

        $rows = $this->db->createCommand(
            'INSERT INTO notifications.items (
                organization_id, person_id, category, kind, title, body,
                room_id, message_id, resource_type, resource_id, resource_path,
                priority, payload, event_key
             ) VALUES ' . implode(', ', $valuesSql) . '
             ON CONFLICT (organization_id, person_id, event_key) WHERE event_key IS NOT NULL DO NOTHING
             RETURNING id::text, person_id::text AS "personId"',
            $params,
        )->queryAll();

        $eventSpecs = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $pid = (string) ($r['personId'] ?? '');
            if ($pid === '') {
                continue;
            }
            $eventSpecs[] = [
                'organizationId' => $organizationId,
                'channel' => 'user:' . $pid,
                'eventType' => 'notification.created',
                'payload' => ['priority' => $prio, 'category' => $cat, 'present' => $prefs[$pid]['realtime'] ?? true],
                'actorAccountId' => null,
                'actorPersonId' => null,
                'targetPersonIds' => [$pid],
                'aggregateType' => 'notification',
                'aggregateId' => (string) $r['id'],
            ];
        }

        return $this->realtime->publishBatch($eventSpecs);
    }

    /**
     * Resolves per-recipient inApp and realtime preferences for a notification category.
     * Security notifications are never suppressed.
     *
     * @param list<string> $personIds
     * @return array<string, array{inApp: bool, realtime: bool}>
     */
    private function resolveChannelPreferences(string $organizationId, array $personIds, string $category): array
    {
        if ($category === 'security' || $personIds === []) {
            return [];
        }

        $rows = $this->db->createCommand(
            'SELECT DISTINCT ON (a.person_id)
                    a.person_id::text AS "personId",
                    COALESCE(p.in_app, true) AS "inApp",
                    COALESCE(p.realtime, true) AS "realtime"
             FROM core.accounts a
             LEFT JOIN notifications.preferences p
               ON p.account_id = a.id
              AND p.category = :cat
              AND p.organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
             WHERE a.person_id = ANY(CAST(:persons AS uuid[]))
               AND a.status = \'active\'
             ORDER BY a.person_id, (p.organization_id = CAST(:org AS uuid)) DESC NULLS LAST',
            [
                ':cat' => $category,
                ':org' => $organizationId,
                ':zero' => self::ZERO_ORG,
                ':persons' => '{' . implode(',', $personIds) . '}',
            ],
        )->queryAll();

        $out = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $pid = (string) ($row['personId'] ?? '');
            if ($pid !== '') {
                $out[$pid] = [
                    'inApp' => (bool) ($row['inApp'] ?? true),
                    'realtime' => (bool) ($row['realtime'] ?? true),
                ];
            }
        }
        return $out;
    }

    /**
     * @param array<array-key, mixed> $personIds
     * @return list<\App\Realtime\Application\RealtimeEvent>
     */
    public function notifyRoomMessage(
        string $organizationId,
        array $personIds,
        string $roomId,
        string $messageId,
        string $senderPersonId,
        string $title,
        string $preview,
    ): array {
        $recipients = [];
        foreach ($personIds as $personId) {
            if (is_string($personId)) {
                $recipients[] = $personId;
            }
        }
        return $this->notifyBatch(
            organizationId: $organizationId,
            personIds: $recipients,
            category: 'message',
            kind: 'message',
            title: $title,
            body: $preview,
            roomId: $roomId,
            messageId: $messageId,
            resourceType: 'chat_room',
            resourceId: $roomId,
            resourcePath: '/chat/' . $roomId,
            payload: ['roomId' => $roomId, 'messageId' => $messageId, 'senderPersonId' => $senderPersonId],
            eventKey: 'chat:message:' . $messageId,
        );
    }

    /** Marks notices only through the confirmed cursor and returns a private inbox invalidation. */
    public function markRoomRead(
        string $organizationId,
        string $personId,
        string $roomId,
        string $messageId,
        string $messageCreatedAt,
    ): ?RealtimeEvent {
        $changed = $this->db->createCommand(
            'UPDATE notifications.items n SET read_at = now()
             FROM chat.messages m
             WHERE n.organization_id = CAST(:org AS uuid) AND n.person_id = CAST(:person AS uuid)
               AND n.room_id = CAST(:room AS uuid) AND n.read_at IS NULL
               AND m.id = n.message_id AND m.room_id = n.room_id AND m.organization_id = n.organization_id
               AND (m.created_at, m.id) <= (CAST(:at AS timestamptz), CAST(:message AS uuid))',
            [
                ':org' => $organizationId,
                ':person' => $personId,
                ':room' => $roomId,
                ':message' => $messageId,
                ':at' => $messageCreatedAt,
            ],
        )->execute();
        if ($changed === 0) {
            return null;
        }

        return $this->realtime->publish(
            organizationId: $organizationId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'room_read', 'unreadCount' => $this->unreadCount($organizationId, $personId)],
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $personId,
        );
    }

    /** @return array{read: true, unreadCount: int} */
    public function markRead(AuthenticatedIdentity $identity, string $organizationId, string $id, ?string $studentId = null): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;
        $notifId = RealtimeService::assertUuid($id, 'id');

        $updated = $this->db->createCommand(
            'UPDATE notifications.items SET read_at = COALESCE(read_at, now())
             WHERE id = CAST(:id AS uuid) AND archived_at IS NULL AND ' . $visibility . '
             RETURNING id::text',
            [...$params, ':id' => $notifId],
        )->queryScalar();
        if (!is_string($updated)) {
            throw new HttpError(404, 'not_found');
        }

        $unread = $this->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notification.read',
            payload: ['id' => $notifId, 'unreadCount' => $unread, 'family' => $studentId !== null],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $notifId,
        );

        return ['read' => true, 'unreadCount' => $unread];
    }

    /** @return array{readAll: true, unreadCount: int} */
    public function markAllRead(AuthenticatedIdentity $identity, string $organizationId, ?string $category = null, ?string $studentId = null): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $sql = 'UPDATE notifications.items SET read_at = now()
                WHERE read_at IS NULL AND archived_at IS NULL AND ' . $visibility;
        if ($category !== null && in_array($category, self::CATEGORIES, true)) {
            $sql .= ' AND category = :category';
            $params[':category'] = $category;
        }
        $this->db->createCommand($sql, $params)->execute();

        $unread = $this->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notification.read_all',
            payload: ['category' => $category, 'unreadCount' => $unread, 'family' => $studentId !== null],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $personId,
        );

        return ['readAll' => true, 'unreadCount' => $unread];
    }

    /**
     * Marks a batch of notification IDs (or category/all) as read and emits notifications.updated.
     *
     * @param array<string, mixed> $input
     * @return array{updated: int, ids: list<string>, unreadCount: int}
     */
    public function bulkRead(AuthenticatedIdentity $identity, string $organizationId, array $input, ?string $studentId = null): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $ids = $this->extractUuidList($input['ids'] ?? null);
        $category = is_string($input['category'] ?? null) && in_array($input['category'], self::CATEGORIES, true)
            ? $input['category'] : null;
        $all = ($input['all'] ?? false) === true;

        if ($ids === [] && $category === null && !$all) {
            return ['updated' => 0, 'ids' => [], 'unreadCount' => $this->countUnread($visibility, $recipient)];
        }

        $unreadState = ($input['read'] ?? true) === false;
        $sql = $unreadState
            ? 'UPDATE notifications.items SET read_at = NULL WHERE read_at IS NOT NULL AND archived_at IS NULL AND ' . $visibility
            : 'UPDATE notifications.items SET read_at = now() WHERE read_at IS NULL AND archived_at IS NULL AND ' . $visibility;
        if ($ids !== []) {
            $sql .= ' AND id = ANY(CAST(:ids AS uuid[]))';
            $params[':ids'] = '{' . implode(',', $ids) . '}';
        } elseif ($category !== null) {
            $sql .= ' AND category = :category';
            $params[':category'] = $category;
        }
        $sql .= ' RETURNING id::text';

        /** @var list<string> $updatedIds */
        $updatedIds = $this->db->createCommand($sql, $params)->queryColumn();

        $unread = $this->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'bulk_read', 'updated' => count($updatedIds), 'unreadCount' => $studentId === null ? $unread : null, 'family' => $studentId !== null],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $personId,
        );

        return ['updated' => count($updatedIds), 'ids' => $updatedIds, 'unreadCount' => $unread];
    }

    /**
     * Archives a batch of notifications (by IDs, category, or readOnly) and emits notifications.updated.
     *
     * @param array<string, mixed> $input
     * @return array{archived: int, ids: list<string>, unreadCount: int}
     */
    public function bulkArchive(AuthenticatedIdentity $identity, string $organizationId, array $input, ?string $studentId = null): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $ids = $this->extractUuidList($input['ids'] ?? null);
        $category = is_string($input['category'] ?? null) && in_array($input['category'], self::CATEGORIES, true)
            ? $input['category'] : null;
        $readOnly = ($input['readOnly'] ?? false) === true;
        $all = ($input['all'] ?? false) === true;

        if ($ids === [] && $category === null && !$readOnly && !$all) {
            return ['archived' => 0, 'ids' => [], 'unreadCount' => $this->countUnread($visibility, $recipient)];
        }

        $restore = ($input['archived'] ?? true) === false;
        $sql = $restore
            ? 'UPDATE notifications.items SET archived_at = NULL WHERE archived_at IS NOT NULL AND ' . $visibility
            : 'UPDATE notifications.items SET archived_at = now() WHERE archived_at IS NULL AND ' . $visibility;
        if ($ids !== []) {
            $sql .= ' AND id = ANY(CAST(:ids AS uuid[]))';
            $params[':ids'] = '{' . implode(',', $ids) . '}';
        } else {
            if ($category !== null) {
                $sql .= ' AND category = :category';
                $params[':category'] = $category;
            }
            if ($readOnly) {
                $sql .= ' AND read_at IS NOT NULL';
            }
        }
        $sql .= ' RETURNING id::text';

        /** @var list<string> $archivedIds */
        $archivedIds = $this->db->createCommand($sql, $params)->queryColumn();

        $unread = $this->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'bulk_archive', 'archived' => count($archivedIds), 'unreadCount' => $studentId === null ? $unread : null, 'family' => $studentId !== null],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'notification',
            aggregateId: $personId,
        );

        return ['archived' => count($archivedIds), 'ids' => $archivedIds, 'unreadCount' => $unread];
    }

    /** @return array<string, mixed> */
    public function resolvePushClick(AuthenticatedIdentity $identity, string $token): array
    {
        $delivery = RealtimeService::assertUuid($token, 'delivery');
        $row = $this->db->createCommand(
            "SELECT n.organization_id::text AS org, n.id::text, n.parent_student_id::text AS student
             FROM notifications.push_deliveries d
             JOIN notifications.push_subscriptions s ON s.id = d.subscription_id
             JOIN notifications.items n ON n.id = d.notification_id
               AND n.organization_id = s.organization_id AND n.person_id = s.person_id
             WHERE d.click_token = CAST(:token AS uuid)
               AND s.account_id = CAST(:account AS uuid) AND s.person_id = CAST(:person AS uuid)
               AND s.revoked_at IS NULL AND n.created_at >= now() - interval '7 days'",
            [':token' => $delivery, ':account' => $identity->accountId, ':person' => $identity->personId],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'not_found');
        }
        $org = (string) $row['org'];
        $student = $row['student'];
        $list = $this->listNotifications(
            $identity,
            $org,
            ['id' => $row['id'], 'includeArchived' => true, 'limit' => 1],
            is_string($student) ? $student : null,
        );
        if ($list['items'] === []) {
            throw new HttpError(404, 'not_found');
        }
        return ['organizationId' => $org, 'item' => $list['items'][0]];
    }

    /** @return array<string, mixed> */
    public function deliverySettings(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->assertAccess($identity, $organizationId);
        $row = $this->db->createCommand(
            "SELECT to_char(quiet_start, 'HH24:MI') AS \"quietStart\", to_char(quiet_end, 'HH24:MI') AS \"quietEnd\",
                    timezone, display_toasts AS \"displayToasts\", vibrate,
                    COALESCE(notifications.quiet_until(delivery_settings, now()) > now(), false) AS quiet
             FROM notifications.delivery_settings
             WHERE account_id = CAST(:account AS uuid) AND organization_id = CAST(:org AS uuid)",
            [':account' => $identity->accountId, ':org' => $organizationId],
        )->queryOne();
        return is_array($row) ? $row : [
            'quietStart' => null, 'quietEnd' => null, 'timezone' => $identity->timezone ?? 'UTC',
            'displayToasts' => true, 'vibrate' => false, 'quiet' => false,
        ];
    }

    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateDeliverySettings(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $person = $this->assertAccess($identity, $organizationId);
        $start = $input['quietStart'] ?? null;
        $end = $input['quietEnd'] ?? null;
        $timezone = $input['timezone'] ?? null;
        $validTime = static fn(mixed $time): bool => is_string($time) && preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]$/D', $time) === 1;
        if ((($start !== null || $end !== null) && (!$validTime($start) || !$validTime($end) || $start === $end))
            || !is_string($timezone) || !in_array($timezone, \DateTimeZone::listIdentifiers(), true)
            || !is_bool($input['displayToasts'] ?? null) || !is_bool($input['vibrate'] ?? null)) {
            throw new HttpError(422, 'invalid_notification_preference');
        }
        $this->db->createCommand(
            'INSERT INTO notifications.delivery_settings
                (account_id, organization_id, quiet_start, quiet_end, timezone, display_toasts, vibrate)
             VALUES (CAST(:account AS uuid), CAST(:org AS uuid), CAST(:start AS time), CAST(:end AS time),
                 :timezone, :displayToasts, :vibrate)
             ON CONFLICT (account_id, organization_id) DO UPDATE SET quiet_start = EXCLUDED.quiet_start,
                quiet_end = EXCLUDED.quiet_end, timezone = EXCLUDED.timezone, display_toasts = EXCLUDED.display_toasts,
                vibrate = EXCLUDED.vibrate, updated_at = now()',
            [
                ':account' => $identity->accountId, ':org' => $organizationId, ':start' => $start, ':end' => $end,
                ':timezone' => $timezone, ':displayToasts' => $input['displayToasts'], ':vibrate' => $input['vibrate'],
            ],
        )->execute();
        $this->realtime->publish(
            organizationId: $organizationId,
            channel: 'user:' . $person,
            eventType: 'notification.settings.updated',
            payload: [],
            targetPersonIds: [$person],
        );
        return $this->deliverySettings($identity, $organizationId);
    }

    /**
     * Reports Web Push (VAPID) configuration and subscription state honestly.
     *
     * @return array{configured: bool, active: bool, status: string, vapidPublicKey: ?string, subscriptionCount: int, reason: ?string}
     */
    public function pushStatus(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        return $this->buildPushStatus($identity->accountId, $orgId);
    }

    /** @return array{configured: bool, active: bool, status: string, vapidPublicKey: ?string, subscriptionCount: int, reason: ?string} */
    private function buildPushStatus(string $accountId, string $orgId, ?string $subscriptionId = null): array
    {
        $subscriptionId = $subscriptionId !== null
            ? RealtimeService::assertUuid($subscriptionId, 'subscriptionId')
            : null;
        $countRaw = $this->db->createCommand(
            'SELECT count(*) FROM notifications.push_subscriptions
             WHERE account_id = CAST(:account AS uuid)
               AND organization_id = CAST(:org AS uuid)
               AND revoked_at IS NULL AND (CAST(:device AS uuid) IS NULL OR id = CAST(:device AS uuid))',
            [':account' => $accountId, ':org' => $orgId, ':device' => $subscriptionId],
        )->queryScalar();
        $subscriptionCount = is_numeric($countRaw) ? (int) $countRaw : 0;

        if (!WebPushDelivery::keysConfigured()) {
            return [
                'configured' => false,
                'active' => false,
                'status' => 'not_configured',
                'vapidPublicKey' => null,
                'subscriptionCount' => $subscriptionCount,
                'reason' => 'vapid_keys_not_configured',
            ];
        }

        $available = WebPushDelivery::available();
        return [
            'configured' => $available,
            'active' => $available && $subscriptionCount > 0,
            'status' => !$available ? 'delivery_unavailable' : ($subscriptionCount > 0 ? 'active' : 'unsubscribed'),
            'vapidPublicKey' => $available ? WebPushDelivery::publicKey() : null,
            'subscriptionCount' => $subscriptionCount,
            'reason' => $available ? null : 'web_push_delivery_unavailable',
        ];
    }

    /**
     * Batch-checks whether notification targets are still active and not trashed/deleted.
     *
     * @param list<array<string, mixed>> $rows
     * @return array<string, bool>
     */
    private function resolveResourceAvailability(string $orgId, array $rows): array
    {
        /** @var array<string, list<string>> $byType */
        $byType = [];
        $allIds = [];
        foreach ($rows as $row) {
            $type = $row['resourceType'] ?? null;
            $id = $row['resourceId'] ?? null;
            if (is_string($type) && $type !== '' && is_string($id) && $id !== '') {
                $lid = strtolower($id);
                $byType[$type][$lid] = $lid;
                $allIds[$lid] = $lid;
            }
            $msgId = $row['messageId'] ?? null;
            if (is_string($msgId) && $msgId !== '') {
                $lmid = strtolower($msgId);
                $byType['chat_message'][$lmid] = $lmid;
                $allIds[$lmid] = $lmid;
            }
        }
        if ($allIds === []) {
            return [];
        }

        $result = [];
        foreach ($byType as $type => $idMap) {
            foreach ($idMap as $lid) {
                $result[$type . ':' . $lid] = true;
            }
        }

        $hasWorkspace = $this->db->createCommand("SELECT to_regclass('workspace.trash_items') IS NOT NULL")->queryScalar();
        if (in_array($hasWorkspace, [true, 1, '1', 't'], true)) {
            $trashedRows = $this->db->createCommand(
                "SELECT entity_type, entity_id::text AS entity_id
                 FROM workspace.trash_items
                 WHERE organization_id = CAST(:org AS uuid)
                   AND restore_status = 'trashed'
                   AND entity_id = ANY(CAST(:ids AS uuid[]))",
                [':org' => $orgId, ':ids' => '{' . implode(',', array_values($allIds)) . '}'],
            )->queryAll();
            $trashedById = [];
            foreach ($trashedRows as $tr) {
                $tid = strtolower((string) ($tr['entity_id'] ?? ''));
                $ttype = (string) ($tr['entity_type'] ?? '');
                if ($tid !== '') {
                    $trashedById[$tid] = true;
                    $result[$ttype . ':' . $tid] = false;
                }
            }
            foreach ($byType as $type => $idMap) {
                foreach ($idMap as $lid) {
                    if (isset($trashedById[$lid])) {
                        $result[$type . ':' . $lid] = false;
                    }
                }
            }
        }

        $checks = [
            'storage.file' => 'SELECT id::text FROM storage.files WHERE id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL',
            'file' => 'SELECT id::text FROM storage.files WHERE id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL',
            'media.asset' => "SELECT id::text FROM media.assets WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'CANCELLED'",
            'media' => "SELECT id::text FROM media.assets WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'CANCELLED'",
            'activity' => "SELECT id::text FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'ARCHIVED'",
            'activity.definition' => "SELECT id::text FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'ARCHIVED'",
            'chat_room' => 'SELECT id::text FROM chat.rooms WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND archived_at IS NULL',
            'chat.room' => 'SELECT id::text FROM chat.rooms WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND archived_at IS NULL',
            'chat_message' => 'SELECT id::text FROM chat.messages WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND deleted_for_all = false',
            'homework' => 'SELECT id::text FROM education.homework_assignments WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND archived_at IS NULL',
            'lesson' => "SELECT id::text FROM education.lessons WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND status <> 'cancelled'",
        ];

        foreach ($checks as $type => $sql) {
            $resourceIds = $byType[$type] ?? [];
            if ($resourceIds === []) {
                continue;
            }
            if ($type === 'homework' || $type === 'lesson') {
                $tbl = $type === 'homework' ? 'education.homework_assignments' : 'education.lessons';
                $exists = $this->db->createCommand("SELECT to_regclass(:tbl) IS NOT NULL", [':tbl' => $tbl])->queryScalar();
                if (!in_array($exists, [true, 1, '1', 't'], true)) {
                    foreach ($resourceIds as $id) {
                        $result[$type . ':' . $id] = false;
                    }
                    continue;
                }
            }
            $idsParam = '{' . implode(',', $resourceIds) . '}';
            $params = str_contains($sql, ':org')
                ? [':org' => $orgId, ':ids' => $idsParam]
                : [':ids' => $idsParam];
            $liveRows = $this->db->createCommand($sql, $params)->queryColumn();
            $liveSet = [];
            foreach ($liveRows as $liveId) {
                $liveSet[strtolower((string) $liveId)] = true;
            }
            foreach ($resourceIds as $lid) {
                if (!isset($liveSet[$lid])) {
                    $result[$type . ':' . $lid] = false;
                }
            }
        }

        return $result;
    }

    /** @return list<string> */
    private function extractUuidList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach (array_slice($raw, 0, 200) as $item) {
            if (is_string($item) && $item !== '') {
                $out[] = RealtimeService::assertUuid($item, 'ids');
            }
        }
        return array_values(array_unique($out));
    }

    /** @return list<array<string, mixed>> */
    public function preferences(AuthenticatedIdentity $identity, string $organizationId): array
    {
        $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $rows = $this->db->createCommand(
            'SELECT DISTINCT ON (category) category, in_app AS "inApp", realtime, web_push AS "webPush", email, sound
             FROM notifications.preferences
             WHERE account_id = CAST(:account AS uuid) AND organization_id IN (CAST(:org AS uuid), CAST(:zero AS uuid))
             ORDER BY category, (organization_id = CAST(:org AS uuid)) DESC',
            [':account' => $identity->accountId, ':org' => $orgId, ':zero' => self::ZERO_ORG],
        )->queryAll();

        $byCat = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $byCat[(string) $r['category']] = [
                'category' => (string) $r['category'],
                'inApp' => (bool) $r['inApp'],
                'realtime' => (bool) $r['realtime'],
                'webPush' => (bool) $r['webPush'],
                'email' => $r['category'] === 'security' || (bool) $r['email'],
                'sound' => (bool) $r['sound'],
            ];
        }

        $out = [];
        foreach (self::CATEGORIES as $cat) {
            $out[] = $byCat[$cat] ?? [
                'category' => $cat,
                'inApp' => true,
                'realtime' => true,
                'webPush' => true,
                'email' => in_array($cat, ['security', 'assessment', 'homework'], true),
                'sound' => true,
            ];
        }
        return $out;
    }

    /** @param array<string, mixed> $input */
    public function updatePreference(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $cat = is_string($input['category'] ?? null) && in_array($input['category'], self::CATEGORIES, true)
            ? $input['category']
            : throw new HttpError(422, 'invalid_category');

        foreach (['inApp', 'realtime', 'webPush', 'email', 'sound'] as $channel) {
            if (array_key_exists($channel, $input) && !is_bool($input[$channel])) {
                throw new HttpError(422, 'invalid_notification_preference');
            }
        }

        $this->db->createCommand(
            'WITH supplied AS (
                SELECT CAST(:inApp AS boolean) AS in_app, CAST(:realtime AS boolean) AS realtime,
                       CAST(:webPush AS boolean) AS web_push, CAST(:email AS boolean) AS email,
                       CAST(:sound AS boolean) AS sound
             )
             INSERT INTO notifications.preferences (account_id, organization_id, category, in_app, realtime, web_push, email, sound, updated_at)
             SELECT CAST(:account AS uuid), CAST(:org AS uuid), :cat,
                    COALESCE(s.in_app, inherited.in_app, true), COALESCE(s.realtime, inherited.realtime, true),
                    COALESCE(s.web_push, inherited.web_push, true), COALESCE(s.email, inherited.email, :defaultEmail),
                    COALESCE(s.sound, inherited.sound, true), now()
             FROM supplied s
             LEFT JOIN notifications.preferences inherited ON inherited.account_id = CAST(:account AS uuid)
                 AND inherited.organization_id = CAST(:zero AS uuid) AND inherited.category = :cat
             ON CONFLICT (account_id, organization_id, category) DO UPDATE SET
                in_app = COALESCE((SELECT in_app FROM supplied), preferences.in_app),
                realtime = COALESCE((SELECT realtime FROM supplied), preferences.realtime),
                web_push = COALESCE((SELECT web_push FROM supplied), preferences.web_push),
                email = COALESCE((SELECT email FROM supplied), preferences.email),
                sound = COALESCE((SELECT sound FROM supplied), preferences.sound),
                updated_at = now()',
            [
                ':account' => $identity->accountId,
                ':org' => $orgId,
                ':zero' => self::ZERO_ORG,
                ':cat' => $cat,
                ':defaultEmail' => in_array($cat, ['security', 'assessment', 'homework'], true),
                ':inApp' => $input['inApp'] ?? null,
                ':realtime' => $input['realtime'] ?? null,
                ':webPush' => $input['webPush'] ?? null,
                ':email' => $cat === 'security' ? true : ($input['email'] ?? null),
                ':sound' => $input['sound'] ?? null,
            ],
        )->execute();

        return ['items' => $this->preferences($identity, $orgId)];
    }

    /** @param array<string, mixed> $input */
    public function registerPushSubscription(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rawEndpoint = $input['endpoint'] ?? null;
        $endpoint = is_string($rawEndpoint) ? trim($rawEndpoint) : '';
        if ($endpoint === '') {
            throw new HttpError(422, 'invalid_push_endpoint');
        }

        $key = $input['p256dh'] ?? null;
        $auth = $input['authSecret'] ?? null;
        if (!is_string($key) || !preg_match('/^[A-Za-z0-9_-]{87}$/D', $key)
            || !is_string($auth) || !preg_match('/^[A-Za-z0-9_-]{22}$/D', $auth)) {
            throw new HttpError(422, 'invalid_push_keys');
        }
        if (!WebPushDelivery::available()) {
            throw new HttpError(503, 'web_push_delivery_unavailable');
        }
        if (WebPushDelivery::allowedHost($endpoint) === null) {
            throw new HttpError(422, 'invalid_push_endpoint');
        }

        $rawLabel = $input['deviceLabel'] ?? null;
        $label = is_string($rawLabel) ? mb_substr($rawLabel, 0, 120) : 'Browser';
        $id = $this->db->transaction(function () use ($identity, $orgId, $personId, $endpoint, $key, $auth, $label): string {
            // One browser endpoint can be enabled in several organizations of the same account.
            // Serialize reassignment before revoking registrations from the previous account.
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:endpoint, 4729))',
                [':endpoint' => $endpoint],
            )->queryScalar();
            $this->db->createCommand(
                'UPDATE notifications.push_subscriptions SET revoked_at = now()
                 WHERE endpoint = :endpoint AND account_id <> CAST(:account AS uuid) AND revoked_at IS NULL',
                [':endpoint' => $endpoint, ':account' => $identity->accountId],
            )->execute();
            return (string) $this->db->createCommand(
                'INSERT INTO notifications.push_subscriptions (account_id, person_id, organization_id, endpoint, p256dh, auth_secret, device_label, revoked_at)
                 VALUES (CAST(:account AS uuid), CAST(:person AS uuid), CAST(:org AS uuid), :endpoint, :p256dh, :auth, :label, NULL)
                 ON CONFLICT (account_id, organization_id, endpoint) DO UPDATE SET
                    person_id = EXCLUDED.person_id,
                    p256dh = EXCLUDED.p256dh,
                    auth_secret = EXCLUDED.auth_secret,
                    device_label = EXCLUDED.device_label,
                    revoked_at = NULL
                 RETURNING id::text',
                [
                    ':account' => $identity->accountId,
                    ':person' => $personId,
                    ':org' => $orgId,
                    ':endpoint' => $endpoint,
                    ':p256dh' => $key,
                    ':auth' => $auth,
                    ':label' => $label,
                ],
            )->queryScalar();
        });

        return ['id' => $id, 'registered' => true];
    }

    public function revokePushSubscription(AuthenticatedIdentity $identity, string $organizationId, string $id): array
    {
        $this->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $subId = RealtimeService::assertUuid($id, 'id');
        $this->db->createCommand(
            'UPDATE notifications.push_subscriptions SET revoked_at = now()
             WHERE id = CAST(:id AS uuid) AND account_id = CAST(:account AS uuid)
               AND organization_id = CAST(:org AS uuid) AND revoked_at IS NULL',
            [':id' => $subId, ':account' => $identity->accountId, ':org' => $orgId],
        )->execute();
        return ['revoked' => true];
    }

    private function assertAccess(AuthenticatedIdentity $identity, string $organizationId): string
    {
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->organizations->activeMember($personId, $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        if (!$this->permissions->hasPermission($identity->accountId, 'notifications.use')) {
            throw new HttpError(403, 'access_denied');
        }
        return $personId;
    }
}
