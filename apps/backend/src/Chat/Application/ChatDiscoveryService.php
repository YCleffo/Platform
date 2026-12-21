<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\Organization;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Chat discovery application service: the caller's organizations and the contacts
 * allowed by the active chat context policy.
 */
final readonly class ChatDiscoveryService
{
    public function __construct(
        private ConnectionInterface $db,
        private ChatAccess $access,
        private ChatContextPolicyInterface $contextPolicy,
    ) {}

    /** @return array{items: list<array{id: string, name: string}>, personId: string} */
    public function myOrganizations(AuthenticatedIdentity $identity, ?string $roomId = null): array
    {
        $personId = $this->access->assertPermission($identity, 'chat.use');
        $preferredOrg = null;
        if ($roomId !== null) {
            $room = RealtimeService::assertUuid($roomId, 'roomId');
            $preferredOrg = $this->db->createCommand(
                'SELECT organization_id::text FROM chat.active_members
                 WHERE person_id = CAST(:person AS uuid) AND room_id = CAST(:room AS uuid)',
                [':person' => $personId, ':room' => $room],
            )->queryScalar();
            if (!is_string($preferredOrg) || !$this->access->visibility->allows($identity->accountId, $personId, $preferredOrg, $room)) {
                $preferredOrg = null;
            }
        }
        $organizations = $this->access->organizationMemberships($personId);
        usort(
            $organizations,
            static fn(Organization $a, Organization $b): int =>
            (($b->id === $preferredOrg) <=> ($a->id === $preferredOrg)) ?: strcmp($a->name, $b->name),
        );
        $items = array_map(
            static fn(Organization $organization): array => ['id' => $organization->id, 'name' => $organization->name],
            $organizations,
        );
        return ['items' => $items, 'personId' => $personId];
    }

    /** @return array{items: list<array<string, mixed>>, hasMore: bool, offset: int} */
    public function contacts(
        AuthenticatedIdentity $identity,
        string $organizationId,
        ?string $query = null,
        array $context = [],
    ): array {
        $this->access->assertAccess($identity, $organizationId, 'chat.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rawContextType = $context['contextType'] ?? null;
        $contextType = is_string($rawContextType) && trim($rawContextType) !== ''
            ? mb_substr(trim($rawContextType), 0, 40)
            : null;
        $rawContextId = $context['contextId'] ?? null;
        $contextId = is_string($rawContextId) && $rawContextId !== ''
            ? RealtimeService::assertUuid($rawContextId, 'contextId')
            : null;
        if (($contextType === null) !== ($contextId === null)) {
            throw new HttpError(422, 'invalid_chat_context');
        }
        $limit = isset($context['limit']) && is_numeric($context['limit']) ? (int) $context['limit'] : 100;
        $offset = isset($context['offset']) && is_numeric($context['offset']) ? (int) $context['offset'] : 0;
        $limit = max(1, min(100, $limit));
        $offset = max(0, $offset);
        $rows = $this->contextPolicy->listAvailableContacts(
            $identity,
            $orgId,
            $query,
            $contextType,
            $contextId,
            $limit + 1,
            $offset,
        );
        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }
        return ['items' => $rows, 'hasMore' => $hasMore, 'offset' => $offset];
    }
}
