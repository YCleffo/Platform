<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Storage\Application\ObjectMigrationSource;
use App\Storage\Application\StorageReferences;
use App\Storage\Application\StorageUsageContributor;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Query\Query;

final readonly class EducationStorageReferences implements StorageReferences, StorageUsageContributor, ObjectMigrationSource
{
    public function __construct(private ConnectionInterface $db) {}

    public function migrationObjects(): iterable
    {
        foreach ($this->db->createCommand(<<<'SQL'
            SELECT storage_key::text AS key, size_bytes AS size, sha256 FROM education.files
            UNION ALL
            SELECT storage_key::text AS key, size_bytes AS size, sha256 FROM education.homework_files
            SQL)->query() as $row) {
            if (!is_array($row)) {
                throw new \DomainException('Education migration metadata is unavailable.');
            }
            yield ['key' => $row['key'], 'size' => $row['size'], 'sha256' => $row['sha256']];
        }
    }

    public function storageObjects(): ?Query
    {
        if (!$this->db->createCommand("SELECT to_regnamespace('education') IS NOT NULL")->queryScalar()) {
            return null;
        }

        $columns = ['object_key' => 'storage_key', 'bytes' => 'size_bytes'];
        return (new Query($this->db))->select($columns)->from('education.files')
            ->union(self::homeworkObjects($this->db)->andWhere('a.deleted_at IS NULL'), true)
            ->union((new Query($this->db))
                ->select(['object_key' => 'final_key', 'bytes' => 'expected_size'])
                ->from('education.file_transfers')
                ->where("status = 'pending' AND expires_at > statement_timestamp()"), true);
    }

    public static function homeworkObjects(ConnectionInterface $db): Query
    {
        return (new Query($db))->select(['object_key' => 'f.storage_key', 'bytes' => 'f.size_bytes'])
            ->from(['f' => 'education.homework_files'])
            ->innerJoin(['a' => 'education.homework_assignments'], 'a.id = f.assignment_id');
    }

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
