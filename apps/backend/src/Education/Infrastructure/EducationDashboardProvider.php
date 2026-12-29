<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityOverview;
use App\Activity\Application\ActivityPluginAvailability;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\EducationService;
use App\Education\Application\ParentReadService;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Shared\Application\HttpError;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class EducationDashboardProvider implements DashboardProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private EducationAccess $access,
        private EducationService $education,
        private WorkspaceEducationRoles $roles,
        private WorkspaceEducationRows $rows,
        private ParentReadService $family,
        private ActivityOverview $activities,
        private ActivityPluginAvailability $activityPlugins,
    ) {}

    public function code(): string
    {
        return 'education';
    }

    public function moduleCode(): ?string
    {
        return 'education';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        $roles = $context->educationRoles;
        return $context->isModuleEnabled('education') && $context->hasPermission('education.access')
            && ($roles['teacher'] || $roles['student'] || $roles['parent']);
    }

    public function provide(DashboardContext $context): array
    {
        try {
            if ($context->studentView) {
                $student = $this->access->studentScope($context->identity, $context->organizationId, 'education.student.use');
                $home = $this->education->read('student_dashboard', $student, []) ?? [];
                return ['widgets' => [[
                    'id' => 'education.student', 'module' => 'education', 'title' => $context->label('workspace.section.education.schedule.subtitle'), 'data' => $home,
                ]]];
            }
            if ($context->studentId !== null) {
                $child = $this->access->parentScope($context->identity, $context->organizationId, $context->studentId);
                return $this->overview($context, null, null, [$child]);
            }
            $scopes = $this->roles->scopes($context->identity, $context->organizationId);
            return $this->overview($context, $scopes['teacher'], $scopes['student'], $scopes['parents']);
        } catch (EducationError $error) {
            throw new HttpError($error->status, $error->reason);
        }
    }

    /**
     * @param list<ParentScope> $parents
     * @return array{summary: array<string, int>, widgets: list<array<string, mixed>>, quickActions: list<array<string, mixed>>}
     */
    private function overview(DashboardContext $context, ?Scope $teacher, ?Scope $student, array $parents): array
    {
        $deadlines = $pendingReviews = $pendingManualGrading = $upcomingLessons = $currentGroups = [];
        $upcomingAssessments = $activityResults = $quickActions = [];

        if ($teacher !== null) {
            $quickActions[] = ['key' => 'education.schedule', 'label' => $context->label('workspace.section.education.schedule.title'), 'route' => '/calendar', 'module' => 'education'];
            if ($context->hasPermission('education.schedule.manage')) {
                $quickActions[] = ['key' => 'education.lesson.create', 'label' => $context->label('workspace.dashboard.new_lesson'), 'route' => '/lessons/new', 'module' => 'education'];
            }
            if ($context->hasPermission('education.people.manage')) {
                $quickActions[] = ['key' => 'education.group.create', 'label' => $context->label('workspace.dashboard.new_group'), 'route' => '/groups/new', 'module' => 'education'];
                foreach ($this->rows->groups($teacher) as $group) {
                    $group['studentCount'] = $this->studentCount($teacher, (string) $group['id']);
                    $currentGroups[] = $group;
                    if (count($currentGroups) === 8) {
                        break;
                    }
                }
            }
            if ($context->hasPermission('education.homework.manage')) {
                $quickActions[] = ['key' => 'education.homework.create', 'label' => $context->label('workspace.dashboard.new_homework'), 'route' => '/homework/new', 'module' => 'education'];
                if ($context->hasPermission('education.homework.review')) {
                    $pendingReviews = $this->pendingReviews($teacher);
                }
            }
            if ($context->isModuleEnabled('activity') && $context->hasPermission('activity.use')) {
                if ($this->activityPlugins->isEnabled($context->organizationId, 'platform-assessment')) {
                    $quickActions[] = ['key' => 'education.assessments', 'label' => $context->label('workspace.dashboard.assessments'), 'route' => '/assessments', 'module' => 'education'];
                }
                if ($context->hasPermission('activity.review') && $context->hasPermission('education.activities.manage')) {
                    foreach ($this->activities->pending($context->identity, $context->organizationId) as $attempt) {
                        $participant = (string) $attempt['participantPersonId'];
                        $attemptId = (string) $attempt['attemptId'];
                        if (!$this->rows->allowed($teacher, 'attempt', $attemptId)
                            || !$this->access->resourceAllowed($participant, 'attempt', $attemptId)
                            || !$this->access->member($participant, $context->organizationId)) {
                            continue;
                        }
                        $pendingManualGrading[] = $attempt;
                        if (count($pendingManualGrading) === 10) {
                            break;
                        }
                    }
                }
            }
            if ($context->hasPermission('chat.use') && $context->isModuleEnabled('chat')) {
                $quickActions[] = ['key' => 'education.messages', 'label' => $context->label('workspace.dashboard.messages'), 'route' => '/messages', 'module' => 'education'];
            }
        }
        if ($student !== null) {
            $quickActions[] = ['key' => 'education.student.homework', 'label' => $context->label('workspace.dashboard.my_homework'), 'route' => '/student/homework', 'module' => 'education'];
        }
        if ($parents !== []) {
            $route = '/parent/home';
            if ($context->studentId !== null) {
                $route .= '?' . http_build_query(['child' => $context->studentId, 'organization' => $context->organizationId]);
            }
            $quickActions[] = ['key' => 'education.parent.children', 'label' => $context->label('workspace.dashboard.children'), 'route' => $route, 'module' => 'education'];
        }

        foreach (array_filter([$teacher, $student, ...$parents]) as $scope) {
            $count = 0;
            foreach ($this->rows->lessons($scope) as $lesson) {
                $upcomingLessons[(string) $lesson['id']] = $lesson;
                if (++$count === 5) {
                    break;
                }
            }
            if ($scope->studentId === null) {
                continue;
            }
            $count = 0;
            foreach ($this->rows->homework($scope) as $task) {
                if ($scope instanceof ParentScope) {
                    $task['studentId'] = $scope->studentId;
                }
                $deadlines[] = $task;
                if (++$count === 10) {
                    break;
                }
            }
            if ($scope instanceof ParentScope) {
                [$assessments, $results] = $this->family->activityOverview($scope);
                foreach ($assessments as $assessment) {
                    $upcomingAssessments[(string) $assessment['id']] = $assessment;
                }
                foreach ($results as $result) {
                    $result['pluginCode'] = $result['activityCode'];
                    $activityResults[] = array_intersect_key($result, array_flip([
                        'id', 'activityName', 'pluginCode', 'rawScore', 'maxScore', 'accuracy', 'passed', 'finishedAt',
                    ]));
                }
            }
        }
        $upcomingLessons = self::firstByDate($upcomingLessons, 'startsAt', 5);
        $deadlines = self::firstByDate($deadlines, 'dueAt', 10);
        $upcomingAssessments = self::firstByDate($upcomingAssessments, 'dueAt', 5);
        $activityResults = self::firstByDate($activityResults, 'finishedAt', 5, true);

        return [
            'summary' => [
                'upcomingLessons' => count($upcomingLessons),
                'currentGroups' => count($currentGroups),
                'educationDeadlines' => count($deadlines),
                'pendingReviews' => count($pendingReviews),
                'pendingManualGrading' => count($pendingManualGrading),
                'upcomingAssessments' => count($upcomingAssessments),
            ],
            'widgets' => [[
                'id' => 'education.overview',
                'module' => 'education',
                'title' => $context->label('workspace.section.education.schedule.subtitle'),
                'data' => [
                    'upcomingLessons' => $upcomingLessons,
                    'currentGroups' => $currentGroups,
                    'deadlines' => $deadlines,
                    'pendingReviews' => $pendingReviews,
                    'pendingManualGrading' => $pendingManualGrading,
                    'upcomingAssessments' => $upcomingAssessments,
                    'activityResults' => $activityResults,
                ],
            ]],
            'quickActions' => $quickActions,
        ];
    }

    private function studentCount(Scope $scope, string $groupId): int
    {
        $rows = $this->db->createCommand(
            'SELECT s.id::text, s.person_id::text FROM education.group_students gs
             JOIN education.students s ON s.id=gs.student_id AND s.organization_id=gs.organization_id
             WHERE gs.organization_id=CAST(:org AS uuid) AND gs.group_id=CAST(:group AS uuid)',
            [':org' => $scope->organizationId, ':group' => $groupId],
        )->queryAll();
        $students = [];
        foreach ($rows as $row) {
            $id = (string) $row['id'];
            if ($this->rows->allowed($scope, 'student', $id)) {
                $students[$id] = (string) $row['person_id'];
            }
        }
        return count($this->access->visibleStudents($students, $scope->organizationId));
    }

    /** @return list<array<string, mixed>> */
    private function pendingReviews(Scope $scope): array
    {
        $teacher = PostgresHomeworkStore::TEACHER;
        $rows = $this->db->createCommand(
            "SELECT s.id::text AS \"submissionId\", h.id::text AS \"assignmentId\", h.title AS \"assignmentTitle\",
                    s.state, s.updated_at::text AS \"updatedAt\", r.student_id::text AS \"studentId\", r.person_id::text AS \"personId\"
             FROM education.homework_submissions s
             JOIN education.homework_recipients r ON r.id=s.recipient_id AND r.organization_id=s.organization_id
             JOIN education.homework_assignments h ON h.id=r.assignment_id AND h.organization_id=r.organization_id
             WHERE s.organization_id=CAST(:org AS uuid) AND {$teacher}
               AND s.state IN ('SUBMITTED','RESUBMITTED') AND h.deleted_at IS NULL AND h.archived_at IS NULL
             ORDER BY s.updated_at, s.id",
            [':org' => $scope->organizationId, ':actor' => $scope->accountId],
        )->query();
        $items = [];
        /** @var array<string, mixed> $row */
        foreach ($this->access->visibleHomeworkRecipients($scope, $rows) as $row) {
            unset($row['studentId'], $row['personId'], $row['name']);
            $items[] = $row;
            if (count($items) === 10) {
                break;
            }
        }
        return $items;
    }

    /**
     * @param array<array-key, array<string, mixed>> $rows
     * @return list<array<string, mixed>>
     */
    private static function firstByDate(array $rows, string $key, int $limit, bool $descending = false): array
    {
        usort($rows, static function (array $a, array $b) use ($key, $descending): int {
            if (!isset($a[$key]) || !isset($b[$key])) {
                return isset($b[$key]) <=> isset($a[$key]);
            }
            $order = strtotime((string) $a[$key]) <=> strtotime((string) $b[$key]);
            return $descending ? -$order : $order;
        });
        return array_slice($rows, 0, $limit);
    }
}
