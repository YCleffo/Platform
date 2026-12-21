<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

/**
 * Policy hook allowing domain modules (e.g. Education) to filter visible contacts or enforce scoped room rules
 * while keeping Universal Chat module decoupled from any single product.
 */
interface ChatContextPolicyInterface
{
    /**
     * @param list<array{room:string,person:string,kind:?string,resource:?string,accounts:list<string>}> $members
     * @return array<string,array<string,list<string>>> Eligible account IDs by room and person.
     */
    public function roomAccounts(string $organizationId, array $members): array;

    public function canCreateRoomWith(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomType,
        array $memberPersonIds,
        ?string $contextType = null,
        ?string $contextId = null,
    ): bool;

    /** @return list<array{id: string, personId: string, name: string, role: string, contextType?: ?string, contextId?: ?string, contextName?: ?string}> */
    public function listAvailableContacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        ?string $contextType = null,
        ?string $contextId = null,
        int $limit = 100,
        int $offset = 0,
    ): array;
}
