<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\EducationAccess;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceEducationRows
{
    public function __construct(private ConnectionInterface $db, private EducationAccess $access) {}

    /** @return \Generator<int, array<string, mixed>> */
    public function groups(Scope|ParentScope $scope, ?SearchQuery $search = null): \Generator
    {
        $params = [':org' => $scope->organizationId];
        $from = 'FROM education.groups g';
        if ($scope->studentId === null) {
            $params[':actor'] = $scope->accountId;
            $where = PostgresEducationStore::where('g');
        } else {
            $params[':student'] = $scope->studentId;
            $from .= ' JOIN education.group_students gs ON gs.group_id=g.id AND gs.organization_id=g.organization_id';
            $where = 'gs.organization_id=CAST(:org AS uuid) AND gs.student_id=CAST(:student AS uuid)';
        }
        yield from $this->visible(
            $scope,
            'group',
            $search,
            $params,
            'g.name',
            'g.id::text, g.name, g.created_at::text AS "updatedAt"',
            $from . ' WHERE ' . $where . ' AND g.archived_at IS NULL',
            'g.name, g.id',
        );
    }

    /**
     * @param list<string>|null $ids
     * @return \Generator<int, array<string, mixed>>
     */
    public function lessons(Scope|ParentScope $scope, ?SearchQuery $search = null, ?array $ids = null): \Generator
    {
        $params = [':org' => $scope->organizationId];
        $from = 'FROM education.lessons l JOIN education.groups g ON g.id=l.group_id AND g.organization_id=l.organization_id';
        $location = 'l.location';
        if ($scope->studentId === null) {
            $params[':actor'] = $scope->accountId;
            $where = PostgresEducationStore::where('l');
        } else {
            $params[':student'] = $scope->studentId;
            $from .= ' JOIN education.attendance a ON a.lesson_id=l.id AND a.organization_id=l.organization_id
                LEFT JOIN education.group_students gs ON gs.group_id=l.group_id AND gs.student_id=a.student_id AND gs.organization_id=l.organization_id';
            $where = "a.organization_id=CAST(:org AS uuid) AND a.student_id=CAST(:student AS uuid)
                AND (l.status='completed' OR gs.student_id IS NOT NULL)";
            $location = "CASE WHEN gs.student_id IS NULL THEN '' ELSE l.location END";
        }
        if ($ids !== null) {
            $params[':ids'] = json_encode($ids, JSON_THROW_ON_ERROR);
            $where .= ' AND l.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)';
        } elseif ($search === null) {
            $where .= " AND l.status='scheduled' AND l.ends_at>=now() AND g.archived_at IS NULL";
        }
        yield from $this->visible(
            $scope,
            'lesson',
            $search,
            $params,
            "l.title || ' ' || COALESCE({$location}, '')",
            'l.id::text, l.title, l.starts_at::text AS "startsAt", l.ends_at::text AS "endsAt", l.status,
             g.id::text AS "groupId", g.name AS "groupName", l.created_at::text AS "updatedAt"',
            $from . ' WHERE ' . $where,
            'l.starts_at, l.id',
        );
    }

    /**
     * @param list<string>|null $ids
     * @return \Generator<int, array<string, mixed>>
     */
    public function homework(Scope|ParentScope $scope, ?SearchQuery $search = null, ?array $ids = null): \Generator
    {
        $params = [':org' => $scope->organizationId];
        $select = 'h.id::text, h.title, h.due_at::text AS "dueAt", h.status, h.created_at::text AS "updatedAt"';
        $from = 'FROM education.homework_assignments h';
        $where = 'h.organization_id=CAST(:org AS uuid) AND h.deleted_at IS NULL AND h.archived_at IS NULL';
        if ($scope->studentId === null) {
            $params[':actor'] = $scope->accountId;
            $where .= ' AND ' . PostgresHomeworkStore::TEACHER;
        } else {
            $params[':student'] = $scope->studentId;
            $params[':child'] = $scope instanceof ParentScope ? $scope->studentPersonId : $scope->personId;
            $select .= ", COALESCE(s.state,'NOT_STARTED') AS \"submissionState\"";
            $from .= ' JOIN education.homework_recipients r ON r.assignment_id=h.id AND r.organization_id=h.organization_id
                LEFT JOIN education.homework_submissions s ON s.recipient_id=r.id AND s.organization_id=r.organization_id';
            $where .= ' AND r.student_id=CAST(:student AS uuid) AND r.person_id=CAST(:child AS uuid)';
            $where .= $search === null && $ids === null ? " AND h.status='PUBLISHED'" : " AND h.status IN ('PUBLISHED','CLOSED')";
        }
        if ($ids !== null) {
            $params[':ids'] = json_encode($ids, JSON_THROW_ON_ERROR);
            $where .= ' AND h.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)';
        }
        if ($search !== null) {
            $select .= ', h.description';
        }
        yield from $this->visible(
            $scope,
            'homework',
            $search,
            $params,
            "h.title || ' ' || COALESCE(h.description, '')",
            $select,
            $from . ' WHERE ' . $where,
            'h.due_at ASC NULLS LAST, h.id',
        );
    }

    /**
     * @param array<non-empty-string, string> $params
     * @return \Generator<int, array<string, mixed>>
     */
    private function visible(
        Scope|ParentScope $scope,
        string $type,
        ?SearchQuery $search,
        array $params,
        string $expression,
        string $select,
        string $from,
        string $order,
    ): \Generator {
        if ($search !== null) {
            $params[':q'] = $search->query;
            $params[':likeQ'] = $search->likePattern;
            $select .= ', ' . SearchSqlHelper::scoreExpr($expression) . ' AS score';
            $from .= ' AND ' . SearchSqlHelper::matchExpr($expression);
            $order = 'score DESC, ' . $order;
        }
        $excluded = $this->access->resourceExclusions($scope, $type);
        $groups = $type === 'lesson' ? $this->access->resourceExclusions($scope, 'group') : [];
        if ($excluded === null || $groups === null) {
            return;
        }
        $resources = array_fill_keys($excluded, true);
        $groupIds = array_fill_keys($groups, true);
        $rows = $this->db->createCommand("SELECT {$select} {$from} ORDER BY {$order}", $params)->query();
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            if (isset($resources[(string) $row['id']])
                || (isset($row['groupId']) && isset($groupIds[(string) $row['groupId']]))) {
                continue;
            }
            if ($search === null) {
                unset($row['updatedAt']);
            }
            yield $row;
        }
    }

    public function allowed(Scope|ParentScope $scope, string $type, string $id): bool
    {
        return $scope instanceof ParentScope
            ? $this->access->familyResourceAllowed($scope, $type, $id)
            : $this->access->resourceAllowed($scope->personId, $type, $id);
    }
}
