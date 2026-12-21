<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Storage\Application\StorageReferences;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class EducationStorageReferences implements StorageReferences
{
    public function __construct(private ConnectionInterface $db) {}

    public function referencedKeys(array $storageKeys, array $objectKeys): array
    {
        /** @var list<string> $references */
        $references = $this->db->createCommand(
            "SELECT storage_key::text FROM education.files WHERE storage_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT storage_key::text FROM education.homework_files WHERE storage_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT final_key::text FROM education.file_transfers
             WHERE status = 'pending' AND final_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT staging_key FROM education.file_transfers
             WHERE status = 'pending' AND staging_key IN (SELECT jsonb_array_elements_text(CAST(:objects AS jsonb)))",
            [
                ':keys' => '{' . implode(',', $storageKeys) . '}',
                ':objects' => json_encode($objectKeys, JSON_THROW_ON_ERROR),
            ],
        )->queryColumn();
        return $references;
    }
}
