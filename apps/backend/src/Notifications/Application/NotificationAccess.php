<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Shared notification ACL, recipient visibility, resource availability, and UUID helpers.
 */
final readonly class NotificationAccess
{
    public const ZERO_ORG = '00000000-0000-0000-0000-000000000000';
    public const CATEGORIES = NotificationTypeRegistry::CATEGORIES;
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
        // Resolve the optional module only for family inbox requests.
        private ?\Closure $educationAccess = null,
        private ?BillingNotificationRecipientPolicy $billing = null,
        private ?NotificationMediaLookup $media = null,
    ) {}

    public function assertAccess(AuthenticatedIdentity $identity, string $organizationId): string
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

    /** @return array{string, array<non-empty-string, string>} */
    public function recipientFilter(AuthenticatedIdentity $identity, string $orgId, string $personId, ?string $studentId): array
    {
        $where = 'organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
                  AND (account_id IS NULL OR account_id = CAST(:account AS uuid))';
        $params = [':org' => $orgId, ':person' => $personId, ':account' => $identity->accountId,
            ':billingBinding' => $studentId === null ? $this->billingBinding($orgId, $identity->accountId) : ''];
        $where .= ' AND ' . self::BILLING_VISIBILITY;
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

    public const BILLING_VISIBILITY = "(category <> 'billing' OR (
        account_id IS NOT NULL AND payload->>'billingBindingId' = NULLIF(:billingBinding, '')
    ))";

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
     * Batch-checks whether notification targets are still active and not trashed/deleted.
     *
     * @param list<array<string, mixed>> $rows
     * @return array{available: array<string, bool>, fileNames: array<string, string>}
     */
    public function resolveResources(
        string $orgId,
        array $rows,
        string $personId,
        ?string $personalAccountId,
    ): array {
        /** @var array<string, array<string, string>> $byType */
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
            return ['available' => [], 'fileNames' => []];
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

        $mediaIds = ($byType['media.asset'] ?? []) + ($byType['media'] ?? []);
        $names = $personalAccountId !== null && $mediaIds !== []
            ? ($this->media?->ownedNames($orgId, $personId, $personalAccountId, array_values($mediaIds)) ?? [])
            : [];
        $fileNames = [];
        foreach (['media.asset', 'media'] as $type) {
            foreach ($byType[$type] ?? [] as $id) {
                $key = $type . ':' . $id;
                $result[$key] = $result[$key] && isset($names[$id]);
                if ($result[$key]) {
                    $fileNames[$key] = $names[$id];
                }
            }
        }

        $checks = [
            'storage.file' => 'SELECT id::text FROM storage.files WHERE id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL',
            'file' => 'SELECT id::text FROM storage.files WHERE id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL',
            'activity' => "SELECT id::text FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'ARCHIVED'",
            'activity.definition' => "SELECT id::text FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND status <> 'ARCHIVED'",
            'chat_room' => 'SELECT id::text FROM chat.rooms WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND archived_at IS NULL',
            'chat.room' => 'SELECT id::text FROM chat.rooms WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND archived_at IS NULL',
            'chat_message' => 'SELECT id::text FROM chat.messages WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND deleted_for_all = false',
            'homework' => 'SELECT id::text FROM education.homework_assignments WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND deleted_at IS NULL AND archived_at IS NULL',
            'lesson' => 'SELECT id::text FROM education.lessons WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
            'achievement' => 'SELECT id::text FROM education.achievement_unlocks WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND revoked_at IS NULL',
            'family' => 'SELECT id::text FROM education.students WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
            'activity_attempt' => 'SELECT id::text FROM activity.attempts WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
            'activity.attempt' => 'SELECT id::text FROM activity.attempts WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
            'activity_assignment' => 'SELECT id::text FROM activity.assignments WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[])) AND status <> \'CANCELLED\'',
            'classroom.session' => 'SELECT id::text FROM device_management.device_sessions WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
            'device' => 'SELECT id::text FROM device_management.devices WHERE organization_id = CAST(:org AS uuid) AND id = ANY(CAST(:ids AS uuid[]))',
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

        return ['available' => $result, 'fileNames' => $fileNames];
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
