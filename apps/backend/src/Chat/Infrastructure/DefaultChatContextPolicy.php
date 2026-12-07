<?php

declare(strict_types=1);

namespace App\Chat\Infrastructure;

use App\Chat\Application\ChatContactSearch;
use App\Chat\Application\ChatContextPolicyInterface;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DefaultChatContextPolicy implements ChatContextPolicyInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
    ) {}

    public function canCreateRoomWith(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $roomType,
        array $memberPersonIds,
        ?string $contextType = null,
        ?string $contextId = null,
    ): bool {
        $actorPerson = $identity->personId;
        if ($actorPerson === null || !$this->organizations->activeMember($actorPerson, $organizationId)) {
            return false;
        }
        if ($memberPersonIds === []) {
            return true;
        }
        $selected = [];
        foreach ($memberPersonIds as $personId) {
            if (!is_string($personId) || !preg_match('/^[0-9a-f-]{36}$/i', $personId)) {
                return false;
            }
            $selected[strtolower($personId)] = true;
        }
        $count = $this->db->createCommand(
            "SELECT count(*) FROM core.organization_memberships membership
             JOIN core.persons person ON person.id = membership.person_id AND person.status = 'active'
             WHERE membership.organization_id = CAST(:org AS uuid) AND membership.status = 'active'
               AND membership.person_id = ANY(CAST(:people AS uuid[]))",
            [':org' => $organizationId, ':people' => '{' . implode(',', array_keys($selected)) . '}'],
        )->queryScalar();
        return (int) $count === count($selected);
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
        $actorPerson = $identity->personId;
        if ($actorPerson === null || !$this->organizations->activeMember($actorPerson, $organizationId)) {
            return [];
        }
        $limit = max(1, min(101, $limit));
        $offset = max(0, $offset);

        $searchSql = '';
        $params = [':org' => $organizationId, ':self' => $actorPerson];
        $search = $query === null ? '' : ChatContactSearch::normalize($query);
        if ($search !== '') {
            $searchSql = " AND (
                p.display_name ILIKE :q ESCAPE '!'
                OR p.given_name ILIKE :q ESCAPE '!'
                OR p.family_name ILIKE :q ESCAPE '!'
                OR CONCAT_WS(' ', p.given_name, p.family_name) ILIKE :q ESCAPE '!'
            )";
            $params[':q'] = ChatContactSearch::likePattern($search);
        }

        $rows = $this->db->createCommand(
            "SELECT
                p.id::text AS id,
                p.id::text AS \"personId\",
                COALESCE(NULLIF(p.display_name, ''), NULLIF(CONCAT_WS(' ', p.given_name, p.family_name), ''), 'Member') AS name,
                COALESCE(
                    (SELECT r.code FROM core.accounts a
                     JOIN core.account_roles ar ON ar.account_id = a.id
                     JOIN core.roles r ON r.id = ar.role_id
                     WHERE a.person_id = p.id
                     ORDER BY r.code LIMIT 1),
                    'member'
                ) AS role
             FROM core.organization_memberships om
             JOIN core.persons p ON p.id = om.person_id
             WHERE om.organization_id = CAST(:org AS uuid)
               AND om.status = 'active'
               AND p.status = 'active'
               AND p.id <> CAST(:self AS uuid)
               {$searchSql}
             ORDER BY name ASC, p.id ASC
             LIMIT {$limit} OFFSET {$offset}",
            $params,
        )->queryAll();

        $out = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $out[] = [
                'id' => (string) $r['id'],
                'personId' => (string) $r['personId'],
                'name' => (string) $r['name'],
                'role' => (string) $r['role'],
            ];
        }
        return $out;
    }
}
