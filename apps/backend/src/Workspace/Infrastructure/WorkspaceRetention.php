<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure;

use App\Core\Privacy\Infrastructure\SubjectRetention;

final readonly class WorkspaceRetention extends SubjectRetention
{
    public function resourceType(): string
    {
        return 'workspace.account';
    }

    public function category(): string
    {
        return 'workspace';
    }

    protected function subjects(int $limit, ?string $subject): array
    {
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM (
                SELECT a.person_id FROM workspace.preferences p JOIN core.accounts a ON a.id = p.account_id
                UNION ALL SELECT person_id FROM workspace.operations
                UNION ALL SELECT a.person_id FROM workspace.operations o JOIN core.accounts a ON a.id = o.account_id
                UNION ALL SELECT deleted_by_person_id FROM workspace.trash_items
                UNION ALL SELECT a.person_id FROM workspace.trash_items t JOIN core.accounts a ON a.id = t.deleted_by_account_id
                UNION ALL SELECT person_id FROM notifications.items
                UNION ALL SELECT person_id FROM notifications.push_subscriptions
                UNION ALL SELECT a.person_id FROM notifications.preferences p JOIN core.accounts a ON a.id = p.account_id
                UNION ALL SELECT a.person_id FROM notifications.delivery_settings d JOIN core.accounts a ON a.id = d.account_id
                UNION ALL SELECT owner_person_id FROM media.folders
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryAll();
        return array_map(static fn(array $row): string => (string) $row['person_id'], $rows);
    }
}
