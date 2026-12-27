<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

/**
 * Organization membership facts for authorized set operations in the caller's SQL snapshot.
 * These projections do not grant access to an organization or any of its resources.
 */
final readonly class OrganizationMembershipProjection
{
    public string $sql;
    /** @var array{':membershipOrg':string} */
    public array $params;

    private function __construct(string $organizationId, bool $requireActivePerson)
    {
        $person = $requireActivePerson
            ? "JOIN core.persons p ON p.id = m.person_id AND p.status = 'active'"
            : '';
        $this->sql = "SELECT m.organization_id, m.person_id FROM core.organization_memberships m
            {$person}
            WHERE m.organization_id = CAST(:membershipOrg AS uuid) AND m.status = 'active'";
        $this->params = [':membershipOrg' => $organizationId];
    }

    public static function active(string $organizationId): self
    {
        return new self($organizationId, false);
    }

    public static function activeForActivePersons(string $organizationId): self
    {
        return new self($organizationId, true);
    }
}
