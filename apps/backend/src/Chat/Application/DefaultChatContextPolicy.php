<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;

final readonly class DefaultChatContextPolicy implements ChatContextPolicyInterface
{
    public function __construct(
        private OrganizationRepository $organizations,
    ) {}

    public function canUse(AuthenticatedIdentity $identity, string $organizationId): bool
    {
        $person = $identity->personId;
        if ($person === null) {
            return false;
        }
        $members = $this->organizations->grantedMembers($organizationId, ['chat.use'], [$person]);
        return in_array($identity->accountId, $members[$person]['accountIds'] ?? [], true);
    }

    /**
     * @param list<array{room:string,person:string,kind:?string,resource:?string,accounts:list<string>}> $members
     * @return array<string,array<string,list<string>>> Eligible account IDs by room and person.
     */
    public function roomAccounts(string $organizationId, array $members): array
    {
        $allowed = [];
        foreach ($members as $member) {
            if (!in_array($member['kind'], ['student', 'group'], true)) {
                $allowed[$member['room']][$member['person']] = $member['accounts'];
            }
        }
        return $allowed;
    }

    public function canCreateRoomWith(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomType,
        array $memberPersonIds,
        ?string $contextType = null,
        ?string $contextId = null,
    ): bool {
        if (!$this->canUse($identity, $organizationId) || in_array($contextType, ['student', 'group'], true)) {
            return false;
        }
        $selected = [];
        foreach ($memberPersonIds as $personId) {
            if (!is_string($personId) || !preg_match('/^[0-9a-f]{8}-(?:[0-9a-f]{4}-){3}[0-9a-f]{12}$/iD', $personId)) {
                return false;
            }
            $selected[strtolower($personId)] = true;
        }
        return $selected === [] || count($selected) === count($this->organizations->grantedMembers(
            $organizationId,
            ['chat.use'],
            array_keys($selected),
        ));
    }

    public function listAvailableContacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        ?string $contextType = null,
        ?string $contextId = null,
        int $limit = 100,
        int $offset = 0,
    ): array {
        if (!$this->canUse($identity, $organizationId) || in_array($contextType, ['student', 'group'], true)) {
            return [];
        }
        $search = ChatContactSearch::normalize($query ?? '');
        $members = $this->organizations->grantedMembers(
            $organizationId,
            ['chat.use'],
            excludePersonId: $identity->personId,
            namePattern: $search === '' ? null : ChatContactSearch::likePattern($search),
            limit: max(1, min(101, $limit)),
            offset: max(0, $offset),
        );
        $out = [];
        foreach ($members as $id => $member) {
            $out[] = [
                'id' => $id,
                'personId' => $id,
                'name' => $member['name'],
                'role' => $member['role'],
            ];
        }
        return $out;
    }
}
