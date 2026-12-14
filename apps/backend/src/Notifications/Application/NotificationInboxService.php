<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Api\Shared\OffsetPagination;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Notification inbox reads, unread counters, read/archive mutations, and push-click resolution.
 */
final readonly class NotificationInboxService
{
    public function __construct(
        private ConnectionInterface $db,
        private NotificationAccess $access,
        private NotificationPreferencesService $preferences,
        private RealtimeService $realtime,
    ) {}

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, hasMore: bool, offset: int, total?: int, unreadCount: int, pushStatus: array<string, mixed>, groups?: list<array<string, mixed>>}
     */
    public function listNotifications(AuthenticatedIdentity $identity, string $organizationId, array $query = [], ?string $studentId = null): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $unreadOnly = ($query['unreadOnly'] ?? '') === '1' || ($query['unreadOnly'] ?? false) === true || ($query['unreadOnly'] ?? '') === 'true';
        $grouped = ($query['grouped'] ?? '') === '1' || ($query['grouped'] ?? false) === true || ($query['grouped'] ?? '') === 'true';
        $includeArchived = ($query['includeArchived'] ?? '') === '1' || ($query['includeArchived'] ?? false) === true;
        $includeTotal = ($query['includeTotal'] ?? '') === '1' || ($query['includeTotal'] ?? false) === true;
        $categoriesFilter = [];
        $rawCategoryQuery = $query['category'] ?? null;
        if (is_string($rawCategoryQuery) && $rawCategoryQuery !== '') {
            foreach (explode(',', $rawCategoryQuery) as $rawCat) {
                $trimmed = trim($rawCat);
                if (in_array($trimmed, NotificationAccess::CATEGORIES, true)) {
                    $categoriesFilter[] = $trimmed;
                }
            }
            $categoriesFilter = array_values(array_unique($categoriesFilter));
        }

        $where = $visibility;
        if (!$includeArchived) {
            $where .= ' AND archived_at IS NULL';
        }
        $params = $recipient;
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

        $search = isset($query['q'])
            ? OffsetPagination::fromQuery(['q' => $query['q']], withSearch: true)->search
            : '';
        if ($search !== '') {
            $matches = [];
            if ($studentId === null) {
                $matches[] = "strpos(lower(concat_ws(chr(10), title, body)), lower(:search)) > 0";
                $params[':search'] = $search;
            }
            $rawKinds = $query['searchKinds'] ?? null;
            if (is_string($rawKinds)) {
                $kinds = array_values(array_unique(array_filter(
                    explode(',', $rawKinds, 101),
                    NotificationTypeRegistry::isKnown(...),
                )));
                if ($kinds !== []) {
                    $matches[] = 'kind = ANY(CAST(:searchKinds AS text[]))';
                    $params[':searchKinds'] = '{' . implode(',', $kinds) . '}';
                }
            }
            // Family inboxes expose localized event labels and redact stored text.
            $where .= $matches === [] ? ' AND FALSE' : ' AND (' . implode(' OR ', $matches) . ')';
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
            [...$params, ':limit' => $limit + 1, ':offset' => $offset],
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        /** @var list<array<string, mixed>> $typedRows */
        $typedRows = $rows;
        ['available' => $availability, 'fileNames' => $fileNames] = $this->access->resolveResources(
            $orgId,
            $typedRows,
            $personId,
            $studentId === null ? $identity->accountId : null,
        );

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
            $resourceKey = $rtype !== null && $rid !== null ? $rtype . ':' . strtolower($rid) : null;
            $resAvail = $resourceKey === null || ($availability[$resourceKey] ?? true);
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
            if ($resAvail && $resourceKey !== null && isset($fileNames[$resourceKey])
                && $r['category'] === 'media'
                && in_array($r['kind'], ['media_processing_completed', 'media_processing_failed'], true)
            ) {
                $r['fileName'] = $fileNames[$resourceKey];
            }
            $items[] = $r;
        }

        $response = [
            'items' => $items,
            'hasMore' => $hasMore,
            'offset' => $offset,
            'unreadCount' => $this->access->countUnread($visibility, $recipient),
            'pushStatus' => $this->preferences->buildPushStatus(
                $identity->accountId,
                $orgId,
                is_string($query['subscriptionId'] ?? null) ? (string) $query['subscriptionId'] : null,
            ),
        ];

        if ($includeTotal) {
            $response['total'] = (int) $this->db->createCommand(
                "SELECT count(*) FROM notifications.items WHERE {$where}",
                $params,
            )->queryScalar();
        }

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
        return $this->access->countUnread(
            'organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
             AND (account_id IS NULL OR account_id = CAST(:account AS uuid)) AND ' . NotificationAccess::PERSONAL_VISIBILITY
                . ' AND ' . NotificationAccess::BILLING_VISIBILITY,
            [':org' => $organizationId, ':person' => $personId, ':account' => $accountId,
                ':billingBinding' => $this->access->billingBinding($organizationId, $accountId)],
        );
    }

    public function inboxUnreadCount(AuthenticatedIdentity $identity, string $organizationId, ?string $studentId = null): int
    {
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $personId = $this->access->assertAccess($identity, $orgId);
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);
        return $this->access->countUnread($visibility, $recipient);
    }

    /** @return array{read: true, unreadCount: int} */
    public function markRead(AuthenticatedIdentity $identity, string $organizationId, string $id, ?string $studentId = null): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);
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

        $unread = $this->access->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notification.read',
            payload: ['id' => $notifId, 'unreadCount' => $unread, 'family' => $studentId !== null, 'targetAccountId' => $identity->accountId],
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
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $sql = 'UPDATE notifications.items SET read_at = now()
                WHERE read_at IS NULL AND archived_at IS NULL AND ' . $visibility;
        if ($category !== null && in_array($category, NotificationAccess::CATEGORIES, true)) {
            $sql .= ' AND category = :category';
            $params[':category'] = $category;
        }
        $this->db->createCommand($sql, $params)->execute();

        $unread = $this->access->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notification.read_all',
            payload: ['category' => $category, 'unreadCount' => $unread, 'family' => $studentId !== null, 'targetAccountId' => $identity->accountId],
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
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $ids = $this->access->extractUuidList($input['ids'] ?? null);
        $category = is_string($input['category'] ?? null) && in_array($input['category'], NotificationAccess::CATEGORIES, true)
            ? $input['category'] : null;
        $all = ($input['all'] ?? false) === true;

        if ($ids === [] && $category === null && !$all) {
            return ['updated' => 0, 'ids' => [], 'unreadCount' => $this->access->countUnread($visibility, $recipient)];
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

        $unread = $this->access->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'bulk_read', 'updated' => count($updatedIds), 'unreadCount' => $studentId === null ? $unread : null, 'family' => $studentId !== null, 'targetAccountId' => $identity->accountId],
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
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        [$visibility, $recipient] = $this->access->recipientFilter($identity, $orgId, $personId, $studentId);
        $params = $recipient;

        $ids = $this->access->extractUuidList($input['ids'] ?? null);
        $category = is_string($input['category'] ?? null) && in_array($input['category'], NotificationAccess::CATEGORIES, true)
            ? $input['category'] : null;
        $readOnly = ($input['readOnly'] ?? false) === true;
        $all = ($input['all'] ?? false) === true;

        if ($ids === [] && $category === null && !$readOnly && !$all) {
            return ['archived' => 0, 'ids' => [], 'unreadCount' => $this->access->countUnread($visibility, $recipient)];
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

        $unread = $this->access->countUnread($visibility, $recipient);
        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'notifications.updated',
            payload: ['action' => 'bulk_archive', 'archived' => count($archivedIds), 'unreadCount' => $studentId === null ? $unread : null, 'family' => $studentId !== null, 'targetAccountId' => $identity->accountId],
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
        return [
            'organizationId' => $org,
            'item' => $list['items'][0],
            'parentStudentId' => is_string($student) ? $student : null,
        ];
    }
}
