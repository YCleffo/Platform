<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Core lifecycle evidence for resources whose non-consent basis depends on the subject's account or membership. */
final readonly class SubjectLifecycle
{
    public function __construct(private ConnectionInterface $db) {}

    public function accountOrMembershipBasis(string $subjectPersonId): string
    {
        $row = $this->db->createCommand(<<<'SQL'
            SELECT
                EXISTS(
                    SELECT 1 FROM core.accounts
                    WHERE person_id = CAST(:subject AS uuid) AND account_type = 'human'
                        AND status = 'active' AND archived_at IS NULL
                ) AS active_account,
                EXISTS(
                    SELECT 1 FROM core.organization_memberships
                    WHERE person_id = CAST(:subject AS uuid) AND status = 'active'
                ) AS active_membership,
                EXISTS(
                    SELECT 1 FROM core.persons WHERE id = CAST(:subject AS uuid)
                ) AS person_exists
            SQL, [':subject' => $subjectPersonId])->queryOne();
        if (!is_array($row) || !in_array($row['person_exists'], [true, 't', 1], true)) {
            return 'unknown';
        }
        if (in_array($row['active_account'], [true, 't', 1], true)
            || in_array($row['active_membership'], [true, 't', 1], true)) {
            return 'active';
        }
        return 'inactive';
    }
}
