<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\ActivityPluginAvailability;
use App\Activity\Application\ActivityPluginCatalogService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Shared\Application\HttpError;
use App\Workspace\Application\TrashProviderInterface;
use App\Workspace\Application\TrashRestoreName;
use App\Workspace\Domain\WorkspaceAccess;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\IntegrityException;

final readonly class ActivityItemTrashProvider implements TrashProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAccess $access,
        private ActivityPluginAvailability $availability,
    ) {}

    public function entityType(): string
    {
        return 'activity.definition';
    }

    public function moduleCode(): string
    {
        return 'activity';
    }

    public function trash(AuthenticatedIdentity $identity, string $organizationId, string $entityId): array
    {
        $personId = $identity->personId ?? '';
        $row = $this->db->createCommand(
            'SELECT id::text, plugin_code AS "pluginCode", author_person_id::text AS "authorPersonId",
                    author_account_id::text AS "authorAccountId", title, description, status, visibility,
                    (author_account_id IS NULL AND ' . ActivityPluginCatalogService::ACTIVE_BUILT_IN . ') AS "organizationOwned",
                    deleted_at::text AS "deletedAt"
             FROM activity.items
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
             FOR UPDATE',
            [':id' => $entityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'not_found');
        }
        $this->availability->lockEnabled($organizationId, (string) $row['pluginCode']);
        if (!$this->access->isOrgAdmin($identity)
            && strcasecmp((string) $row['authorPersonId'], $personId) !== 0
            && strcasecmp((string) ($row['authorAccountId'] ?? ''), $identity->accountId) !== 0) {
            throw new HttpError(403, 'access_denied');
        }
        if ($row['deletedAt'] !== null) {
            throw new HttpError(409, 'already_trashed');
        }

        $activeAssignments = $this->db->createCommand(
            "SELECT 1 FROM activity.assignments
             WHERE activity_id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
               AND status = 'ACTIVE' AND revoked_at IS NULL
             LIMIT 1",
            [':id' => $entityId, ':org' => $organizationId],
        )->queryScalar();
        if ($activeAssignments !== false) {
            throw new HttpError(409, 'activity_active_cannot_trash');
        }

        $this->db->createCommand(
            'UPDATE activity.items SET deleted_at = clock_timestamp(), updated_at = clock_timestamp() WHERE id = CAST(:id AS uuid)',
            [':id' => $entityId],
        )->execute();

        return [
            'title' => (string) $row['title'],
            'subtitle' => sprintf('%s · %s', (string) $row['pluginCode'], (string) $row['status']),
            'metadata' => [
                'pluginCode' => (string) $row['pluginCode'],
                'status' => (string) $row['status'],
                'visibility' => (string) $row['visibility'],
            ],
            'payload' => [
                ...($row['organizationOwned'] === true ? ['trashScope' => 'organization'] : []),
                'title' => (string) $row['title'],
                'previousStatus' => (string) $row['status'],
            ],
        ];
    }

    public function restore(string $organizationId, array $trashItem, bool $renameOnConflict): array
    {
        $entityId = (string) ($trashItem['entityId'] ?? '');
        /** @var array<string, mixed> $payload */
        $payload = is_array($trashItem['payload'] ?? null) ? $trashItem['payload'] : [];

        $row = $this->db->createCommand(
            'SELECT id::text, title, plugin_code AS "pluginCode" FROM activity.items
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid) AND deleted_at IS NOT NULL
             FOR UPDATE',
            [':id' => $entityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'source_entity_missing');
        }
        $this->availability->lockEnabled($organizationId, (string) $row['pluginCode']);

        $originalTitle = (string) ($payload['title'] ?? $row['title']);
        $targetTitle = TrashRestoreName::resolve(
            $originalTitle,
            'title',
            200,
            $renameOnConflict,
            'Activity title conflict on restore.',
            fn(string $candidate): mixed => $this->db->createCommand(
                "SELECT id::text FROM activity.items
                 WHERE organization_id = CAST(:org AS uuid)
                   AND lower(title) = lower(:title)
                   AND deleted_at IS NULL
                   AND status <> 'ARCHIVED'
                   AND id <> CAST(:id AS uuid)
                 LIMIT 1",
                [':org' => $organizationId, ':title' => $candidate, ':id' => $entityId],
            )->queryScalar(),
        );

        $this->db->createCommand(
            'UPDATE activity.items SET title = :title, deleted_at = NULL, updated_at = clock_timestamp() WHERE id = CAST(:id AS uuid)',
            [':title' => $targetTitle, ':id' => $entityId],
        )->execute();

        return [
            'entityId' => $entityId,
            'restoredTitle' => $targetTitle,
            'renamed' => $targetTitle !== $originalTitle,
        ];
    }

    public function purge(string $organizationId, array $trashItem): array
    {
        $entityId = (string) ($trashItem['entityId'] ?? '');
        try {
            $this->db->transaction(fn() => $this->db->createCommand(
                'DELETE FROM activity.items i
                 WHERE i.id = CAST(:id AS uuid) AND i.organization_id = CAST(:org AS uuid) AND i.deleted_at IS NOT NULL
                   AND NOT EXISTS (SELECT 1 FROM activity.attempts a WHERE a.activity_id = i.id)',
                [':id' => $entityId, ':org' => $organizationId],
            )->execute());
        } catch (IntegrityException) {
            // Another module still refers to an assignment. The activity stays hidden, as one with attempts does.
        }

        return [];
    }
}
