<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Membership and account facts for already authorized organization operations. */
final readonly class OrganizationMemberAvailability
{
    public function __construct(private ConnectionInterface $db) {}

    /** Missing evidence, a temporary login lock or a lost module permission cannot establish departure. */
    public function confirmedUnavailable(string $organizationId, string $personId): bool
    {
        return $this->db->createCommand(<<<'SQL'
            SELECT count(*) > 0 AND (bool_and(status = 'left') OR (
                SELECT bool_and(status IN ('disabled', 'archived') OR disabled_at IS NOT NULL OR archived_at IS NOT NULL)
                FROM core.accounts WHERE person_id = CAST(:person AS uuid) AND account_type = 'human'
            ))
            FROM core.organization_memberships
            WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)
            SQL, [':org' => $organizationId, ':person' => $personId])->queryScalar() === true;
    }

    /**
     * Hold the links stable until the caller commits and recheck availability after taking the locks.
     * Take these locks before any resource that belongs to the people: erasure and archiving lock people first.
     * Rows that only reference a person may still be inserted, so their writers cannot deadlock with the caller.
     *
     * @param non-empty-list<string> $people
     */
    public function lock(string $organizationId, array $people): void
    {
        $ids = [':people' => json_encode($people, JSON_THROW_ON_ERROR)];
        $members = [...$ids, ':org' => $organizationId];
        $scope = 'person_id IN (SELECT jsonb_array_elements_text(CAST(:people AS jsonb))::uuid)';
        $peopleInOrganization = $this->db->createCommand(
            "SELECT id FROM core.persons WHERE id IN (SELECT person_id FROM core.organization_memberships
             WHERE organization_id = CAST(:org AS uuid) AND {$scope}) ORDER BY id FOR NO KEY UPDATE",
            $members,
        )->queryColumn();
        $this->db->createCommand(
            "SELECT id FROM core.organization_memberships WHERE organization_id = CAST(:org AS uuid)
               AND {$scope} ORDER BY id FOR SHARE",
            $members,
        )->queryColumn();
        $this->db->createCommand(
            "SELECT id FROM core.accounts WHERE {$scope} ORDER BY id FOR SHARE",
            [':people' => json_encode($peopleInOrganization, JSON_THROW_ON_ERROR)],
        )->queryColumn();
    }
}
