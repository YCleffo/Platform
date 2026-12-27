<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Core\Privacy\Infrastructure\SubjectRetention;

final readonly class MediaRetention extends SubjectRetention
{
    public function resourceType(): string
    {
        return 'media.account';
    }

    public function category(): string
    {
        return 'media';
    }

    protected function subjects(int $limit, ?string $subject): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM (
                SELECT owner_person_id AS person_id FROM media.assets
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryAll();
        return array_map(static fn(array $row): string => (string) $row['person_id'], $rows);
    }
}
