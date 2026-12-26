<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use DateTimeInterface;
use DateTimeZone;

/**
 * Teacher and student-facing student pages: card, attendance, results, progress, home, schedule and lessons.
 */
final readonly class EducationStudentService
{
    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private ClockInterface $clock,
        private PermissionService $permissions,
        private ?HomeworkService $homework = null,
        private ?StudentFamily $families = null,
        private ?AchievementService $achievements = null,
    ) {}

    /**
     * Applies the student-card authorization and returns the base record.
     *
     * @return array<string,mixed>
     */
    public function assertStudent(Scope $scope, string $id): array
    {
        $this->access->assertResource($scope, 'student', $id);
        $student = $this->store->student($scope, $id) ?? throw new EducationError(404, 'not_found');
        $personId = (string) $student['personId'];
        if (!$this->access->member($personId, $scope->organizationId)) {
            throw new EducationError(404, 'not_found');
        }
        if ($this->access->personName($personId) === null) {
            throw new EducationError(404, 'not_found');
        }
        return $student;
    }

    /** @return array<string,mixed> */
    public function student(Scope $scope, string $id): array
    {
        $student = $this->assertStudent($scope, $id);
        $personId = (string) $student['personId'];
        return [
            ...$student,
            'name' => $this->access->personName($personId),
            'groups' => array_values(array_filter($this->store->studentGroups($scope, $id), fn(array $group): bool =>
                $this->access->resourceAllowed($scope->personId, 'group', $group['id']))),
            'account' => $this->store->studentAccount($scope, $id),
            'guardians' => $this->families?->guardians($scope, $id) ?? [],
        ];
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function studentAttendance(Scope $scope, string $id, array $query, int $offset): array
    {
        $this->assertStudent($scope, $id);
        [$from, $to] = Input::range((string) ($query['from'] ?? null), (string) ($query['to'] ?? null), $scope->timezone);
        $items = $this->store->studentAttendance($scope, $id, $from, $to, $offset);
        $page = EducationPage::page($items, $offset);
        $page['items'] = $this->visibleLessons($scope, array_slice($items, 0, 50), 'lessonId');
        $page['from'] = (string) $query['from'];
        $page['to'] = (string) $query['to'];
        return $page;
    }

    /** @return array<string,mixed> */
    public function studentResults(Scope $scope, string $id, int $offset): array
    {
        $this->assertStudent($scope, $id);
        $items = $this->store->studentResults($scope, $id, $offset);
        $page = EducationPage::page($items, $offset);
        $page['items'] = $this->visibleLessons($scope, array_slice($items, 0, 50), 'lessonId');
        return $page;
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function studentProgress(Scope $scope, string $id, array $query): array
    {
        $this->student($scope, $id);
        [$from, $to] = Input::range((string) ($query['from'] ?? null), (string) ($query['to'] ?? null), $scope->timezone);
        $progress = $this->store->studentProgress($scope, $id, $from, $to);
        $progress['from'] = (string) $query['from'];
        $progress['to'] = (string) $query['to'];
        if ($this->homework !== null) {
            $progress['homework'] = $this->homework->read('teacher_summary', $scope, ['studentId' => $id]);
        }
        return $progress;
    }

    /** @return array<string,mixed> */
    public function studentHome(Scope $scope, bool $dashboard = false): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone));
        $schedule = $this->store->studentSchedule(
            $scope,
            $now->format(DateTimeInterface::ATOM),
            $now->modify('+31 days')->format(DateTimeInterface::ATOM),
            upcomingOnly: true,
        );
        $results = $this->store->studentLessons($scope, 0, withResultsOnly: true);
        $canUseActivities = $this->permissionsAllowed($scope, 'education.activities.use');
        $home = [
            'nextLesson' => $schedule[0] ?? null,
            'groups' => $this->store->studentGroupList($scope),
            'recentResults' => array_slice($results, 0, 3),
            'activities' => $canUseActivities ? array_map(
                static fn(array $row): array => EducationPage::jsonFields($row, ['config', 'metrics']),
                $this->store->activityCatalog($scope->organizationId),
            ) : [],
            'pendingAttempts' => $canUseActivities ? array_slice($this->store->studentAttempts($scope, 0, runningOnly: true), 0, 5) : [],
            'bestTyping' => $canUseActivities ? $this->store->bestTyping($scope) : null,
        ];
        if (!$dashboard) {
            return [...$home, 'homework' => $this->homework?->read('student_summary', $scope)];
        }
        $assignments = $canUseActivities ? array_filter(
            $this->store->studentAssignments($scope),
            static fn(array $row): bool => ($row['activityCode'] ?? null) === 'platform-assessment'
                && ($row['origin'] ?? null) === 'learning'
                && (!is_string($row['dueAt'] ?? null) || new DateTimeImmutable((string) $row['dueAt']) >= $now),
        ) : [];
        usort($assignments, static fn(array $a, array $b): int =>
            strcmp((string) ($a['dueAt'] ?? '~'), (string) ($b['dueAt'] ?? '~')));

        return [
            ...$home,
            'upcomingLessons' => array_slice($schedule, 0, 5),
            'assessments' => array_map(EducationPage::activityAssignmentPayload(...), array_slice($assignments, 0, 5)),
            'homeworkOverview' => $this->homework?->studentDashboard($scope),
            'recentActivityResults' => $canUseActivities ? array_slice($this->store->studentAttempts($scope, 0, publishedOnly: true), 0, 5) : [],
            'recentAchievements' => $canUseActivities ? ($this->achievements?->recentForStudent(
                $scope,
                fn(string $type, string $id): bool => $this->access->resourceAllowed($scope->personId, $type, $id),
            ) ?? []) : [],
        ];
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function studentSchedule(Scope $scope, array $query): array
    {
        [$from, $to] = Input::range((string) ($query['from'] ?? null), (string) ($query['to'] ?? null), $scope->timezone);
        return [
            'from' => (string) $query['from'],
            'to' => (string) $query['to'],
            'items' => $this->visibleLessons($scope, array_slice($this->store->studentSchedule($scope, $from, $to), 0, 100)),
        ];
    }

    /** @return array<string,mixed> */
    public function studentLessons(Scope $scope, int $offset): array
    {
        $items = $this->store->studentLessons($scope, $offset);
        $page = EducationPage::page($items, $offset);
        $page['items'] = $this->visibleLessons($scope, array_slice($items, 0, 50));
        return $page;
    }

    /** @return array<string,mixed> */
    public function studentLesson(Scope $scope, string $id): array
    {
        $lesson = $this->store->studentLesson($scope, $id) ?? throw new EducationError(404, 'not_found');
        if (!$this->access->resourceAllowed($scope->personId, 'lesson', $id)) {
            throw new EducationError(403, 'processing_restricted');
        }
        $this->access->assertResource($scope, 'group', (string) $lesson['groupId']);
        $materials = array_values(array_filter(
            $this->store->studentMaterials($scope, $id),
            fn(array $material): bool => $this->access->resourceAllowed($scope->personId, 'file', $material['id']),
        ));
        return [...$lesson, 'materials' => $materials];
    }

    /**
     * @param list<array<string,mixed>> $lessons
     * @return list<array<string,mixed>>
     */
    private function visibleLessons(Scope $scope, array $lessons, string $lessonKey = 'id'): array
    {
        return array_values(array_filter($lessons, fn(array $lesson): bool =>
            $this->access->resourceAllowed($scope->personId, 'lesson', (string) $lesson[$lessonKey])
            && $this->access->resourceAllowed($scope->personId, 'group', (string) $lesson['groupId'])));
    }

    private function permissionsAllowed(Scope $scope, string $permission): bool
    {
        return $this->permissions->hasPermission($scope->accountId, $permission);
    }
}
