<?php

declare(strict_types=1);

namespace App\Core\Organization\Infrastructure;

use App\Workspace\Application\SearchProviderInterface;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class CoreDirectorySearchProvider implements SearchProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceMembers $members,
    ) {}

    public function categories(): array
    {
        return ['people', 'organizations'];
    }

    public function moduleCode(): ?string
    {
        return null;
    }

    public function isAvailable(SearchQuery $query): bool
    {
        return $query->category === null || in_array($query->category, ['people', 'organizations'], true);
    }

    public function search(SearchQuery $query): array
    {
        $items = [];
        $totals = ['people' => 0, 'organizations' => 0];

        if ($query->category === null || $query->category === 'people') {
            $peopleRes = $this->searchPeople($query);
            $items = array_merge($items, $peopleRes['items']);
            $totals['people'] = $peopleRes['total'];
        }

        if ($query->category === null || $query->category === 'organizations') {
            $orgRes = $this->searchOrganizations($query);
            $items = array_merge($items, $orgRes['items']);
            $totals['organizations'] = $orgRes['total'];
        }

        return ['items' => $items, 'totalsByCategory' => $totals];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function searchPeople(SearchQuery $query): array
    {
        $items = [];
        $total = 0;
        foreach ($this->members->visible($query->organizationIds(), $query) as $r) {
            ++$total;
            if (count($items) >= $query->fetchLimit()) {
                continue;
            }
            $fullName = (string) $r['public_name'];
            $items[] = SearchSqlHelper::item(
                entityType: 'core.person',
                entityId: (string) $r['person_id'],
                category: 'people',
                title: $fullName,
                subtitle: (string) $r['organizationName'],
                snippet: $fullName,
                route: $r['person_id'] === $query->personId ? '/admin/profile' : '/admin/persons',
                module: 'core',
                organizationId: (string) $r['organization_id'],
                updatedAt: isset($r['updatedAt']) ? (string) $r['updatedAt'] : null,
                score: (float) ($r['score'] ?? 0.0),
            );
        }

        return ['items' => $items, 'total' => $total];
    }

    /** @return array{items: list<array<string, mixed>>, total: int} */
    private function searchOrganizations(SearchQuery $query): array
    {
        $expr = "o.name || ' ' || o.code";
        $matchExpr = SearchSqlHelper::matchExpr($expr);
        $scoreExpr = SearchSqlHelper::scoreExpr($expr);

        $params = [
            ':q' => $query->query,
            ':likeQ' => $query->likePattern,
            ':limit' => $query->fetchLimit(),
        ];

        $where = "o.status = 'active' AND o.id = ANY(CAST(:orgs AS uuid[])) AND {$matchExpr}";
        $params[':orgs'] = SearchSqlHelper::uuidArrayLiteral($query->organizationIds());

        $countParams = $params;
        unset($countParams[':limit']);
        $total = (int) ($this->db->createCommand("SELECT count(*) FROM core.organizations o WHERE {$where}", $countParams)->queryScalar() ?: 0);

        $rows = $this->db->createCommand(
            "SELECT o.id::text, o.code, o.name, o.updated_at::text AS \"updatedAt\", {$scoreExpr} AS score
             FROM core.organizations o
             WHERE {$where}
             ORDER BY score DESC, o.updated_at DESC, o.id
             LIMIT :limit",
            $params,
        )->queryAll();

        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $items[] = SearchSqlHelper::item(
                entityType: 'core.organization',
                entityId: (string) $r['id'],
                category: 'organizations',
                title: (string) $r['name'],
                subtitle: (string) $r['code'],
                snippet: (string) $r['name'],
                route: $query->hasPermission('core.organizations.read') ? '/admin/organizations' : '/workspace',
                module: 'core',
                organizationId: (string) $r['id'],
                updatedAt: isset($r['updatedAt']) ? (string) $r['updatedAt'] : null,
                score: (float) ($r['score'] ?? 0.0),
            );
        }

        return ['items' => $items, 'total' => $total];
    }
}
