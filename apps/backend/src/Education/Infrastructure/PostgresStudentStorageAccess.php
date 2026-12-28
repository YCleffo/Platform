<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Core\Account\Application\AccountReadProjection;
use App\Core\Organization\Application\OrganizationMembershipProjection;
use App\Education\Application\StudentStorageAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresStudentStorageAccess implements StudentStorageAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function lockOwner(string $organizationId, string $studentId, ?string $teacherAccountId = null): ?array
    {
        if ($this->db->getTransaction() === null) {
            return null;
        }
        $params = [':student' => $studentId, ':org' => $organizationId];
        $scope = 's.organization_id=CAST(:org AS uuid)';
        if ($teacherAccountId !== null) {
            $scope = PostgresEducationStore::where('s');
            $params[':actor'] = $teacherAccountId;
        }
        $row = $this->db->createCommand(
            'SELECT s.person_id::text AS "personId", s.owner_account_id::text AS "ownerAccountId"
             FROM education.students s WHERE s.id=CAST(:student AS uuid) AND ' . $scope . ' FOR SHARE OF s',
            $params,
        )->queryOne();
        if (!is_array($row) || !is_string($row['personId']) || !is_string($row['ownerAccountId'])) {
            return null;
        }
        // A colleague's access depends on both links, which can be revoked
        // without updating the student. Hold one common group through commit.
        if ($teacherAccountId !== null && $teacherAccountId !== $row['ownerAccountId']) {
            $assignment = $this->db->createCommand(
                'SELECT gs.group_id FROM education.group_students gs
                 JOIN education.group_teachers gt ON gt.organization_id=gs.organization_id AND gt.group_id=gs.group_id
                 WHERE gs.organization_id=CAST(:org AS uuid) AND gs.student_id=CAST(:student AS uuid)
                   AND gt.account_id=CAST(:actor AS uuid)
                 ORDER BY gs.group_id LIMIT 1 FOR SHARE OF gs, gt',
                $params,
            )->queryScalar();
            if (!is_string($assignment)) {
                return null;
            }
        }
        return ['personId' => $row['personId'], 'ownerAccountId' => $row['ownerAccountId']];
    }

    public function allowsTransfer(string $organizationId, string $studentId, ?string $accountId): bool
    {
        $members = OrganizationMembershipProjection::activeForActivePersons($organizationId);
        $actor = AccountReadProjection::activeAccount($accountId);
        $found = $this->db->createCommand(
            "SELECT 1 FROM education.students s
             JOIN ({$members->sql}) m ON m.organization_id=s.organization_id AND m.person_id=s.person_id
             WHERE s.id=CAST(:student AS uuid)
               AND (CAST(:actor AS uuid) IS NULL OR EXISTS (
                   SELECT 1 FROM education.student_accounts sa
                   JOIN ({$actor->sql}) a ON a.id=sa.account_id AND a.person_id=s.person_id
                   WHERE sa.student_id=s.id AND sa.revoked_at IS NULL
               ))",
            [...$members->params, ...$actor->params, ':student' => $studentId, ':actor' => $accountId],
        )->queryScalar();
        return $found !== false && $found !== null;
    }
}
