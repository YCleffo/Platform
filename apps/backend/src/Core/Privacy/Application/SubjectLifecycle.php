<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Core evidence for account and membership processing bases and subject-level retention triggers. */
final readonly class SubjectLifecycle
{
    public function __construct(private ConnectionInterface $db) {}

    public function personExists(string $subjectPersonId): bool
    {
        return $this->db->createCommand(
            'SELECT 1 FROM core.persons WHERE id = CAST(:subject AS uuid)',
            [':subject' => $subjectPersonId],
        )->queryScalar() !== false;
    }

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

    /** For resources tracking the latest archive of either the person or an account. */
    public function triggeredAt(string $subject, string $purposeCode, string $trigger): ?DateTimeImmutable
    {
        $value = match ($trigger) {
            'withdrawal' => $this->db->createCommand(<<<'SQL'
                SELECT max(withdrawn_at)::text FROM core.privacy_consents
                WHERE subject_person_id = CAST(:subject AS uuid) AND purpose_code = :purpose
                    AND legacy_record = false AND withdrawn_at IS NOT NULL
                SQL, [':subject' => $subject, ':purpose' => $purposeCode])->queryScalar(),
            'account_archived' => $this->db->createCommand(<<<'SQL'
                SELECT greatest(
                    (SELECT archived_at FROM core.persons WHERE id = CAST(:subject AS uuid)),
                    (SELECT max(archived_at) FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                )::text
                SQL, [':subject' => $subject])->queryScalar(),
            'relationship_end' => $this->db->createCommand(<<<'SQL'
                SELECT max(left_at)::text FROM core.organization_memberships
                WHERE person_id = CAST(:subject AS uuid)
                SQL, [':subject' => $subject])->queryScalar(),
            default => null,
        };
        return is_string($value) && $value !== '' ? new DateTimeImmutable($value) : null;
    }
}
