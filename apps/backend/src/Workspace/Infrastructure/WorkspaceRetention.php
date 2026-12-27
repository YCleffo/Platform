<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure;

use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Infrastructure\SubjectRetention;
use App\Media\Application\DriveFolderPrivacy;
use App\Notifications\Application\NotificationPrivacy;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceRetention extends SubjectRetention
{
    public function __construct(
        ConnectionInterface $db,
        ProcessingPurposeRegistry $purposes,
        RetentionPolicyRegistry $policies,
        private DriveFolderPrivacy $folders,
        private NotificationPrivacy $notifications,
    ) {
        parent::__construct($db, $purposes, $policies);
    }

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
        /** @var list<string> $own */
        $own = $this->db->createCommand(<<<'SQL'
            SELECT DISTINCT person_id::text FROM (
                SELECT a.person_id FROM workspace.preferences p JOIN core.accounts a ON a.id = p.account_id
                UNION ALL SELECT person_id FROM workspace.operations
                UNION ALL SELECT a.person_id FROM workspace.operations o JOIN core.accounts a ON a.id = o.account_id
                UNION ALL SELECT deleted_by_person_id FROM workspace.trash_items
                UNION ALL SELECT a.person_id FROM workspace.trash_items t JOIN core.accounts a ON a.id = t.deleted_by_account_id
            ) AS subjects
            WHERE person_id IS NOT NULL AND (CAST(:subject AS uuid) IS NULL OR person_id = CAST(:subject AS uuid))
            ORDER BY 1 LIMIT :limit
            SQL, [':subject' => $subject, ':limit' => $limit])->queryColumn();
        // Every source returns its own first IDs in the same order, so the merged head is the overall head.
        $subjects = array_values(array_unique([
            ...$own,
            ...$this->notifications->subjects($limit, $subject),
            ...$this->folders->owners($limit, $subject),
        ]));
        sort($subjects, SORT_STRING);
        return array_slice($subjects, 0, $limit);
    }
}
