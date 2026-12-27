<?php

declare(strict_types=1);

namespace App\Core\Organization\Application;

interface OrganizationRepository
{
    /** @return list<Organization> */
    public function listFor(?string $personId): array;
    public function pageFor(?string $personId, OrganizationPageQuery $query): OrganizationPage;
    public function create(string $code, string $name): ?Organization;
    public function activeOrganizationExists(string $id): bool;
    public function activePerson(string $personId): bool;
    public function activeMember(string $personId, string $organizationId): bool;
    /** Active person on this active human account and current membership, independent of temporary login locks. */
    public function activeHumanMemberPersonId(string $organizationId, string $accountId): ?string;
    /**
     * @param list<string> $personIds
     * @return array<string,string> Active person ID => public name
     */
    public function activeMemberNames(array $personIds, string $organizationId): array;
    /**
     * @param non-empty-list<string> $permissions All required on a single active account.
     * @param list<string>|null $personIds
     * @return array<string,array{name:string,role:string,accountIds:list<string>}> Members by person ID.
     */
    public function grantedMembers(
        string $organizationId,
        array $permissions,
        ?array $personIds = null,
        ?string $excludePersonId = null,
        ?string $namePattern = null,
        ?int $limit = null,
        int $offset = 0,
    ): array;
    /** @return iterable<OrganizationMembership> */
    public function members(string $organizationId): iterable;
    public function addMember(string $organizationId, string $personId): ?OrganizationMembership;
    public function leave(string $organizationId, string $personId): ?OrganizationMembership;
}
