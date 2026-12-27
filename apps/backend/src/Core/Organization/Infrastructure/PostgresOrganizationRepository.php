<?php

declare(strict_types=1);

namespace App\Core\Organization\Infrastructure;

use App\Core\Organization\Application\Organization;
use App\Core\Organization\Application\OrganizationMembership;
use App\Core\Organization\Application\OrganizationPage;
use App\Core\Organization\Application\OrganizationPageQuery;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use Yiisoft\Db\Connection\ConnectionInterface;
use DomainException;
use UnexpectedValueException;

final readonly class PostgresOrganizationRepository implements OrganizationRepository
{
    private const string LIST_COLUMNS = 'o.id::text, o.code, o.name, o.status, o.created_at::text, '
        . 'o.updated_at::text, o.archived_at::text, m.id::text AS membership_id';

    private const string LIST_SCOPE = <<<'SQL'
        FROM core.organizations o
        LEFT JOIN core.organization_memberships m ON m.organization_id = o.id
            AND m.person_id = CAST(:person AS uuid) AND m.status = 'active'
        LEFT JOIN core.persons p ON p.id = m.person_id AND p.status = 'active' AND p.archived_at IS NULL
        WHERE o.status = 'active' AND (CAST(:person AS uuid) IS NULL OR p.id IS NOT NULL)
        SQL;

    public function __construct(
        private ConnectionInterface $db,
        private \App\PlatformRuntime\InstallationAccess $installation,
        private PrivacyResourceUsePolicy $privacy,
    ) {}

    /** @return list<Organization> */
    public function listFor(?string $personId): array
    {
        $rows = $this->db->createCommand(
            'SELECT ' . self::LIST_COLUMNS . ' ' . self::LIST_SCOPE . ' ORDER BY o.code LIMIT 1000',
            [':person' => $personId],
        )->queryAll();

        return array_map(self::organization(...), array_values(array_filter(
            $rows,
            fn(array $row): bool => $this->visibleTo($personId, $row['membership_id'] ?? null),
        )));
    }

    public function pageFor(?string $personId, OrganizationPageQuery $query): OrganizationPage
    {
        $scope = self::LIST_SCOPE;
        $parameters = [':person' => $personId];
        if ($query->search !== '') {
            $scope .= ' AND (strpos(lower(o.name), lower(:query)) > 0 OR strpos(lower(o.code), lower(:query)) > 0)';
            $parameters[':query'] = $query->search;
        }
        $column = match ($query->sort) {
            'name' => 'o.name',
            'code' => 'o.code',
            'createdAt' => 'o.created_at',
        };
        $order = ' ORDER BY ' . $column . ($query->descending ? ' DESC' : ' ASC') . ', o.id';
        $sql = 'SELECT ' . self::LIST_COLUMNS . ' ' . $scope . $order;

        if ($personId === null) {
            $total = (int) $this->db->createCommand('SELECT COUNT(*) ' . $scope, $parameters)->queryScalar();
            $rows = $this->db->createCommand($sql . ' LIMIT :limit OFFSET :offset', $parameters + [
                ':limit' => $query->limit, ':offset' => $query->offset,
            ])->queryAll();

            return new OrganizationPage(array_map(self::organization(...), $rows), $query->limit, $query->offset, $total);
        }

        // Privacy checks belong to the shared policy. Neither the page nor its total can include a blocked membership.
        $items = [];
        $total = 0;
        foreach ($this->db->createCommand($sql, $parameters)->queryAll() as $row) {
            if ($this->visibleTo($personId, $row['membership_id'] ?? null)) {
                if ($total >= $query->offset && count($items) < $query->limit) {
                    $items[] = self::organization($row);
                }
                $total++;
            }
        }

        return new OrganizationPage($items, $query->limit, $query->offset, $total);
    }

    private function visibleTo(?string $personId, mixed $membershipId): bool
    {
        return $personId === null || (is_string($membershipId) && $this->privacy->allowed(
            $personId,
            'core.organization_membership',
            $membershipId,
            'identity',
        ));
    }

    public function create(string $code, string $name): ?Organization
    {
        $this->installation->assertGrowth('organizations', 1, fn(): int => (int) $this->db->createCommand(
            'SELECT count(*) FROM core.organizations WHERE archived_at IS NULL',
        )->queryScalar());
        $row = $this->db->createCommand(<<<'SQL'
            INSERT INTO core.organizations (code, name) VALUES (:code, :name)
            ON CONFLICT (code) DO NOTHING
            RETURNING id::text, code, name, status, created_at::text, updated_at::text, archived_at::text
            SQL, [':code' => $code, ':name' => $name])->queryOne();
        return is_array($row) ? self::organization($row) : null;
    }

    public function activeOrganizationExists(string $id): bool
    {
        return (bool) $this->db->createCommand(
            "SELECT EXISTS(SELECT 1 FROM core.organizations WHERE id = CAST(:id AS uuid) AND status = 'active')",
            [':id' => $id],
        )->queryScalar();
    }

    public function activePerson(string $personId): bool
    {
        return (bool) $this->db->createCommand(
            "SELECT EXISTS(SELECT 1 FROM core.persons WHERE id = CAST(:id AS uuid) AND status = 'active' AND archived_at IS NULL)",
            [':id' => $personId],
        )->queryScalar();
    }

    public function activeMember(string $personId, string $organizationId): bool
    {
        return $this->activeMemberNames([$personId], $organizationId) !== [];
    }

    public function activeHumanMemberPersonId(string $organizationId, string $accountId): ?string
    {
        $person = $this->db->createCommand(<<<'SQL'
            SELECT a.person_id::text FROM core.accounts a
            JOIN core.persons p ON p.id = a.person_id AND p.status = 'active'
            JOIN core.organization_memberships m ON m.person_id = p.id AND m.status = 'active' AND m.left_at IS NULL
            JOIN core.organizations o ON o.id = m.organization_id AND o.status = 'active'
            WHERE a.id = CAST(:account AS uuid) AND o.id = CAST(:organization AS uuid) AND a.account_type = 'human'
              AND a.status = 'active' AND a.disabled_at IS NULL AND a.archived_at IS NULL
            SQL, [':account' => $accountId, ':organization' => $organizationId])->queryScalar();
        return is_string($person) ? $person : null;
    }

    public function activeMemberNames(array $personIds, string $organizationId): array
    {
        if ($personIds === []) {
            return [];
        }
        /** @var list<array{id:string,person_id:string,public_name:string}> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT m.id::text, m.person_id::text, p.public_name
            FROM core.organization_memberships m
            JOIN core.organizations o ON o.id = m.organization_id
            JOIN core.persons p ON p.id = m.person_id
            WHERE m.person_id IN (SELECT jsonb_array_elements_text(CAST(:persons AS jsonb))::uuid)
              AND m.organization_id = CAST(:organization AS uuid)
              AND m.status = 'active' AND o.status = 'active'
              AND p.status = 'active' AND p.archived_at IS NULL
            SQL, [
            ':persons' => json_encode($personIds, JSON_THROW_ON_ERROR),
            ':organization' => $organizationId,
        ])->queryAll();
        $allowed = $this->allowedMemberships($rows);
        $names = [];
        foreach ($rows as $row) {
            if (isset($allowed[$row['id']])) {
                $names[$row['person_id']] = $row['public_name'];
            }
        }
        return $names;
    }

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
    ): array {
        if ($personIds === [] || ($limit !== null && $limit <= 0)) {
            return [];
        }
        $filters = '';
        $params = [':organization' => $organizationId];
        $codes = [];
        foreach (array_values(array_unique($permissions)) as $index => $permission) {
            $placeholder = ':permission' . $index;
            $codes[] = $placeholder;
            $params[$placeholder] = $permission;
        }
        $required = count($codes);
        $placeholders = implode(', ', $codes);
        if ($personIds !== null && count($personIds) === 1) {
            $filters .= ' AND m.person_id = CAST(:person AS uuid)';
            $params[':person'] = $personIds[0];
        } elseif ($personIds !== null) {
            $filters .= ' AND m.person_id IN (SELECT jsonb_array_elements_text(CAST(:persons AS jsonb))::uuid)';
            $params[':persons'] = json_encode($personIds, JSON_THROW_ON_ERROR);
        }
        if ($excludePersonId !== null) {
            $filters .= ' AND m.person_id <> CAST(:self AS uuid)';
            $params[':self'] = $excludePersonId;
        }
        if ($namePattern !== null) {
            $filters .= " AND (p.display_name ILIKE :q ESCAPE '!' OR p.given_name ILIKE :q ESCAPE '!'
                OR p.family_name ILIKE :q ESCAPE '!' OR CONCAT_WS(' ', p.given_name, p.family_name) ILIKE :q ESCAPE '!')";
            $params[':q'] = $namePattern;
        }
        $sql = <<<SQL
            WITH granting_roles AS MATERIALIZED (
                SELECT r.id, r.code, p.code AS permission
                FROM core.permissions p
                JOIN core.role_permissions rp ON rp.permission_id=p.id
                JOIN core.roles r ON r.id=rp.role_id
                WHERE p.code IN ({$placeholders})
                UNION ALL
                SELECT id, code, NULL FROM core.roles WHERE code='core.superadmin'
            ), candidates AS MATERIALIZED (
                SELECT m.id, m.person_id, p.public_name, a.id AS account_id
                FROM core.organization_memberships m
                -- OFFSET 0 keeps status filters outside indexed lookups. With stale statistics after bulk imports,
                -- pushing them down can rescan every active person or account for each membership.
                JOIN LATERAL (
                    SELECT public_name, status, archived_at, display_name, given_name, family_name
                    FROM core.persons
                    WHERE id = m.person_id
                    OFFSET 0
                ) p ON p.status = 'active' AND p.archived_at IS NULL
                JOIN LATERAL (
                    SELECT id, account_type, status, archived_at, disabled_at, locked_until
                    FROM core.accounts
                    WHERE person_id = m.person_id
                    OFFSET 0
                ) a ON a.account_type = 'human' AND a.status = 'active'
                    AND a.archived_at IS NULL AND a.disabled_at IS NULL AND (a.locked_until IS NULL OR a.locked_until <= now())
                WHERE m.organization_id = CAST(:organization AS uuid) AND m.status = 'active' {$filters}
                  AND EXISTS (
                      SELECT 1 FROM core.organizations WHERE id = CAST(:organization AS uuid) AND status = 'active'
                  )
            )
            SELECT c.id::text, c.person_id::text, c.public_name, min(grants.role) AS role,
                   string_agg(c.account_id::text, ',') AS accounts
            FROM candidates c
            JOIN LATERAL (
                SELECT min(r.code) AS role
                FROM core.account_roles ar
                JOIN granting_roles r ON r.id = ar.role_id
                WHERE ar.account_id = c.account_id AND (ar.expires_at IS NULL OR ar.expires_at > now())
                HAVING bool_or(r.code = 'core.superadmin') OR count(DISTINCT r.permission) = {$required}
            ) grants ON true
            GROUP BY c.id, c.person_id, c.public_name
            ORDER BY public_name, person_id
            LIMIT CAST(:batch AS integer) OFFSET CAST(:skip AS integer)
            SQL;
        // Count only visible memberships toward the requested offset, without sorting once per small skipped page.
        $batch = min(16384, max(128, min(16384, $offset) + min(16384, $limit ?? ($personIds === null ? 16384 : count($personIds)))));
        $params[':batch'] = $batch;
        $cursor = 0;
        $members = [];
        do {
            /** @var list<array{id:string,person_id:string,public_name:string,role:string,accounts:string}> $rows */
            $rows = $this->db->createCommand($sql, [...$params, ':skip' => $cursor])->queryAll();
            $cursor += count($rows);
            $allowed = $this->allowedMemberships($rows);
            foreach ($rows as $row) {
                if (!isset($allowed[$row['id']])) {
                    continue;
                }
                if ($offset > 0) {
                    --$offset;
                    continue;
                }
                $members[$row['person_id']] = [
                    'name' => $row['public_name'],
                    'role' => $row['role'],
                    'accountIds' => explode(',', $row['accounts']),
                ];
                if ($limit !== null && count($members) >= $limit) {
                    return $members;
                }
            }
        } while (count($rows) === $batch);
        return $members;
    }

    /**
     * @param list<array{id:string,person_id:string,...}> $rows
     * @return array<string,string>
     */
    private function allowedMemberships(array $rows): array
    {
        return $this->privacy->allowedResources(
            array_column($rows, 'person_id', 'id'),
            'core.organization_membership',
            'identity',
        );
    }

    public function members(string $organizationId): iterable
    {
        $params = [':organization' => $organizationId, ':joined' => null, ':after' => null, ':batch' => 512];
        do {
            /** @var list<array{id:string,organization_id:string,person_id:string,status:string,joined_at:string,left_at:?string,created_at:string,updated_at:string}> $rows */
            $rows = $this->db->createCommand(<<<'SQL'
                SELECT m.id::text, m.organization_id::text, m.person_id::text, m.status,
                       m.joined_at::text, m.left_at::text, m.created_at::text, m.updated_at::text
                FROM core.organization_memberships m WHERE m.organization_id = CAST(:organization AS uuid)
                    AND (CAST(:after AS uuid) IS NULL OR (m.joined_at,m.id) > (CAST(:joined AS timestamptz),CAST(:after AS uuid)))
                ORDER BY m.joined_at,m.id LIMIT CAST(:batch AS integer)
                SQL, $params)->queryAll();
            $allowed = $this->allowedMemberships($rows);
            foreach ($rows as $row) {
                $params[':joined'] = $row['joined_at'];
                $params[':after'] = $row['id'];
                if (isset($allowed[$row['id']])) {
                    yield self::membership($row);
                }
            }
        } while (count($rows) === $params[':batch']);
    }

    public function addMember(string $organizationId, string $personId): ?OrganizationMembership
    {
        if (!$this->privacy->allowed(
            $personId,
            'core.organization_membership',
            $organizationId,
            'identity',
        )) {
            throw new DomainException('Organization membership processing is restricted.');
        }
        $row = $this->db->createCommand(<<<'SQL'
            INSERT INTO core.organization_memberships (organization_id, person_id)
            SELECT o.id, p.id FROM core.organizations o CROSS JOIN core.persons p
            WHERE o.id = CAST(:organization AS uuid) AND o.status = 'active'
              AND p.id = CAST(:person AS uuid) AND p.status = 'active' AND p.archived_at IS NULL
            ON CONFLICT (organization_id, person_id) WHERE status = 'active' DO NOTHING
            RETURNING id::text, organization_id::text, person_id::text, status,
                      joined_at::text, left_at::text, created_at::text, updated_at::text
            SQL, [':organization' => $organizationId, ':person' => $personId])->queryOne();
        return is_array($row) ? self::membership($row) : null;
    }

    public function leave(string $organizationId, string $personId): ?OrganizationMembership
    {
        $row = $this->db->createCommand(<<<'SQL'
            UPDATE core.organization_memberships SET status = 'left', left_at = now(), updated_at = now()
            WHERE organization_id = CAST(:organization AS uuid) AND person_id = CAST(:person AS uuid)
              AND status = 'active'
            RETURNING id::text, organization_id::text, person_id::text, status,
                      joined_at::text, left_at::text, created_at::text, updated_at::text
            SQL, [':organization' => $organizationId, ':person' => $personId])->queryOne();
        return is_array($row) ? self::membership($row) : null;
    }

    private static function organization(array $row): Organization
    {
        if (!isset($row['id'], $row['code'], $row['name'], $row['status'], $row['created_at'], $row['updated_at'])
            || !is_string($row['id']) || !is_string($row['code'])
            || !is_string($row['name']) || !is_string($row['status'])
            || !is_string($row['created_at']) || !is_string($row['updated_at'])
            || !array_key_exists('archived_at', $row)
            || ($row['archived_at'] !== null && !is_string($row['archived_at']))) {
            throw new UnexpectedValueException('Invalid organization row.');
        }

        return new Organization(
            $row['id'],
            $row['code'],
            $row['name'],
            $row['status'],
            $row['created_at'],
            $row['updated_at'],
            $row['archived_at'],
        );
    }

    /** @param array<string, mixed> $row */
    private static function membership(array $row): OrganizationMembership
    {
        return new OrganizationMembership(
            (string) $row['id'],
            (string) $row['organization_id'],
            (string) $row['person_id'],
            (string) $row['status'],
            (string) $row['joined_at'],
            $row['left_at'] === null ? null : (string) $row['left_at'],
            (string) $row['created_at'],
            (string) $row['updated_at'],
        );
    }
}
