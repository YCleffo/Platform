<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\EducationAccess;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Workspace\Application\SearchProviderInterface;
use App\Workspace\Application\SearchQuery;
use App\Workspace\Application\SearchSqlHelper;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class EducationSearchProvider implements SearchProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private EducationAccess $access,
        private WorkspaceEducationRoles $roles,
        private WorkspaceEducationRows $rows,
    ) {}

    public function categories(): array
    {
        return ['education', 'people'];
    }

    public function moduleCode(): ?string
    {
        return 'education';
    }

    public function isAvailable(SearchQuery $query): bool
    {
        return ($query->category === null || in_array($query->category, $this->categories(), true))
            && $query->isModuleEnabled('education') && $query->hasPermission('education.access');
    }

    public function search(SearchQuery $query): array
    {
        $items = [];
        $limit = $query->fetchLimit();
        $seen = [];
        $totals = ['education' => 0, 'people' => 0];
        $people = $query->category !== 'education' && !$query->hasPermission('core.persons.read');
        $education = $query->category !== 'people';
        if ($people || $education) {
            foreach ($query->organizationIds('education') as $org) {
                $roles = $this->roles->scopes($query->identity, $org);
                foreach (array_filter([$roles['teacher'], $roles['student'], ...$roles['parents']]) as $scope) {
                    foreach ($this->matches($scope, $query, $education, $people) as $item) {
                        $key = $org . ':' . (string) $item['id'];
                        if (isset($seen[$key])) {
                            continue;
                        }
                        $seen[$key] = true;
                        ++$totals[(string) $item['category']];
                        $items[] = $item;
                        if (count($items) >= $limit + 100) {
                            usort($items, SearchSqlHelper::compare(...));
                            $items = array_slice($items, 0, $limit);
                        }
                    }
                }
            }
        }
        usort($items, SearchSqlHelper::compare(...));
        return ['items' => array_slice($items, 0, $limit), 'totalsByCategory' => $totals];
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function matches(Scope|ParentScope $scope, SearchQuery $query, bool $education, bool $people): \Generator
    {
        $directory = $scope->studentId !== null || $query->hasPermission('education.people.manage');
        $filter = $query->entityType;
        if ($education) {
            if ($directory && ($filter === null || $filter === 'education.group')) {
                foreach ($this->rows->groups($scope, $query) as $row) {
                    yield self::item($scope, $row, 'group', (string) $row['name']);
                }
            }
            if ($filter === null || $filter === 'education.lesson') {
                foreach ($this->rows->lessons($scope, $query) as $row) {
                    yield self::item($scope, $row, 'lesson', (string) $row['title']);
                }
            }
            if (($scope->studentId !== null || $query->hasPermission('education.homework.manage'))
                && ($filter === null || $filter === 'education.homework')) {
                foreach ($this->rows->homework($scope, $query) as $row) {
                    $snippet = SearchSqlHelper::snippet((string) ($row['description'] ?? ''), $query->query);
                    yield self::item($scope, $row, 'homework', (string) $row['title'], $snippet);
                }
            }
        }
        if (!$directory || ($filter !== null && !in_array($filter, ['education.student', 'education.teacher'], true))) {
            return;
        }
        foreach ($this->directory($scope, $query, $people) as $row) {
            $type = (string) $row['type'];
            $name = (string) $row['name'];
            if ($education && $type !== 'guardian') {
                yield self::item($scope, $row, $type, $name);
            }
            if ($people && $row['person'] !== $scope->personId) {
                yield self::item($scope, $row, $type, $name, person: true);
            }
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function item(
        Scope|ParentScope $scope,
        array $row,
        string $type,
        string $title,
        string $snippet = '',
        bool $person = false,
    ): array {
        $id = (string) $row['id'];
        if ($scope instanceof ParentScope) {
            $route = match ($type) {
                'lesson' => '/parent/schedule',
                'homework' => '/parent/homework',
                default => '/parent/home',
            };
            $route .= '?' . http_build_query(['child' => $scope->studentId, 'organization' => $scope->organizationId]);
        } elseif ($scope->studentId !== null) {
            $route = match ($type) {
                'lesson' => '/student/diary/' . $id,
                'homework' => '/student/homework/' . $id,
                default => '/student/home',
            };
        } else {
            $route = match ($type) {
                'lesson' => '/lessons/' . $id,
                'homework' => '/homework/' . $id,
                'group' => '/groups/' . $id,
                'student', 'guardian' => '/students/' . $id,
                default => '/people',
            };
        }
        $subtitle = str_starts_with($scope->locale, 'ru') ? match ($type) {
            'lesson' => 'Занятие', 'homework' => 'Домашнее задание', 'group' => 'Группа',
            'student' => 'Ученик', 'guardian' => 'Родитель', default => 'Преподаватель',
        } : ucfirst($type);
        return SearchSqlHelper::item(
            entityType: $person ? 'core.person' : 'education.' . $type,
            entityId: $person ? (string) $row['person'] : $id,
            category: $person ? 'people' : 'education',
            title: $title,
            subtitle: $subtitle,
            snippet: $snippet !== '' ? $snippet : $title,
            route: $route,
            module: 'education',
            organizationId: $scope->organizationId,
            updatedAt: isset($row['updatedAt']) ? (string) $row['updatedAt'] : null,
            score: (float) $row['score'],
        );
    }

    /** @return \Generator<int, array<string, mixed>> */
    private function directory(Scope|ParentScope $scope, SearchQuery $query, bool $people): \Generator
    {
        $params = [':org' => $scope->organizationId];
        $parts = [];
        if ($scope->studentId === null) {
            $students = PostgresEducationStore::where('s');
            $teachers = 't.organization_id=CAST(:org AS uuid)';
        } else {
            $students = 's.organization_id=CAST(:org AS uuid) AND s.id=CAST(:student AS uuid)';
            $teachers = 't.organization_id=CAST(:org AS uuid) AND EXISTS (
                SELECT 1 FROM education.group_students gs
                JOIN education.groups g ON g.id=gs.group_id AND g.organization_id=gs.organization_id
                WHERE gs.organization_id=t.organization_id AND gs.student_id=CAST(:student AS uuid)
                  AND g.archived_at IS NULL AND education.can_teach_group(g.organization_id,t.account_id,g.id))';
            $params[':student'] = $scope->studentId;
        }
        if ($query->entityType !== 'education.teacher') {
            if ($scope->studentId === null) {
                $params[':actor'] = $scope->accountId;
            }
            $parts[] = "SELECT s.id::text, s.person_id::text AS person, s.created_at::text AS \"updatedAt\",
                               'student' AS type, s.person_id::text AS subject
                        FROM education.students s WHERE {$students}";
            if ($people && $scope->studentId === null) {
                $parts[] = "SELECT s.id::text, sg.guardian_person_id::text, sg.created_at::text,
                                   'guardian', s.person_id::text
                            FROM education.students s
                            JOIN education.student_guardians sg ON sg.student_id=s.id AND sg.organization_id=s.organization_id
                            JOIN education.parent_accounts pa ON pa.organization_id=sg.organization_id
                              AND pa.guardian_person_id=sg.guardian_person_id AND pa.revoked_at IS NULL
                            WHERE {$students} AND sg.status='confirmed'";
            }
        }
        if ($query->entityType !== 'education.student') {
            $parts[] = "SELECT t.id::text, t.person_id::text AS person, t.created_at::text AS \"updatedAt\",
                               'teacher' AS type, t.person_id::text AS subject
                        FROM education.teachers t WHERE {$teachers}";
        }
        $rows = $this->db->createCommand(implode(' UNION ALL ', $parts), $params)->query();
        $batch = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 100) {
                yield from $this->matchNames($scope, $query, $batch);
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield from $this->matchNames($scope, $query, $batch);
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return \Generator<int, array<string, mixed>>
     */
    private function matchNames(Scope|ParentScope $scope, SearchQuery $query, array $rows): \Generator
    {
        $students = $others = [];
        foreach ($rows as $row) {
            if ($row['type'] !== 'teacher') {
                $students[(string) $row['id']] = (string) $row['subject'];
            }
            if ($row['type'] !== 'student') {
                $others[] = (string) $row['person'];
            }
        }
        $visible = $this->access->visibleStudents($students, $scope->organizationId);
        $names = $this->access->memberNames($others, $scope->organizationId);
        $candidates = [];
        foreach ($rows as $index => $row) {
            $id = (string) $row['id'];
            $person = (string) $row['person'];
            $type = (string) $row['type'];
            $name = $type === 'student' ? ($visible[$id]['name'] ?? '') : ($names[$person] ?? '');
            if (trim($name) === '' || ($type !== 'teacher' && !isset($visible[$id]))
                || !$this->rows->allowed($scope, $type === 'teacher' ? 'teacher' : 'student', $id)
                || ($type === 'guardian' && !$this->access->resourceAllowed($person, 'family', $id))) {
                continue;
            }
            $candidates[] = ['idx' => $index, 'name' => $name];
        }
        if ($candidates === []) {
            return;
        }
        $match = SearchSqlHelper::matchExpr('name');
        $score = SearchSqlHelper::scoreExpr('name');
        $matches = $this->db->createCommand(
            "SELECT idx, name, {$score} AS score FROM jsonb_to_recordset(CAST(:rows AS jsonb)) AS c(idx int, name text)
             WHERE {$match}",
            [':rows' => json_encode($candidates, JSON_THROW_ON_ERROR), ':q' => $query->query, ':likeQ' => $query->likePattern],
        )->queryAll();
        foreach ($matches as $record) {
            yield [...$rows[(int) $record['idx']], 'name' => (string) $record['name'], 'score' => (float) $record['score']];
        }
    }
}
