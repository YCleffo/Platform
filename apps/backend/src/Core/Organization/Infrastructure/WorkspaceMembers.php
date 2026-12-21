<?php

declare(strict_types=1);

namespace App\Core\Organization\Infrastructure;

use App\Core\Privacy\Application\PrivacyResourceUsePolicy;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceMembers
{
    public function __construct(private ConnectionInterface $db, private PrivacyResourceUsePolicy $privacy) {}

    /**
     * @param list<string> $organizationIds
     * @return \Generator<int, array<string, mixed>>
     */
    public function visible(array $organizationIds, ?SearchQuery $search = null): \Generator
    {
        $params = [':orgs' => SearchSqlHelper::uuidArrayLiteral($organizationIds)];
        $select = '';
        $where = '';
        $order = '';
        if ($search !== null) {
            $score = SearchSqlHelper::scoreExpr('p.public_name');
            $select = ", p.public_name, p.updated_at::text AS \"updatedAt\", o.name AS \"organizationName\", {$score} AS score";
            $where = " AND btrim(p.public_name) <> '' AND " . SearchSqlHelper::matchExpr('p.public_name');
            $order = ' ORDER BY score DESC, p.updated_at DESC, m.id';
            $params[':q'] = $search->query;
            $params[':likeQ'] = $search->likePattern;
            if (!$search->hasPermission('core.persons.read')) {
                $where .= ' AND p.id = CAST(:person AS uuid)';
                $params[':person'] = $search->personId;
            }
        }

        $rows = $this->db->createCommand(
            "SELECT m.id::text, m.person_id::text, m.organization_id::text {$select}
             FROM core.organization_memberships m
             JOIN core.persons p ON p.id = m.person_id
             JOIN core.organizations o ON o.id = m.organization_id
             WHERE m.organization_id = ANY(CAST(:orgs AS uuid[]))
               AND m.status = 'active' AND o.status = 'active'
               AND p.status = 'active' AND p.archived_at IS NULL {$where} {$order}",
            $params,
        )->query();

        $batch = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 200) {
                yield from $this->filter($batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->filter($batch);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return \Generator<int, array<string, mixed>>
     */
    private function filter(array $rows): \Generator
    {
        $subjects = [];
        foreach ($rows as $row) {
            $subjects[(string) $row['id']] = (string) $row['person_id'];
        }
        $allowed = $this->privacy->allowedResources($subjects, 'core.organization_membership', 'identity');
        foreach ($rows as $row) {
            if (isset($allowed[(string) $row['id']])) {
                yield $row;
            }
        }
    }
}
