<?php

declare(strict_types=1);

namespace App\Media\Application;

use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Explicit Drive folders in the existing authorized Workspace export and erasure lifecycle. */
final readonly class DriveFolderPrivacy
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return iterable<list<array{organizationId:string,folderPath:string,createdAt:string}>> */
    public function pages(string $subjectPersonId): iterable
    {
        $after = null;
        do {
            /** @var list<array{organizationId:string,folderPath:string,createdAt:string}> $rows */
            $rows = $this->db->createCommand(
                'SELECT organization_id::text AS "organizationId", folder_path AS "folderPath", created_at::text AS "createdAt"
                 FROM media.folders WHERE owner_person_id = CAST(:person AS uuid)
                   AND (CAST(:org AS uuid) IS NULL OR (organization_id, folder_path) > (CAST(:org AS uuid), CAST(:path AS text)))
                 ORDER BY organization_id, folder_path LIMIT 200',
                [':person' => $subjectPersonId, ':org' => $after['organizationId'] ?? null, ':path' => $after['folderPath'] ?? null],
            )->queryAll();
            if ($rows === []) {
                return;
            }
            yield $rows;
            $after = $rows[array_key_last($rows)];
        } while (count($rows) === 200);
    }

    /** @return list<string> People who own explicit folders, ordered by ID. */
    public function owners(int $limit, ?string $subject = null): array
    {
        /** @var list<string> */
        return $this->db->createCommand(
            'SELECT DISTINCT owner_person_id::text FROM media.folders
             WHERE CAST(:subject AS uuid) IS NULL OR owner_person_id = CAST(:subject AS uuid)
             ORDER BY 1 LIMIT :limit',
            [':subject' => $subject, ':limit' => $limit],
        )->queryColumn();
    }

    public function erase(string $subjectPersonId): void
    {
        if ($this->db->getTransaction() === null) {
            throw new DomainException('Drive folder erasure requires the authorized Workspace transaction.');
        }
        $this->db->createCommand(
            'DELETE FROM media.folders WHERE owner_person_id = CAST(:person AS uuid)',
            [':person' => $subjectPersonId],
        )->execute();
    }
}
