<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Media\Application\MediaProcessingQueue;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageBudget;
use App\Workspace\Application\TrashProviderInterface;
use App\Workspace\Application\TrashRestoreName;
use App\Workspace\Application\TrashAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class MediaAssetTrashProvider implements TrashProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private TrashAccess $access,
        private MediaAssetPurger $purger,
        private StorageBudget $capacity,
        private MediaProcessingQueue $processing,
    ) {}

    public function entityType(): string
    {
        return 'media.asset';
    }

    public function moduleCode(): string
    {
        return 'media';
    }

    public function trash(AuthenticatedIdentity $identity, string $organizationId, string $entityId): array
    {
        $personId = $identity->personId ?? '';
        $row = $this->db->createCommand(
            'SELECT id::text, owner_person_id::text AS "ownerPersonId", owner_account_id::text AS "ownerAccountId",
                    kind, original_name AS "originalName", original_mime AS "originalMime",
                    size_bytes AS "sizeBytes", status, storage_key::text AS "storageKey",
                    deleted_at::text AS "deletedAt"
             FROM media.assets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
             FOR UPDATE',
            [':id' => $entityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'not_found');
        }
        if (!$this->access->isOrgAdmin($identity)
            && strcasecmp((string) $row['ownerPersonId'], $personId) !== 0
            && strcasecmp((string) $row['ownerAccountId'], $identity->accountId) !== 0) {
            throw new HttpError(403, 'access_denied');
        }
        if ($row['deletedAt'] !== null) {
            throw new HttpError(409, 'already_trashed');
        }

        $this->db->createCommand(
            'UPDATE media.assets SET deleted_at = now(), updated_at = now() WHERE id = CAST(:id AS uuid)',
            [':id' => $entityId],
        )->execute();
        $this->processing->markAssetCancelled($entityId);

        return [
            'title' => (string) $row['originalName'],
            'subtitle' => sprintf('%s (%s)', (string) $row['kind'], (string) $row['originalMime']),
            'metadata' => [
                'kind' => (string) $row['kind'],
                'mime' => (string) $row['originalMime'],
                'sizeBytes' => (int) $row['sizeBytes'],
                'status' => (string) $row['status'],
            ],
            'payload' => [
                'ownerPersonId' => (string) $row['ownerPersonId'],
                'originalName' => (string) $row['originalName'],
                'storageKey' => (string) $row['storageKey'],
            ],
        ];
    }

    public function restore(string $organizationId, array $trashItem, TrashRestoreName $names): array
    {
        $entityId = (string) ($trashItem['entityId'] ?? '');
        /** @var array<string, mixed> $payload */
        $payload = is_array($trashItem['payload'] ?? null) ? $trashItem['payload'] : [];

        $row = $this->db->createCommand(
            'SELECT id::text, owner_person_id::text AS "ownerPersonId", original_name AS "originalName",
                    storage_key::text AS "storageKey", size_bytes AS "sizeBytes", media_state AS "mediaState"
             FROM media.assets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
             FOR UPDATE',
            [':id' => $entityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'source_entity_missing');
        }

        $ownerPersonId = (string) ($payload['ownerPersonId'] ?? $row['ownerPersonId']);
        $originalName = (string) ($payload['originalName'] ?? $row['originalName']);

        $targetName = $names->resolve(
            $originalName,
            'originalName',
            255,
            'Media asset name conflict on restore.',
            fn(string $candidate): mixed => $this->db->createCommand(
                "SELECT id::text FROM media.assets
                 WHERE organization_id = CAST(:org AS uuid)
                   AND owner_person_id = CAST(:owner AS uuid)
                   AND lower(original_name) = lower(:name)
                   AND deleted_at IS NULL
                   AND status <> 'CANCELLED'
                   AND id <> CAST(:id AS uuid)
                 LIMIT 1",
                [':org' => $organizationId, ':owner' => $ownerPersonId, ':name' => $candidate, ':id' => $entityId],
            )->queryScalar(),
        );

        $this->capacity->assertPublication((string) $row['storageKey'], (int) $row['sizeBytes']);
        $this->db->createCommand(
            'UPDATE media.assets SET original_name = :name, deleted_at = NULL, updated_at = now() WHERE id = CAST(:id AS uuid)',
            [':name' => $targetName, ':id' => $entityId],
        )->execute();
        if ($row['mediaState'] === 'CANCELLED') {
            $this->processing->enqueue($entityId);
        }

        return [
            'entityId' => $entityId,
            'restoredTitle' => $targetName,
            'renamed' => $targetName !== $originalName,
        ];
    }

    public function purge(string $organizationId, array $trashItem): array
    {
        $entityId = (string) ($trashItem['entityId'] ?? '');
        return $this->purger->purge($organizationId, $entityId);
    }
}
