<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Activity\Application\ActivityAccess;
use App\Chat\Application\ChatRoomVisibility;
use App\Core\Account\Application\GetAccount;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\DeviceManagement\Application\DeviceAccess;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\ParentScope;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Shared notification ACL, recipient visibility, resource availability, and UUID helpers.
 */
final readonly class NotificationAccess
{
    public const ZERO_ORG = '00000000-0000-0000-0000-000000000000';
    public const CATEGORIES = NotificationTypeRegistry::CATEGORIES;
    public const RESOURCE_COLUMNS = 'id::text, category, kind, resource_type AS "resourceType", resource_id::text AS "resourceId",
        room_id::text AS "roomId", message_id::text AS "messageId"';
    private const PERSONAL_VISIBILITY = 'parent_student_id IS NULL AND (room_id IS NULL OR room_id = ANY(CAST(:visibleRooms AS uuid[])))
    AND (category <> \'message\' OR room_id IS NOT NULL)
    AND (COALESCE(resource_type, \'\') NOT IN (\'chat_room\', \'chat.room\') OR (room_id IS NOT NULL AND resource_id = room_id))
    AND (resource_type IS DISTINCT FROM \'chat_message\' OR (room_id IS NOT NULL AND message_id IS NOT NULL AND resource_id = message_id))
    AND (kind <> \'activity_assigned\' OR (resource_type = \'activity_assignment\' AND resource_id = ANY(CAST(:visibleAssignments AS uuid[]))))';

    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        public NotificationsAvailability $availability,
        private GetAccount $accounts,
        // Resolve the optional module only for family inbox requests.
        private ?\Closure $educationAccess = null,
        private ?BillingNotificationRecipientPolicy $billing = null,
        private ?NotificationMediaLookup $media = null,
        private ?ChatRoomVisibility $chat = null,
        private ?ActivityAccess $activities = null,
        private ?\Closure $deviceAccess = null,
        private ?\Closure $storageAccess = null,
        private ?\Closure $educationLookup = null,
    ) {}

    public function assertAccess(AuthenticatedIdentity $identity, string $organizationId): string
    {
        $this->availability->assertEnabled($identity->accountId, $organizationId);
        $personId = $identity->personId;
        if ($personId === null || $personId === '' || $this->accounts->activePersonId($identity->accountId) !== $personId) {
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

    /**
     * @param list<string> $personIds
     * @return list<string>
     */
    public function eligibleRecipients(
        string $organizationId,
        array $personIds,
        ?string $accountId,
        ?string $roomId,
        ?string $messageId,
    ): array {
        if ($personIds === []) {
            return [];
        }
        $accounts = $roomId !== null
            ? ($this->chat?->participants($organizationId, $roomId, ['notifications.use'], $messageId) ?? [])
            : array_map(
                static fn(array $member): array => $member['accountIds'],
                $this->organizations->grantedMembers($organizationId, ['notifications.use'], $personIds),
            );
        $accounts = $this->availability->allowedAccounts($accounts, $organizationId);
        return array_values(array_filter(
            $personIds,
            static fn(string $id): bool => isset($accounts[$id]) && ($accountId === null || in_array($accountId, $accounts[$id], true)),
        ));
    }

    public function canDeliverFamilyResource(
        string $organizationId,
        string $personId,
        ?string $accountId,
        ?string $studentId,
        string $kind,
        ?string $resourceId,
    ): bool {
        $type = NotificationTypeRegistry::FAMILY_RESOURCES[$kind] ?? null;
        if ($type === null) {
            return true;
        }
        if ($accountId === null || $studentId === null || $resourceId === null
            || !$this->permissions->hasPermission($accountId, 'notifications.use')) {
            return false;
        }
        $education = $this->educationAccess?->__invoke();
        if (!$education instanceof EducationAccess) {
            return false;
        }
        try {
            $identity = new AuthenticatedIdentity($accountId, $personId, '', [], [], 'en-US', 'UTC');
            $scope = $education->parentScope($identity, $organizationId, $studentId);
            return $education->familyResourceAllowed($scope, $type, $resourceId);
        } catch (EducationError $error) {
            if (in_array($error->status, [403, 404], true)) {
                return false;
            }
            throw new HttpError($error->status, $error->reason);
        }
    }

    /** @return list<array{organization: string, student: string, revoked: bool}> */
    public function familyNoticeAudience(AuthenticatedIdentity $identity): array
    {
        if ($identity->personId === null || !$this->availability->enabled() || !$this->permissions->hasPermission($identity->accountId, 'notifications.use')) {
            return [];
        }
        $education = $this->educationAccess?->__invoke();
        if (!$education instanceof EducationAccess) {
            return [];
        }
        try {
            return array_values(array_filter(
                $education->familyNoticeAudience($identity),
                fn(array $notice): bool => $this->availability->allows($identity->accountId, $notice['organization']),
            ));
        } catch (EducationError $error) {
            if (in_array($error->status, [403, 404], true)) {
                return [];
            }
            throw new HttpError($error->status, $error->reason);
        }
    }

    /** @return array{string, array<non-empty-string, string>, ?ParentScope} */
    public function recipientFilter(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $personId,
        ?string $studentId,
        bool $includeBilling = true,
    ): array {
        $where = 'organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
                  AND (account_id IS NULL OR account_id = CAST(:account AS uuid))';
        $params = [':org' => $orgId, ':person' => $personId, ':account' => $identity->accountId,
            ':billingBinding' => $includeBilling && $studentId === null ? $this->billingBinding($orgId, $identity->accountId) : ''];
        $where .= ' AND ' . self::BILLING_VISIBILITY;
        if ($studentId === null) {
            $params[':visibleRooms'] = $this->visibleRooms($orgId, $personId, $identity->accountId);
            $params[':visibleAssignments'] = $this->visibleAssignments($orgId, $personId, $identity->accountId);
            $where .= ' AND ' . self::PERSONAL_VISIBILITY;
            if ($params[':visibleRooms'] !== '{}') {
                $where .= ' AND (room_id IS NULL OR message_id IS NULL OR EXISTS (
                    SELECT 1 FROM (' . ChatRoomVisibility::MESSAGE_RECIPIENTS . ') visible
                    WHERE visible.organization_id=items.organization_id AND visible.room_id=items.room_id
                      AND visible.person_id=items.person_id AND visible.message_id=items.message_id
                ))';
            }
            return $this->filterActivityNotices($identity, $orgId, $where, $params, null);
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
        $resourceTypes = NotificationTypeRegistry::FAMILY_RESOURCES;
        $resources = $this->db->createCommand(
            'SELECT DISTINCT kind, resource_id::text AS "resourceId" FROM notifications.items WHERE ' . $where
            . ' AND kind = ANY(CAST(:kinds AS text[]))',
            [...$params, ':kinds' => '{' . implode(',', array_keys($resourceTypes)) . '}'],
        )->queryAll();
        $blocked = [];
        $exclusions = [];
        foreach ($resources as $row) {
            $kind = (string) $row['kind'];
            $id = $row['resourceId'];
            $type = $resourceTypes[$kind];
            if (!array_key_exists($type, $exclusions)) {
                $excluded = $education->resourceExclusions($scope, $type);
                $exclusions[$type] = $excluded === null ? null : array_fill_keys($excluded, true);
            }
            if (!is_string($id) || $exclusions[$type] === null || isset($exclusions[$type][$id])) {
                $blocked[] = $kind . ':' . (is_string($id) ? $id : '');
            }
        }
        if ($blocked !== []) {
            $where .= " AND (kind || ':' || COALESCE(resource_id::text, '')) <> ALL(CAST(:blocked AS text[]))";
            $params[':blocked'] = '{' . implode(',', $blocked) . '}';
        }
        return $this->filterActivityNotices($identity, $orgId, $where, $params, $scope);
    }

    /**
     * Resolve activity targets before pagination, unread counts and bulk actions, including the family inbox.
     * @param array<non-empty-string,string> $params
     * @return array{string,array<non-empty-string,string>,?ParentScope}
     */
    private function filterActivityNotices(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $where,
        array $params,
        ?ParentScope $parent,
    ): array {
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->createCommand(
            'SELECT ' . self::RESOURCE_COLUMNS . ' FROM notifications.items WHERE ' . $where
            . " AND resource_type IN ('activity_attempt', 'activity.attempt', 'achievement')",
            $params,
        )->queryAll();
        if ($rows !== []) {
            $available = $this->resolveResources($identity, $orgId, $rows, $parent)['available'];
            $hidden = array_keys($available, false, true);
            if ($hidden !== []) {
                $where .= ' AND id <> ALL(CAST(:hiddenActivityNotices AS uuid[]))';
                $params[':hiddenActivityNotices'] = '{' . implode(',', $hidden) . '}';
            }
        }
        return [$where, $params, $parent];
    }

    /** Re-check a non-billing item immediately before handing it to an external transport. */
    public function canDeliverStored(
        string $organization,
        string $account,
        string $person,
        string $id,
        ?string $student,
    ): bool {
        $identity = new AuthenticatedIdentity($account, $person, '', [], [], null, null);
        try {
            $this->assertAccess($identity, $organization);
            [$visibility, $params, $parent] = $this->recipientFilter($identity, $organization, $person, $student, includeBilling: false);
            $row = $this->db->createCommand(
                'SELECT ' . self::RESOURCE_COLUMNS . ', event_key FROM notifications.items
                 WHERE id = CAST(:deliveryId AS uuid) AND archived_at IS NULL AND ' . $visibility,
                [...$params, ':deliveryId' => $id],
            )->queryOne();
            if (!is_array($row) || !($this->resolveResources($identity, $organization, [$row], $parent)['available'][$id] ?? false)) {
                return false;
            }
            if ($row['kind'] !== 'parent_family_invited') {
                return true;
            }

            $lookup = $this->educationLookup?->__invoke();
            return $parent !== null && $lookup instanceof NotificationEducationLookup && is_string($row['event_key'])
                && $lookup->pendingInvitation($parent, $row['event_key']);
        } catch (HttpError $error) {
            if (in_array($error->status, [403, 404], true)) {
                return false;
            }
            throw $error;
        }
    }

    public const BILLING_VISIBILITY = "(category <> 'billing' OR (
        account_id IS NOT NULL AND payload->>'billingBindingId' = NULLIF(:billingBinding, '')
    ))";

    public function visibleRooms(string $organizationId, string $personId, ?string $accountId): string
    {
        return $accountId !== null && $this->chat !== null && $this->chat->recipientDataAvailable()
            ? $this->chat->roomList($accountId, $personId, [$organizationId]) : '{}';
    }

    public function visibleAssignments(string $organizationId, string $personId, ?string $accountId): string
    {
        if ($accountId === null || $this->activities === null) {
            return '{}';
        }
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            <<<'SQL'
            SELECT DISTINCT resource_id::text FROM notifications.items
            WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
              AND (account_id IS NULL OR account_id = CAST(:account AS uuid))
              AND parent_student_id IS NULL AND kind = 'activity_assigned'
              AND resource_type = 'activity_assignment' AND resource_id IS NOT NULL
            SQL,
            [':org' => $organizationId, ':person' => $personId, ':account' => $accountId],
        )->queryColumn();
        return '{' . implode(',', $this->activities->visibleAssignments($accountId, $personId, $organizationId, $ids)) . '}';
    }

    public function billingBinding(string $organization, ?string $account): string
    {
        return $this->billing?->visibleBinding($organization, $account) ?? '';
    }

    /** @param array<non-empty-string, string|null> $params */
    public function countUnread(string $visibility, array $params): int
    {
        $count = $this->db->createCommand(
            'SELECT count(*) FROM notifications.items WHERE ' . $visibility . ' AND read_at IS NULL AND archived_at IS NULL',
            $params,
        )->queryScalar();
        return is_numeric($count) ? (int) $count : 0;
    }

    /**
     * Resolve notification links through their owners. No account data or labels come from a stale notification.
     * @param list<array<string,mixed>> $rows
     * @return array{available: array<string, bool>, fileNames: array<string, string>}
     */
    public function resolveResources(
        AuthenticatedIdentity $identity,
        string $orgId,
        array $rows,
        ?ParentScope $parent,
    ): array {
        $targets = [];
        $available = [];
        $groups = [];
        foreach ($rows as $row) {
            $notification = (string) $row['id'];
            $type = $row['resourceType'] ?? null;
            $resource = $row['resourceId'] ?? null;
            if (!is_string($type) || !is_string($resource)) {
                $available[$notification] = $type === null && $resource === null;
                continue;
            }
            $type = match ($type) {
                'file' => 'storage.file',
                'media' => 'media.asset',
                'chat.room' => 'chat_room',
                'homework' => $row['kind'] === 'homework_submitted' ? 'homework_submitted' : 'homework',
                'activity_attempt', 'activity.attempt' => $row['kind'] === 'activity_submitted' ? 'activity_submitted' : 'activity_attempt',
                default => $type,
            };
            // The recipient filter already validated these targets, including hidden messages and revoked assignments.
            if (in_array($type, ['chat_room', 'chat_message', 'billing', 'activity_assignment'], true)) {
                $available[$notification] = $parent === null && match ($type) {
                    'chat_room' => $resource === ($row['roomId'] ?? null),
                    'chat_message' => $resource === ($row['messageId'] ?? null),
                    'billing' => $row['category'] === 'billing',
                    default => $row['kind'] === 'activity_assigned',
                };
                continue;
            }
            $groups[$type][$resource] = $resource;
            $targets[$notification] = [$type, $resource];
        }

        $resources = [];
        foreach ($groups as $type => $ids) {
            $resources[$type] = array_values($ids);
        }
        $names = $visible = [];
        if ($parent === null) {
            if (isset($resources['media.asset']) && $identity->personId !== null) {
                $names = $this->media?->ownedNames($orgId, $identity->personId, $identity->accountId, $resources['media.asset']) ?? [];
                $visible['media.asset'] = array_keys($names);
            }
            if (isset($resources['storage.file'])) {
                $storage = $this->storageAccess?->__invoke();
                if ($storage instanceof StorageAccess) {
                    $visible['storage.file'] = $storage->visibleFileIds($identity, $orgId, $resources['storage.file']);
                }
            }
            if (isset($resources['device']) || isset($resources['classroom.session'])) {
                $devices = $this->deviceAccess?->__invoke();
                if ($devices instanceof DeviceAccess) {
                    foreach (['device', 'classroom.session'] as $type) {
                        if (isset($resources[$type])) {
                            $visible[$type] = $devices->visibleResourceIds($identity, $orgId, $type, $resources[$type]);
                        }
                    }
                }
            }
        }
        if ($this->activities !== null && (isset($resources['activity_attempt']) || isset($resources['activity_submitted']))) {
            $visible += $this->activities->visibleAttemptNotices(
                $identity,
                $orgId,
                $resources['activity_attempt'] ?? [],
                $resources['activity_submitted'] ?? [],
                $parent?->studentPersonId,
            );
        }
        $education = array_intersect_key($resources, array_flip(['lesson', 'homework', 'homework_submitted', 'achievement', 'family']));
        if ($education !== []) {
            $lookup = $this->educationLookup?->__invoke();
            if ($lookup instanceof NotificationEducationLookup) {
                $visible += $lookup->visibleIds($identity, $orgId, $parent, $education);
            }
        }
        $authorized = [];
        foreach ($visible as $type => $ids) {
            $authorized[$type] = array_fill_keys($ids, true);
        }
        $fileNames = [];
        foreach ($targets as $id => [$type, $resource]) {
            $available[$id] = isset($authorized[$type][$resource]);
            if ($type === 'media.asset' && isset($names[$resource])) {
                $fileNames[$id] = $names[$resource];
            }
        }
        return ['available' => $available, 'fileNames' => $fileNames];
    }

    /** @return list<string> */
    public function extractUuidList(mixed $raw): array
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
}
