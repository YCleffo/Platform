<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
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
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $room = $roomId === null ? null : RealtimeService::assertUuid($roomId, 'roomId');
        $rows = $this->db->createCommand(
            "SELECT o.id::text, o.name
             FROM core.organization_memberships om
             JOIN core.organizations o ON o.id = om.organization_id
             LEFT JOIN chat.active_members m ON m.organization_id = o.id AND m.person_id = om.person_id
                AND m.room_id = CAST(:room AS uuid) AND m.left_at IS NULL
             WHERE om.person_id = CAST(:person AS uuid)
               AND om.status = 'active'
               AND o.status = 'active'
             ORDER BY (m.room_id IS NULL), o.name ASC",
            [':person' => $personId, ':room' => $room],
        )->queryAll();

        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $items[] = [
                'id' => (string) $r['id'],
                'name' => (string) $r['name'],
            ];
        }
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
