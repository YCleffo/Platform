<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Core\Privacy\Infrastructure\SubjectRetention;

final readonly class ChatRetention extends SubjectRetention
{
    public function resourceType(): string
    {
        return 'chat.account';
    }

    public function category(): string
    {
        return 'chat';
    }

    protected function subjects(int $limit, ?string $subject): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM (
                SELECT person_id FROM chat.members
                UNION ALL SELECT sender_person_id FROM chat.messages
                UNION ALL SELECT person_id FROM chat.reactions
                UNION ALL SELECT person_id FROM chat.message_deletions
                UNION ALL SELECT person_id FROM chat.delivery_receipts
                UNION ALL SELECT editor_person_id FROM chat.message_edits
                UNION ALL SELECT created_by_person_id FROM chat.rooms
                UNION ALL SELECT pinned_by_person_id FROM chat.messages
                UNION ALL SELECT person_id FROM chat.call_members
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryAll();
        return array_map(static fn(array $row): string => (string) $row['person_id'], $rows);
    }
}
