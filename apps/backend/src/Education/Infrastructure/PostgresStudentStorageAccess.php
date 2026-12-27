<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\StudentStorageAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresStudentStorageAccess implements StudentStorageAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function lockOwner(string $organizationId, string $studentId): ?array
    {
        if ($this->db->getTransaction() === null) {
            return null;
        }
        $row = $this->db->createCommand(
            'SELECT person_id::text AS "personId", owner_account_id::text AS "ownerAccountId"
            FROM education.students WHERE id=CAST(:student AS uuid) AND organization_id=CAST(:org AS uuid) FOR SHARE',
            [':student' => $studentId, ':org' => $organizationId],
        )->queryOne();
        if (!is_array($row) || !is_string($row['personId']) || !is_string($row['ownerAccountId'])) {
            return null;
        }
        return ['personId' => $row['personId'], 'ownerAccountId' => $row['ownerAccountId']];
    }

    public function allowsTransfer(string $organizationId, string $studentId, ?string $accountId): bool
    {
        $found = $this->db->createCommand(
            "SELECT 1 FROM education.students s
            JOIN core.persons p ON p.id=s.person_id AND p.status='active'
            JOIN core.organization_memberships m ON m.organization_id=s.organization_id AND m.person_id=s.person_id AND m.status='active'
            WHERE s.id=CAST(:student AS uuid) AND s.organization_id=CAST(:org AS uuid)
            AND (CAST(:actor AS uuid) IS NULL OR EXISTS (
                SELECT 1 FROM education.student_accounts sa JOIN core.accounts a ON a.id=sa.account_id AND a.person_id=s.person_id
                WHERE sa.student_id=s.id AND sa.account_id=CAST(:actor AS uuid) AND sa.revoked_at IS NULL
                AND a.status='active' AND a.archived_at IS NULL AND a.disabled_at IS NULL
            ))",
            [':student' => $studentId, ':org' => $organizationId, ':actor' => $accountId],
        )->queryScalar();
        return $found !== false && $found !== null;
    }
}
