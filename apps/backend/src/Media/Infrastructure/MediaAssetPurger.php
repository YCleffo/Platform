<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use Yiisoft\Db\Connection\ConnectionInterface;

/** The caller authorizes the asset, wraps the purge in a transaction and queues returned Storage keys. */
final readonly class MediaAssetPurger
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<string> */
    public function purge(string $organizationId, string $entityId): array
    {
        $row = $this->db->createCommand(
            'SELECT id::text, storage_key::text AS "storageKey"
             FROM media.assets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
             FOR UPDATE',
            [':id' => $entityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($row)) {
            return [];
        }

        $keys = [(string) $row['storageKey']];

        /** @var list<string> $variantKeys */
        $variantKeys = $this->db->createCommand(
            'SELECT storage_key::text FROM media.variants WHERE asset_id = CAST(:id AS uuid)',
            [':id' => $entityId],
        )->queryColumn();
        foreach ($variantKeys as $vk) {
            if ($vk !== '') {
                $keys[] = $vk;
            }
        }

        /** @var list<string> $stagingKeys */
        $stagingKeys = $this->db->createCommand(
            'SELECT staging_key FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid)',
            [':id' => $entityId],
        )->queryColumn();
        foreach ($stagingKeys as $sk) {
            if ($sk !== '') {
                $keys[] = $sk;
            }
        }

        $this->db->createCommand('DELETE FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid)', [':id' => $entityId])->execute();
        $this->db->createCommand('DELETE FROM media.variants WHERE asset_id = CAST(:id AS uuid)', [':id' => $entityId])->execute();
        $this->db->createCommand('DELETE FROM media.assets WHERE id = CAST(:id AS uuid)', [':id' => $entityId])->execute();

        return array_values(array_unique(array_filter($keys, static fn(string $key): bool => $key !== '')));
    }
}
