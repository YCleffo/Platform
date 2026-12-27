<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Storage\Application\StorageReferences;
use App\Storage\Application\StorageUsageContributor;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

final readonly class MediaStorageReferences implements StorageReferences, StorageUsageContributor
{
    public function __construct(private ConnectionInterface $db) {}

    public function storageObjects(): Query
    {
        return (new Query($this->db))
            ->select(['object_key' => 'a.storage_key', 'bytes' => 'a.size_bytes'])
            ->from(['a' => 'media.assets'])
            ->where("a.deleted_at IS NULL AND (a.status = 'READY' OR (
                a.status IN ('RESERVED', 'UPLOADING', 'UPLOADED', 'PROCESSING')
                AND EXISTS (SELECT 1 FROM media.upload_sessions s
                            WHERE s.asset_id = a.id AND s.expires_at > statement_timestamp())
            ))");
    }

    public function referencedKeys(array $storageKeys, array $objectKeys): array
    {
        // Each storage_key is unique among assets. Explicitly abandoned uploads retain
        // their metadata for history, while all other assets and variants still own bytes.
        /** @var list<string> $references */
        $references = $this->db->createCommand(
            "SELECT storage_key::text FROM media.assets
             WHERE storage_key = ANY(CAST(:keys AS uuid[]))
               AND (status, failure_code) IS DISTINCT FROM ('CANCELLED', 'cancelled_by_user')
               AND (status, failure_code) IS DISTINCT FROM ('EXPIRED', 'upload_expired')
             UNION ALL
             SELECT storage_key::text FROM media.variants WHERE storage_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT staging_key FROM media.upload_sessions
             WHERE staging_key IN (SELECT jsonb_array_elements_text(CAST(:objects AS jsonb)))",
            [
                ':keys' => '{' . implode(',', $storageKeys) . '}',
                ':objects' => json_encode([...$storageKeys, ...$objectKeys], JSON_THROW_ON_ERROR),
            ],
        )->queryColumn();
        return $references;
    }
}
