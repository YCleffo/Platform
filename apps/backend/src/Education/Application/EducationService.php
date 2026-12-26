<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityPayload;
use App\Activity\Application\ActivityPluginRegistry;
use App\Core\Time\Application\ClockInterface;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Notifications\Application\NotificationsService;
use DateTimeZone;
use Psr\Http\Message\UploadedFileInterface;

/**
 * Application boundary for Education: validates the operation envelope and routes to cohesive services.
 */
final readonly class EducationService
{
    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private ClockInterface $clock,
        private FileStore $files,
        private Mutation $mutations,
        private PermissionService $permissions,
        private OrganizationRepository $organizations,
        private ?CurriculumStore $curriculum = null,
        private ?HomeworkService $homework = null,
        private ?StudentFamily $families = null,
        private ?ActivityEngineService $activityEngine = null,
        private ?AchievementService $achievements = null,
        private ?ActivityResultView $activityView = null,
        private ?ActivityPluginRegistry $pluginRegistry = null,
        private ?NotificationsService $notificationEngine = null,
        private ?EducationLessonService $lessonService = null,
        private ?EducationRosterService $rosterService = null,
        private ?EducationStudentService $studentService = null,
        private ?EducationActivityService $activityService = null,
        private ?EducationFileService $fileService = null,
    ) {}

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>|null
     */
    public function read(string $operation, Scope $scope, array $query, ?string $id = null, ?AuthenticatedIdentity $identity = null): ?array
    {
        if (str_starts_with($operation, 'student_') && !in_array($operation, ['student_attendance', 'student_results', 'student_progress'], true)) {
            $this->activities()->assertActivityStudent($scope);
        }
        $offset = Input::page($query['offset'] ?? null);
        $now = $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone));
        $result = match ($operation) {
            'header' => $this->roster()->header($scope, $now, match ($query['includeUnread'] ?? '1') {
                '0' => false,
                '1' => true,
                default => throw new EducationError(422, 'invalid_input'),
            }),
            'profile' => $this->roster()->header($scope, $now),
            'groups' => $this->roster()->groups($scope, $offset, $query),
            'group' => $this->lessons()->group($scope, Input::uuid($id)),
            'group_links' => $this->roster()->groupLinks($scope, Input::uuid($id), $offset),
            'group_scheduled_lessons' => $this->lessons()->groupScheduledLessons($scope, Input::uuid($id), $offset),
            'group_attendance' => $this->lessons()->groupAttendance($scope, Input::uuid($id), $query, $offset),
            'group_students' => $this->lessons()->groupStudents($scope, Input::uuid($id), $offset, $query),
            'students' => $this->roster()->studentsPage($scope, $offset, $query),
            'candidates' => $this->roster()->candidatesPage($scope, $offset),
            'schedule' => $this->lessons()->schedule($scope, $query),
            'timeline' => $this->lessons()->timeline($scope, Input::date($query['date'] ?? null)),
            'next' => $this->lessons()->nextLesson($scope, $now, false),
            'current' => $this->lessons()->nextLesson($scope, $now, true),
            'lesson' => $this->lessons()->lesson($scope, Input::uuid($id)),
            'participants' => $this->lessons()->participants($scope, Input::uuid($id)),
            'lesson_results' => $this->lessons()->lessonResults($scope, Input::uuid($id)),
            'materials' => $this->lessons()->materials($scope, Input::uuid($id), $offset),
            'files' => $this->fileService()->files($scope, $offset),
            'attention' => $this->lessons()->attention($scope, $now),
            'group_journal' => $this->lessons()->journal($scope, Input::uuid($id), $query),
            'student' => $this->students()->student($scope, Input::uuid($id)),
            'student_attendance' => $this->students()->studentAttendance($scope, Input::uuid($id), $query, $offset),
            'student_results' => $this->students()->studentResults($scope, Input::uuid($id), $offset),
            'student_progress' => $this->students()->studentProgress($scope, Input::uuid($id), $query),
            'activity_assignments' => $this->activities()->assignments(
                $scope,
                $offset,
                isset($query['groupId']) ? Input::uuid($query['groupId']) : null,
            ),
            'group_activity_results' => $this->activities()->groupActivityResults($scope, Input::uuid($id), $query, $offset),
            'student_home' => $this->students()->studentHome($scope),
            'student_dashboard' => $this->students()->studentHome($scope, dashboard: true),
            'student_schedule' => $this->students()->studentSchedule($scope, $query),
            'student_lessons' => $this->students()->studentLessons($scope, $offset),
            'student_lesson' => $this->students()->studentLesson($scope, Input::uuid($id)),
            'activity_catalog', 'student_activity_catalog' => $this->activities()->catalog($scope),
            'student_activity_config' => $this->activities()->studentActivityConfig($scope, (string) $id, $identity),
            'student_attempt' => $this->activities()->attemptView($scope, Input::uuid($id), $identity),
            'student_achievements' => $this->activities()->studentAchievements($scope),
            'student_activity_progress' => $this->activities()->studentActivityProgress($scope, $query),
            'group_activity_progress' => $this->activities()->groupActivityProgress($scope, Input::uuid($id), $query),
            'student_attempt_history' => $this->activities()->attemptHistory($scope, $offset),
            'student_typing_history' => $this->activities()->typingHistory($scope, $offset),
            default => throw new EducationError(404, 'not_found'),
        };
        return $result === null ? null : ActivityPayload::assoc($result);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function write(string $operation, Scope $scope, array $input, ?string $id = null, ?string $studentId = null, ?AuthenticatedIdentity $identity = null): array
    {
        if (str_starts_with($operation, 'student_')) {
            $this->activities()->assertActivityStudent($scope);
        }
        if ($operation === 'delete_file') {
            Input::only($input, []);
            return $this->fileService()->deleteFile($scope, Input::uuid($id));
        }
        if ($operation === 'enroll_student' && isset($input['studentId'])) {
            $this->students()->assertStudent($scope, Input::uuid($input['studentId']));
        }
        if ($this->curriculum !== null) {
            $originalScope = $scope;
            $scope = match ($operation) {
                'create_lesson', 'enroll_student' => $this->curriculum->delegatedScope($scope, 'group', Input::uuid($input['groupId'] ?? null)),
                'update_group', 'archive_group', 'remove_group_student', 'transfer_student' => $this->curriculum->delegatedScope($scope, 'group', Input::uuid($id)),
                'update_lesson', 'complete_lesson', 'cancel_lesson', 'mark_attendance', 'save_lesson_report', 'save_lesson_result' => $this->curriculum->delegatedScope($scope, 'lesson', Input::uuid($id)),
                'invite_student', 'revoke_student_account' => $this->curriculum->delegatedScope($scope, 'student', Input::uuid($id)),
                'activities_assign' => isset($input['groupId'])
                    ? $this->curriculum->delegatedScope($scope, 'group', Input::uuid($input['groupId']))
                    : (isset($input['studentId']) ? $this->curriculum->delegatedScope($scope, 'student', Input::uuid($input['studentId'])) : $scope),
                default => $scope,
            };
            if ($operation === 'update_lesson' || $operation === 'transfer_student') {
                $target = $this->curriculum->delegatedScope($originalScope, 'group', Input::uuid($input['groupId'] ?? null));
                if ($target->accountId !== $scope->accountId) {
                    throw new EducationError(409, 'group_owner_mismatch');
                }
            }
            if ($operation === 'activities_assign' && isset($input['groupId'], $input['studentId'])) {
                $studentScope = $this->curriculum->delegatedScope($originalScope, 'student', Input::uuid($input['studentId']));
                if ($studentScope->accountId !== $scope->accountId) {
                    throw new EducationError(409, 'group_owner_mismatch');
                }
            }
        }
        $linkGroup = $operation === 'link_group';
        return $this->mutations->run($scope, $operation, fn(): array => ActivityPayload::assoc(match ($operation) {
            'create_group' => $this->roster()->createGroup($scope, $input),
            'update_group' => $this->roster()->updateGroup($scope, Input::uuid($id), $input),
            'archive_group' => $this->roster()->archiveGroup($scope, Input::uuid($id)),
            'link_group', 'unlink_group' => $this->roster()->setGroupLink(
                $scope,
                Input::uuid($id),
                Input::uuid($studentId),
                $input,
                $linkGroup,
            ),
            'enroll_student' => $this->roster()->enrollStudent($scope, $input),
            'remove_group_student' => $this->roster()->removeGroupStudent($scope, Input::uuid($id), Input::uuid($studentId)),
            'transfer_student' => $this->roster()->transferStudent($scope, Input::uuid($id), Input::uuid($studentId), $input),
            'create_lesson' => $this->lessons()->createLesson($scope, $input),
            'update_lesson' => $this->lessons()->updateLesson($scope, Input::uuid($id), $input),
            'complete_lesson' => $this->lessons()->completeLesson($scope, Input::uuid($id)),
            'cancel_lesson' => $this->lessons()->cancelLesson($scope, Input::uuid($id)),
            'save_lesson_report' => $this->lessons()->saveLessonReport($scope, Input::uuid($id), $input),
            'save_lesson_result' => $this->lessons()->saveLessonResult($scope, Input::uuid($id), Input::uuid($studentId), $input),
            'invite_student' => $this->roster()->inviteStudent($scope, Input::uuid($id)),
            'revoke_student_account' => $this->roster()->revokeStudentAccount($scope, Input::uuid($id)),
            'activities_assign' => $this->activities()->assignActivity($scope, (string) $id, $input, $identity),
            'student_start_attempt' => $this->activities()->startAttempt($scope, (string) $id, $input, false, $identity),
            'student_finish_attempt' => $this->activities()->finishAttempt($scope, Input::uuid($id), $input, $identity),
            'student_save_attempt_state' => $this->activities()->saveAttemptState($scope, Input::uuid($id), $input, $identity),
            'revoke_activity_attempt' => $this->activities()->revokeActivityAttempt($scope, Input::uuid($id), $input, $identity),
            'move_note' => $this->lessons()->moveNote($scope, Input::uuid($id), $input),
            'create_event' => $this->lessons()->createEvent($scope, $input),
            'mark_attendance' => $this->lessons()->attendance($scope, Input::uuid($id), Input::uuid($studentId), $input),
            'save_profile' => $this->roster()->profile($scope, $input),
            default => throw new EducationError(404, 'not_found'),
        }));
    }

    /** @return array<string,mixed> */
    public function upload(Scope $scope, UploadedFileInterface $upload, ?string $lessonId, bool $avatar): array
    {
        return $this->fileService()->upload($scope, $upload, $lessonId, $avatar);
    }

    public function assertFileUpload(Scope $scope, ?string $lessonId, bool $avatar): void
    {
        $this->fileService()->assertFileUpload($scope, $lessonId, $avatar);
    }

    public function uploadStored(Scope $scope, StoredFile $file, ?string $lessonId, bool $avatar): array
    {
        return $this->fileService()->uploadStored($scope, $file, $lessonId, $avatar);
    }

    /** @return array{id:string,lessonId:?string,name:string,mime:string,purpose:string,sizeBytes:int|string,sha256:string,storageKey:string} */
    public function fileForDownload(Scope $scope, string $id): array
    {
        return $this->fileService()->fileForDownload($scope, $id);
    }

    /** @return array{stream:resource,name:string,mime:string,size:int,sha256:string} */
    public function download(Scope $scope, string $id): array
    {
        return $this->fileService()->download($scope, $id);
    }

    /**
     * @param array<array-key,mixed> $body
     * @return array<string,mixed>
     */
    public function activateInvite(AuthenticatedIdentity $identity, string $personId, array $body): array
    {
        return $this->roster()->activateInvite($identity, $personId, $body);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    /** Homework calls this only inside its assignment/recipient state and attempt-limit locks. */
    public function startHomeworkAttempt(Scope $scope, string $code, array $input, ?AuthenticatedIdentity $identity = null): array
    {
        return $this->activities()->startHomeworkAttempt($scope, $code, $input, $identity);
    }

    private function lessons(): EducationLessonService
    {
        return $this->lessonService ?? new EducationLessonService(
            $this->store,
            $this->access,
            $this->clock,
            $this->permissions,
            $this->curriculum,
            $this->homework,
        );
    }

    private function roster(): EducationRosterService
    {
        return $this->rosterService ?? new EducationRosterService(
            $this->store,
            $this->access,
            $this->clock,
            $this->mutations,
            $this->organizations,
            $this->lessons(),
            $this->students(),
            $this->notificationEngine,
        );
    }

    private function students(): EducationStudentService
    {
        return $this->studentService ?? new EducationStudentService(
            $this->store,
            $this->access,
            $this->clock,
            $this->permissions,
            $this->homework,
            $this->families,
            $this->achievements,
        );
    }

    private function activities(): EducationActivityService
    {
        return $this->activityService ?? new EducationActivityService(
            $this->store,
            $this->access,
            $this->clock,
            $this->mutations,
            $this->permissions,
            $this->lessons(),
            $this->activityEngine,
            $this->achievements,
            $this->activityView,
            $this->pluginRegistry,
        );
    }

    private function fileService(): EducationFileService
    {
        return $this->fileService ?? new EducationFileService(
            $this->store,
            $this->access,
            $this->files,
            $this->mutations,
            $this->lessons(),
        );
    }
}
