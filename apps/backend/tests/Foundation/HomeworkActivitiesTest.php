<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityAuthoringService;
use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Education\Application\CurriculumService;
use App\Education\Application\HomeworkActivityService;
use App\Education\Application\HomeworkService;
use App\Education\Application\Scope;
use App\Shared\Application\HttpError;
use App\Tests\Support\OpenApiResponse;
use App\Workspace\Application\WorkspaceTrashService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HomeworkFixture.php';
require_once __DIR__ . '/ObservedTyping.php';

final class HomeworkActivitiesTest extends HomeworkFixture
{
    use ObservedTyping;

    public function testPublicationCreatesAndLinksAllRecipientAssignmentsInOneStatement(): void
    {
        for ($i = 2; $i < 30; ++$i) {
            $this->student('Student ' . $i, $this->teacher, $this->group['id']);
        }
        $this->db->createCommand('CREATE TEMP TABLE assignment_batches (size integer) ON COMMIT DROP')->execute();
        $this->db->createCommand(<<<'SQL'
            CREATE FUNCTION pg_temp.count_assignment_batch() RETURNS trigger LANGUAGE plpgsql AS $$
            BEGIN
                INSERT INTO assignment_batches SELECT count(*) FROM inserted;
                RETURN NULL;
            END
            $$
            SQL)->execute();
        $this->db->createCommand('CREATE TRIGGER count_assignment_batch AFTER INSERT ON activity.assignments
            REFERENCING NEW TABLE AS inserted FOR EACH STATEMENT EXECUTE FUNCTION pg_temp.count_assignment_batch()')->execute();
        $assignment = $this->typing();
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT a.id, a.version_id, a.target_id, r.student_id, a.activity_id
            FROM education.homework_recipients r
            JOIN activity.assignments a ON a.id=r.activity_assignment_id AND a.organization_id=r.organization_id
              AND a.target_type='student' AND a.status='ACTIVE' AND a.allow_late
            JOIN education.homework_assignments h ON h.id=r.assignment_id AND h.due_at=a.due_at
            WHERE r.assignment_id=:id AND a.config_override->>'language'='en'
            SQL, [':id' => $assignment['id']])->queryAll();
        self::assertCount(30, $rows);
        self::assertCount(30, array_unique(array_column($rows, 'id')));
        self::assertCount(1, array_unique(array_column($rows, 'version_id')));
        self::assertSame(array_column($rows, 'student_id'), array_column($rows, 'target_id'));
        self::assertSame([30], $this->db->createCommand('SELECT size FROM assignment_batches')->queryColumn());
    }

    public function testBatchRejectsAnUnreachableStudentBeforeAnyAssignmentIsCreated(): void
    {
        $other = $this->education->write('create_group', $this->colleague, ['name' => 'Other teacher']);
        $student = $this->student('Not in class', $this->colleague, $other['id']);
        $activity = $this->container->get(ActivityEngineService::class)
            ->bootstrapTypingActivity($this->teacher->identity(), $this->teacher->organizationId);
        $authoring = $this->container->get(ActivityAuthoringService::class);
        try {
            $authoring->assignHomeworkRecipients(
                $this->teacher->identity(),
                $this->teacher->organizationId,
                $activity['id'],
                [$this->learner['id'], $student['id']],
                null,
                [],
                'platform-typing',
            );
            self::fail('An inaccessible student must reject the entire assignment batch.');
        } catch (HttpError $error) {
            self::assertSame([403, 'assignment_target_forbidden'], [$error->status, $error->reason]);
        }
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.assignments WHERE activity_id=:id',
            [':id' => $activity['id']],
        )->queryScalar());
    }

    public function testFirstPolicyCanUseTheFirstAttemptThatMeetsTheAssignedTarget(): void
    {
        $assignment = $this->typing(['dueAt' => null,'attemptPolicy' => 'first',
            'activityConfig' => ['timeLimitSeconds' => 15,'language' => 'en','minAccuracy' => 95]]);
        $start = $this->activities->start($this->learner['scope'], $assignment['id']);
        $failed = $this->education->write(
            'student_finish_attempt',
            $this->learner['scope'],
            ['typed' => str_repeat('!', 20),'elapsedSeconds' => 15],
            $start['attempt']['id'],
        );
        self::assertFalse($failed['passed']);
        $preview = $this->detail($assignment['id'])['submission'];
        self::assertSame($start['attempt']['id'], $preview['activityResult']['attemptId'] ?? null);
        self::assertFalse($preview['activityResult']['passed']);
        $this->rejection(422, fn() => $this->submit($assignment['id']));
        $passed = $this->finish($assignment['id'], $this->learner['scope'], 25);
        $reattached = $this->activities->attach($this->learner['scope'], $assignment['id'], $start['attempt']['id']);
        self::assertSame($passed, $reattached['submission']['activityResult']['attemptId']);
        $submitted = $this->submit($assignment['id']);
        self::assertSame($passed, $submitted['submission']['currentVersion']['activityAttemptId']);
    }

    public function testRussianTypingAttachmentAndSubmissionExposeThePublishedResultThroughThePublicKey(): void
    {
        $assignment = $this->typing([
            'attemptPolicy' => 'best', 'dueAt' => null,
            'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'ru'],
        ]);
        $scope = $this->learner['scope'];
        $started = $this->activities->start($scope, $assignment['id']);
        $attempt = $started['attempt']['id'];
        $this->education->write('student_finish_attempt', $scope, [
            'typed' => mb_substr($started['exercise']['text'], 0, 35, 'UTF-8'),
            'elapsedSeconds' => 15,
        ], $attempt);
        $attached = $this->activities->attach($scope, $assignment['id'], $attempt);
        $submission = $attached['submission'];
        self::assertSame($attempt, $submission['activityResult']['attemptId'] ?? null);
        self::assertTrue($submission['activityResult']['resultsPublished']);
        self::assertTrue($submission['activityResult']['passed']);
        self::assertFalse($submission['activityResult']['speedMeasured']);
        self::assertSame(35, $submission['activityResult']['keystrokes']);
        self::assertNull($this->detail($assignment['id'], $this->peer['scope'])['submission']['activityResult']);
        $input = ['version' => $submission['version'], 'idempotencyKey' => $this->id()];
        $submitted = $this->homework->write('submit', $scope, $input, $assignment['id']);
        $teacher = $this->homework->read('teacher_submission_detail', $this->teacher, [], $submission['id']);
        foreach ([$attached, $this->detail($assignment['id']), $submitted, $teacher] as $detail) {
            self::assertArrayNotHasKey('selectedActivityResult', $detail['submission']);
            self::assertSame($attempt, $detail['submission']['selectedActivityAttemptId']);
            self::assertSame($submission['activityResult'], $detail['submission']['activityResult']);
        }
        $this->sameResponse($submitted, $this->homework->write('submit', $scope, $input, $assignment['id']));
        // Old snapshots held a draft selection under a private key, even when the policy chose a different attempt.
        self::assertSame(1, $this->db->createCommand(<<<'SQL'
            UPDATE education.homework_idempotency
            SET response = jsonb_set(response, '{submission}', (response->'submission') || jsonb_build_object(
                'selectedActivityAttemptId', uuidv7(), 'activityResult', NULL,
                'selectedActivityResult', jsonb_build_object('attemptId', uuidv7())))
            WHERE organization_id=CAST(:org AS uuid) AND actor_account_id=CAST(:actor AS uuid)
              AND operation='submit' AND idempotency_key=CAST(:key AS uuid)
            SQL, [':org' => $scope->organizationId, ':actor' => $scope->actor(), ':key' => $input['idempotencyKey']])->execute());
        $this->sameResponse($submitted, $this->homework->write('submit', $scope, $input, $assignment['id']));
        $this->rejection(404, fn() => $this->homework->read('teacher_submission_detail', $this->outsider, [], $submission['id']));
    }

    public function testARestrictedOrUnpublishedResultIsNotDisclosedByTheSubmissionOrItsReplay(): void
    {
        $assignment = $this->typing(['dueAt' => null]);
        $scope = $this->learner['scope'];
        $attempt = $this->finish($assignment['id'], $scope);
        $draft = $this->detail($assignment['id'])['submission'];
        $input = ['version' => $draft['version'], 'idempotencyKey' => $this->id()];
        $submit = fn() => $this->homework->write('submit', $scope, $input, $assignment['id']);
        $submitted = $submit();
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacher->identity();
        $engine->publishAttemptResults($teacher, $scope->organizationId, $attempt, false);
        $hidden = function (array $detail): void {
            $work = $detail['submission'];
            self::assertNull($work['activityResult']);
            self::assertNull($work['currentVersion']['activityResult']);
            self::assertNull($work['versions'][0]['activityResult']);
            self::assertArrayNotHasKey('selectedActivityResult', $work);
        };
        $hidden($this->detail($assignment['id']));
        $hidden($submit());
        $engine->publishAttemptResults($teacher, $scope->organizationId, $attempt);
        self::assertSame($attempt, $this->detail($assignment['id'])['submission']['activityResult']['attemptId'] ?? null);
        $this->restrict($scope, 'education.attempt', $attempt);
        $hidden($this->detail($assignment['id']));
        $hidden($this->homework->read('teacher_submission_detail', $this->teacher, [], $draft['id']));
        $hidden($submit());
        $this->restrict($scope, 'education.homework', $assignment['id']);
        $this->rejection(403, fn() => $this->detail($assignment['id']), 'processing_restricted');
        $this->rejection(403, $submit, 'processing_restricted');
        self::assertSame(1, $this->rowCount('homework_submission_versions', 'submission_id', $submitted['submission']['id']));
    }

    public function testReviewReplayHonoursTheCurrentAccessToTheStudent(): void
    {
        $assignment = $this->typing(['dueAt' => null]);
        $attempt = $this->finish($assignment['id'], $this->learner['scope']);
        $work = $this->submit($assignment['id'])['submission'];
        $input = ['version' => $work['version'], 'idempotencyKey' => $this->id(), 'decision' => 'accepted'];
        $review = fn() => $this->homework->write('review', $this->teacher, $input, $work['id']);
        $reviewed = $review();
        self::assertSame($attempt, $reviewed['submission']['activityResult']['attemptId']);
        $this->sameResponse($reviewed, $review());
        $this->restrict($this->teacher, 'education.student', $work['studentId']);
        $this->rejection(403, fn() => $this->homework->read('teacher_submission_detail', $this->teacher, [], $work['id']), 'processing_restricted');
        $this->rejection(403, $review, 'processing_restricted');
        self::assertSame(1, $this->rowCount('homework_reviews', 'submission_id', $work['id']));
    }

    public function testResubmissionReplayHidesTheNameOfARestrictedReviewer(): void
    {
        $id = $this->publish()['id'];
        $scope = $this->learner['scope'];
        $this->answer($id);
        $first = $this->submit($id)['submission'];
        $this->homework->write('review', $this->teacher, [
            'version' => $first['version'], 'idempotencyKey' => $this->id(), 'decision' => 'returned', 'comment' => 'Add an example.',
        ], $first['id']);
        $answer = $this->answer($id, 'A loop can print each number from 1 to 10.');
        $input = ['version' => $answer['submission']['version'], 'idempotencyKey' => $this->id()];
        $resubmit = fn() => $this->homework->write('submit', $scope, $input, $id);
        $saved = $resubmit();
        self::assertNotNull($saved['submission']['reviews'][0]['teacherName']);
        $this->sameResponse($saved, $resubmit());
        $this->restrict($this->teacher, 'education.person', $this->teacher->personId);
        self::assertNull($this->detail($id)['submission']['reviews'][0]['teacherName']);
        self::assertNull($resubmit()['submission']['reviews'][0]['teacherName']);
    }

    public static function restrictedAnswers(): iterable
    {
        foreach (['homework', 'student'] as $resource) {
            foreach (['answer', 'review', 'recipients', 'progress'] as $operation) {
                yield $resource . ' / ' . $operation => [$resource, $operation];
            }
        }
    }

    #[DataProvider('restrictedAnswers')]
    public function testTheRecipientsOwnRestrictionAppliesToTeacherReadsAndReviewReplay(string $resource, string $operation): void
    {
        $id = $this->typing(['dueAt' => null])['id'];
        $scope = $this->learner['scope'];
        $this->finish($id, $scope);
        $work = $this->submit($id)['submission'];
        $input = ['version' => $work['version'], 'idempotencyKey' => $this->id(), 'decision' => 'accepted', 'resultStatus' => 'mastered'];
        $review = fn() => $this->homework->write('review', $this->teacher, $input, $work['id']);
        self::assertSame('REVIEWED', $review()['submission']['state']);
        $this->restrict($scope, 'education.' . $resource, $resource === 'student' ? $work['studentId'] : $id);
        if ($operation === 'answer') {
            $this->rejection([403, 404], fn() => $this->homework->read('teacher_submission_detail', $this->teacher, [], $work['id']));
        } elseif ($operation === 'review') {
            $this->rejection([403, 404], $review);
        } elseif ($operation === 'recipients') {
            $page = $this->homework->read('teacher_submissions', $this->teacher, [], $id);
            self::assertSame([$this->peer['id']], array_column($page['items'], 'studentId'));
            self::assertSame(1, $page['counts']['assigned']);
            self::assertSame(0, $page['counts']['completed']);
            self::assertSame([$this->peer['id']], $this->homework->read('teacher_detail', $this->teacher, [], $id)['assignment']['studentIds']);
        } else {
            $filter = ['studentId' => $work['studentId']];
            self::assertSame(0, $this->homework->read('teacher_summary', $this->teacher, $filter)['completed']);
            self::assertSame([], $this->homework->read('teacher_list', $this->teacher, $filter)['items']);
            $visible = $this->homework->read('teacher_list', $this->teacher)['items'];
            self::assertSame([1], array_column($visible, 'assigned'));
            self::assertSame([0], array_column($visible, 'completed'));
        }
        self::assertSame(1, $this->rowCount('homework_reviews', 'submission_id', $work['id']));
        self::assertSame(1, $this->rowCount('homework_submission_versions', 'submission_id', $work['id']));
    }

    public function testRecipientPagesAndCountsApplyRestrictionsBeforeOffsetsAcrossBatches(): void
    {
        self::assertSame(129, $this->db->createCommand(<<<'SQL'
            WITH people AS (
                INSERT INTO core.persons(given_name, family_name, display_name)
                SELECT 'Student', n::text, 'Student ' || n FROM generate_series(1,129) n RETURNING id
            ), members AS (
                INSERT INTO core.organization_memberships(organization_id, person_id)
                SELECT CAST(:org AS uuid), id FROM people RETURNING organization_id, person_id
            ), students AS (
                INSERT INTO education.students(organization_id, owner_account_id, person_id)
                SELECT organization_id, CAST(:actor AS uuid), person_id FROM members
                RETURNING id, organization_id, owner_account_id
            )
            INSERT INTO education.group_students(group_id, student_id, organization_id, owner_account_id)
            SELECT CAST(:group AS uuid), id, organization_id, owner_account_id FROM students
            SQL, [':org' => $this->teacher->organizationId, ':actor' => $this->teacher->accountId, ':group' => $this->group['id']])->execute());
        $assignment = $this->publish();
        $id = $assignment['id'];
        $expected = $assignment['studentIds'];
        self::assertCount(131, $expected);
        foreach ([129, 49, 0] as $index) {
            $this->restrict($this->teacher, 'education.student', $expected[$index]);
            unset($expected[$index]);
        }
        $actual = [];
        foreach ([0 => 50, 50 => 100, 100 => null] as $offset => $next) {
            $page = $this->homework->read('teacher_submissions', $this->teacher, ['offset' => $offset], $id);
            self::assertSame($next, $page['nextOffset']);
            self::assertSame(128, $page['counts']['assigned']);
            self::assertSame(128, $page['counts']['notStarted']);
            $actual = [...$actual, ...array_column($page['items'], 'studentId')];
        }
        self::assertSame(array_values($expected), $actual);
    }

    public function testAssignmentHistoryKeepsEarlierRecipientsOnlyWhileTheyAreVisible(): void
    {
        $draft = $this->draft(['groupId' => null, 'studentIds' => [$this->learner['id'], $this->peer['id']]]);
        $id = $draft['id'];
        $this->homework->write('update', $this->teacher, [
            'version' => $draft['version'], 'studentIds' => [$this->peer['id']],
        ], $id);
        $history = fn() => $this->homework->read('teacher_history', $this->teacher, [], $id)['items'];
        self::assertSame([$this->peer['id']], $history()[0]['payload']['studentIds']);
        self::assertEqualsCanonicalizing([$this->peer['id'], $this->learner['id']], $history()[1]['payload']['studentIds']);
        $this->restrict($this->learner['scope'], 'education.homework', $id);
        self::assertSame([$this->peer['id']], $history()[1]['payload']['studentIds']);
        $this->restrict($this->teacher, 'education.student', $this->peer['id']);
        foreach ($history() as $entry) {
            self::assertSame([], $entry['payload']['studentIds']);
        }
        self::assertSame(2, $this->rowCount('homework_revisions', 'assignment_id', $id));
    }

    public function testAStudentDoesNotReceiveTheOtherRecipientsInNewOrStoredAnswers(): void
    {
        $id = $this->publish()['id'];
        $scope = $this->learner['scope'];
        $answer = $this->answer($id);
        $input = ['version' => $answer['submission']['version'], 'idempotencyKey' => $this->id()];
        $submit = fn() => $this->homework->write('submit', $scope, $input, $id);
        $saved = $submit();
        self::assertSame(1, $this->db->createCommand(<<<'SQL'
            UPDATE education.homework_idempotency SET response = jsonb_set(response, '{assignment,studentIds}',
              jsonb_build_array(CAST(:mine AS text), CAST(:peer AS text)))
            WHERE idempotency_key=CAST(:key AS uuid)
            SQL, [':mine' => $scope->studentId, ':peer' => $this->peer['id'], ':key' => $input['idempotencyKey']])->execute());
        foreach ([$answer, $saved, $this->detail($id), $submit()] as $detail) {
            self::assertSame([$this->learner['id']], $detail['assignment']['studentIds']);
        }
        self::assertCount(2, $this->homework->read('teacher_detail', $this->teacher, [], $id)['assignment']['studentIds']);
    }

    public function testHomeworkRestrictionHidesTheStudentListProgressAndDashboardButNotPeers(): void
    {
        $first = $this->publish()['id'];
        $second = $this->publish()['id'];
        $scope = $this->learner['scope'];
        $this->answer($first);
        $work = $this->submit($first)['submission'];
        $this->homework->write('review', $this->teacher, [
            'version' => $work['version'], 'idempotencyKey' => $this->id(), 'decision' => 'accepted', 'resultStatus' => 'mastered',
        ], $work['id']);
        $this->restrict($scope, 'education.homework', $first);
        $list = $this->homework->read('student_list', $scope);
        self::assertSame([$second], array_column($list['items'], 'id'));
        self::assertSame(1, $list['counts']['assigned']);
        self::assertSame(0, $this->homework->read('student_summary', $scope)['completed']);
        $dashboard = $this->homework->studentDashboard($scope);
        self::assertSame([], $dashboard['recent']['items']);
        self::assertSame([$second], array_column($dashboard['tasks']['items'], 'id'));
        self::assertSame(2, $this->homework->read('student_summary', $this->peer['scope'])['assigned']);
        $this->restrict($this->teacher, 'education.homework', $second);
        self::assertSame([$first], array_column($this->homework->read('teacher_list', $this->teacher)['items'], 'id'));
        self::assertSame(1, $this->homework->read('teacher_summary', $this->teacher)['assigned']);
    }

    public static function retainedScopes(): iterable
    {
        yield 'disabled student' => ['student'];
        yield 'disabled teacher' => ['teacher'];
        yield 'restricted student' => ['restriction'];
    }

    #[DataProvider('retainedScopes')]
    public function testStoredAnswersRequireTheSameLiveIdentityAndStudentScopeAsNewRequests(string $restriction): void
    {
        $id = $this->publish()['id'];
        $scope = $this->learner['scope'];
        $draft = $this->answer($id)['submission'];
        $input = ['version' => $draft['version'], 'idempotencyKey' => $this->id()];
        $submit = fn() => $this->homework->write('submit', $scope, $input, $id);
        $work = $submit()['submission'];
        $decision = ['version' => $work['version'], 'idempotencyKey' => $this->id(), 'decision' => 'accepted'];
        $review = fn() => $this->homework->write('review', $this->teacher, $decision, $work['id']);
        $review();
        if ($restriction === 'restriction') {
            $this->restrict($scope, 'education.student', $work['studentId']);
        } else {
            $account = $restriction === 'teacher' ? $this->teacher->accountId : $scope->accountId;
            $this->db->createCommand('UPDATE core.accounts SET disabled_at=now() WHERE id=CAST(:id AS uuid)', [':id' => $account])->execute();
        }
        $this->rejection(403, $restriction === 'teacher' ? $review : $submit);
    }

    private function restrict(Scope $scope, string $type, string $id): void
    {
        $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks
            (subject_person_id,scope_type,resource_type,resource_id,reason_code,created_by_account_id,started_at)
            VALUES(CAST(:person AS uuid),'resource',:type,CAST(:id AS uuid),'subject_request',CAST(:actor AS uuid),now()-interval '1 minute')",
            [':person' => $scope->personId, ':type' => $type, ':id' => $id, ':actor' => $this->teacher->accountId],
        )->execute();
    }

    public function testRussianTypingCountsCharactersAndRejectsChangingAFinishedAnswer(): void
    {
        $assignment = $this->typing(['activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'ru']]);
        $started = $this->activities->start($this->learner['scope'], $assignment['id']);
        $typed = mb_substr($started['exercise']['text'], 0, 20, 'UTF-8');
        $input = ['typed' => $typed, 'elapsedSeconds' => 15];
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $started['attempt']['id']);
        self::assertSame(20, $result['keystrokes']);
        self::assertEquals(16.0, $result['wpm']);
        self::assertFalse($result['speedMeasured']);
        self::assertEquals(100.0, $result['accuracy']);
        self::assertEquals($result, $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $started['attempt']['id']));
        $this->rejection(409, fn() => $this->education->write(
            'student_finish_attempt',
            $this->learner['scope'],
            ['typed' => str_repeat('а', 20), 'elapsedSeconds' => 15],
            $started['attempt']['id'],
        ));
    }

    private HomeworkActivityService $activities;

    protected function setUp(): void
    {
        parent::setUp();
        $this->activities = $this->withClock(HomeworkActivityService::class, [HomeworkService::class => $this->homework]);
    }

    public function testCanonicalRunnerResumesTheLastAllowedHomeworkAttempt(): void
    {
        $homework = $this->typing(['maxAttempts' => 1, 'dueAt' => null]);
        $detail = $this->detail($homework['id']);
        $assignmentId = $detail['recipient']['activityAssignmentId'];
        $activityId = $detail['recipient']['activityId'];
        self::assertIsString($assignmentId);
        self::assertIsString($activityId);

        $runner = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $started = $runner->startAttempt($identity, $org, $activityId, ['assignmentId' => $assignmentId]);
        $resumed = $runner->startAttempt($identity, $org, $activityId, ['assignmentId' => $assignmentId, 'resumeActive' => true]);
        self::assertSame($started['id'], $resumed['id']);

        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('max_attempts_reached');
        $runner->startAttempt($identity, $org, $activityId, ['assignmentId' => $assignmentId]);
    }

    public static function resultProjectionFailures(): iterable
    {
        yield 'runner, attachment insert fails' => [false, 'homework_attempt_links'];
        yield 'runner, achievement insert fails' => [false, 'achievement_events'];
        yield 'Education, attachment insert fails' => [true, 'homework_attempt_links'];
        yield 'Education, achievement insert fails' => [true, 'achievement_events'];
    }

    #[DataProvider('resultProjectionFailures')]
    public function testResultAndRequiredEffectsRollBackAndReplayThroughBothEntrypoints(bool $educationEndpoint, string $table): void
    {
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Result transaction',
            'startsAt' => '2026-01-10T15:00:00Z', 'endsAt' => '2026-01-10T16:00:00Z',
        ]);
        $this->education->write('complete_lesson', $this->teacher, [], $lesson['id']);
        $assignment = $this->typing(['dueAt' => null, 'lessonId' => $lesson['id']]);
        $detail = $this->detail($assignment['id']);
        $runner = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $scope = $this->learner['scope'];
        $org = $scope->organizationId;
        $activity = $detail['recipient']['activityId'];
        $activityAssignment = $detail['recipient']['activityAssignmentId'];
        $start = $runner->startAttempt($identity, $org, $activity, ['assignmentId' => $activityAssignment]);
        $attempt = $start['id'];
        $typed = mb_substr($start['exercise']['promptText'], 0, 25);
        $input = [
            'revision' => $start['revision'], 'idempotencyKey' => $this->id(),
            'submission' => ['typedText' => $typed, 'elapsedSeconds' => 15],
        ];
        $submit = $educationEndpoint
            ? fn(): array => $this->education->write('student_finish_attempt', $scope, ['typed' => $typed, 'elapsedSeconds' => 15], $attempt)
            : fn(): array => $runner->submitAttempt($identity, $org, $attempt, $input);

        $this->db->createCommand(<<<'SQL'
CREATE FUNCTION pg_temp.reject_activity_projection() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    RAISE EXCEPTION 'fixture projection failure';
END
$$;
SQL)->execute();
        // The data provider selects one of two static names to fail exactly its persisted effect.
        $this->db->createCommand("CREATE TRIGGER reject_activity_projection BEFORE INSERT ON education.{$table}
            FOR EACH ROW EXECUTE FUNCTION pg_temp.reject_activity_projection()")->execute();
        try {
            $submit();
            self::fail('The mandatory consequence failure was swallowed.');
        } catch (\Yiisoft\Db\Exception\Exception $error) {
            self::assertStringContainsString('fixture projection failure', $error->getMessage());
        } finally {
            $this->db->createCommand("DROP TRIGGER reject_activity_projection ON education.{$table}")->execute();
        }

        self::assertSame('IN_PROGRESS', $runner->getAttempt($identity, $org, $attempt)['state']);
        self::assertSame(0, $this->rowCount('activity_journal_sync', 'attempt_id', $attempt));
        self::assertSame(0, $this->rowCount('homework_attempt_links', 'attempt_id', $attempt));
        self::assertSame(0, $this->rowCount('achievement_events', 'source_id', $attempt));
        self::assertNull($this->detail($assignment['id'])['submission']['selectedActivityAttemptId']);

        self::assertSame('EVALUATED', $submit()['state']);
        self::assertSame('EVALUATED', $submit()['state']);
        self::assertSame(1, $this->rowCount('activity_journal_sync', 'attempt_id', $attempt));
        self::assertSame(1, $this->rowCount('result_revisions', 'source_activity_attempt_id', $attempt));
        self::assertSame(1, $this->rowCount('homework_attempt_links', 'attempt_id', $attempt));
        self::assertSame(1, $this->rowCount('achievement_events', 'source_id', $attempt));
        $outbox = $this->db->createCommand(
            "SELECT dispatched_at, attempts FROM realtime.outbox_events
             WHERE aggregate_id::text = :attempt AND event_type = 'activity.attempt.evaluated'",
            [':attempt' => $attempt],
        )->queryAll();
        self::assertCount(1, $outbox);
        self::assertNull($outbox[0]['dispatched_at'], 'The outer unit of work has not committed.');
        self::assertSame(0, (int) $outbox[0]['attempts']);
        self::assertSame($attempt, $this->detail($assignment['id'])['submission']['selectedActivityAttemptId']);
        self::assertSame($attempt, $this->submit($assignment['id'])['submission']['currentVersion']['activityAttemptId']);
    }

    public static function lostRights(): iterable
    {
        yield 'left the organization' => ["UPDATE core.organization_memberships SET status='left', left_at=now()
            WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid) AND CAST(:account AS uuid) IS NOT NULL"];
        yield 'lost the student role' => ['DELETE FROM core.account_roles WHERE account_id=CAST(:account AS uuid)
            AND CAST(:org AS uuid) IS NOT NULL AND CAST(:person AS uuid) IS NOT NULL'];
    }

    #[DataProvider('lostRights')]
    public function testOverdueHomeworkAttemptFinishesWhateverRightsTheLearnerHasNow(string $revoke): void
    {
        $assignment = $this->typing(['dueAt' => null]);
        $started = $this->activities->start($this->learner['scope'], $assignment['id']);
        $attempt = $started['attempt']['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET answers=jsonb_build_object('typedText', CAST(:typed AS text)),
                started_at=now()-interval '3 hours', typing_started_at=now()-interval '3 hours', expires_at=now()-interval '2 hours'
             WHERE id=CAST(:id AS uuid)",
            [':id' => $attempt, ':typed' => mb_substr($started['exercise']['text'], 0, 25)],
        )->execute();
        $this->db->createCommand($revoke, [
            ':org' => $this->teacher->organizationId, ':person' => $this->learner['personId'], ':account' => $this->learner['accountId'],
        ])->execute();

        self::assertSame(1, $this->container->get(ActivityAttemptRows::class)->processDue(50));
        $saved = $this->db->createCommand(
            'SELECT a.state, s.selected_activity_attempt_id::text AS selected, s.state AS submission
             FROM activity.attempts a JOIN education.homework_recipients r ON r.activity_assignment_id=a.assignment_id
             LEFT JOIN education.homework_submissions s ON s.recipient_id=r.id WHERE a.id=CAST(:id AS uuid)',
            [':id' => $attempt],
        )->queryOne();
        self::assertSame(['state' => 'EXPIRED', 'selected' => $attempt, 'submission' => 'IN_PROGRESS'], $saved);
        self::assertSame(1, $this->rowCount('homework_attempt_links', 'attempt_id', $attempt));
        self::assertSame(1, $this->rowCount('activity_journal_sync', 'attempt_id', $attempt));
        $this->rejection([403, 404], fn() => $this->detail($assignment['id']));
    }

    public function testMovingTheDeadlineDoesNotDependOnRecipientsWhoLeft(): void
    {
        $assignment = $this->typing(['dueAt' => '2026-11-14T12:00:00Z']);
        $dueDates = fn(): array => $this->db->createCommand(
            "SELECT DISTINCT to_char(a.due_at AT TIME ZONE 'UTC', 'YYYY-MM-DD') FROM education.homework_recipients r
             JOIN activity.assignments a ON a.id=r.activity_assignment_id WHERE r.assignment_id=CAST(:id AS uuid)",
            [':id' => $assignment['id']],
        )->queryColumn();
        $move = function (Scope $teacher, string $day) use ($assignment): void {
            $current = $this->homework->readDetail($teacher, $assignment['id'], false)['assignment'];
            $this->homework->write('update', $teacher, ['version' => $current['version'], 'dueAt' => $day . 'T12:00:00Z'], $assignment['id']);
        };
        $this->withClock(CurriculumService::class)->write(
            'set_group_teachers',
            $this->teacher,
            ['accountIds' => [$this->colleague->accountId]],
            $this->group['id'],
        );

        $this->db->createCommand('DELETE FROM education.group_students WHERE student_id=CAST(:id AS uuid)', [':id' => $this->learner['id']])->execute();
        $move($this->colleague, '2026-11-20');
        self::assertSame(['2026-11-20'], $dueDates());

        $this->db->createCommand("UPDATE core.organization_memberships SET status='left', left_at=now() WHERE person_id=CAST(:id AS uuid)", [':id' => $this->learner['personId']])->execute();
        $move($this->teacher, '2026-11-21');
        self::assertSame(['2026-11-21'], $dueDates());

        $this->rejection(404, fn() => $this->homework->write('update', $this->outsider, ['version' => 4, 'dueAt' => null], $assignment['id']));
        $engine = $this->container->get(ActivityAuthoringService::class);
        $targets = $this->db->createCommand(
            'SELECT activity_assignment_id::text, student_id::text FROM education.homework_recipients WHERE assignment_id=CAST(:id AS uuid)',
            [':id' => $assignment['id']],
        )->queryAll();
        $this->db->createCommand('DELETE FROM education.group_teachers WHERE account_id=CAST(:id AS uuid)', [':id' => $this->colleague->accountId])->execute();
        try {
            $engine->rescheduleHomeworkAssignments($this->colleague->identity(), $this->colleague->organizationId, $assignment['id'], array_column($targets, 'student_id', 'activity_assignment_id'), null);
            self::fail('A teacher without access to the homework moved its deadline.');
        } catch (HttpError $error) {
            self::assertSame([403, 'assignment_target_forbidden'], [$error->status, $error->reason]);
        }
        self::assertSame(['2026-11-21'], $dueDates());
    }

    public function testRegradeUpdatesTheJournalAndLessonAtTheNewRevision(): void
    {
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Regrade',
            'startsAt' => '2026-01-10T15:00:00Z', 'endsAt' => '2026-01-10T16:00:00Z',
        ]);
        $this->education->write('complete_lesson', $this->teacher, [], $lesson['id']);
        $assignment = $this->typing(['dueAt' => null, 'lessonId' => $lesson['id']]);
        $attempt = $this->finish($assignment['id'], $this->learner['scope'], 25);
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, 'test', [], [], 'en-US', 'UTC');
        $org = $this->teacher->organizationId;
        $manual = $engine->reviewAttempt($teacher, $org, $attempt, ['rawScore' => 0, 'publish' => true]);
        $journal = fn() => $this->db->createCommand(
            'SELECT activity_raw_score, educational_grade, delivery_key FROM education.activity_journal_sync
             WHERE attempt_id = CAST(:id AS uuid)',
            [':id' => $attempt],
        )->queryOne();
        self::assertSame('needs_support', $journal()['educational_grade']);
        $before = $this->education->read('lesson_results', $this->teacher, [], $lesson['id']);
        $result = $engine->regradeAttempt($teacher, $org, $attempt, ['resetManual' => true]);
        self::assertGreaterThan(0, $result['rawScore']);
        self::assertSame($manual['revision'] + 1, $result['revision']);
        $synced = $journal();
        self::assertSame($attempt . ':' . $result['revision'], $synced['delivery_key']);
        self::assertSame((float) $result['rawScore'], (float) $synced['activity_raw_score']);
        self::assertNotSame('needs_support', $synced['educational_grade']);
        self::assertNotSame($before, $this->education->read('lesson_results', $this->teacher, [], $lesson['id']));
        self::assertSame(1, $this->rowCount('achievement_events', 'source_id', $attempt));
    }

    public function testRegradeKeepsTheMarkTheTeacherHasCorrectedInTheJournal(): void
    {
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Corrected by hand',
            'startsAt' => '2026-01-10T15:00:00Z', 'endsAt' => '2026-01-10T16:00:00Z',
        ]);
        $this->education->write('complete_lesson', $this->teacher, [], $lesson['id']);
        $assignment = $this->typing(['dueAt' => null, 'lessonId' => $lesson['id']]);
        $attempt = $this->finish($assignment['id'], $this->learner['scope'], 25);
        $this->education->write('save_lesson_result', $this->teacher, ['status' => 'needs_support', 'comment' => 'By hand'], $lesson['id'], $this->learner['id']);
        $before = $this->education->read('lesson_results', $this->teacher, [], $lesson['id']);
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, 'test', [], [], 'en-US', 'UTC');
        $this->container->get(ActivityEngineService::class)->reviewAttempt($teacher, $this->teacher->organizationId, $attempt, ['rawScore' => 0, 'publish' => true]);
        $result = $this->container->get(ActivityEngineService::class)->regradeAttempt($teacher, $this->teacher->organizationId, $attempt, ['resetManual' => true]);
        self::assertSame($before, $this->education->read('lesson_results', $this->teacher, [], $lesson['id']));
        self::assertSame($attempt . ':' . $result['revision'], $this->db->createCommand(
            'SELECT delivery_key FROM education.activity_journal_sync WHERE attempt_id = CAST(:id AS uuid)',
            [':id' => $attempt],
        )->queryScalar());
    }

    public function testTrashIsEmptiedWhenHomeworkStillRefersToAnEarlierRevokedAssignment(): void
    {
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, 'test', [], [], 'en-US', 'UTC');
        $org = $this->teacher->organizationId;
        $engine = $this->container->get(ActivityEngineService::class);
        $create = fn(string $title): string => (string) $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-assessment', 'title' => $title, 'publish' => true, 'content' => ['questions' => [
                ['id' => 'one', 'questionType' => 'long_text', 'content' => ['prompt' => 'Explain'], 'points' => 3],
            ]],
        ])['id'];
        [$referenced, $free] = [$create('Referenced'), $create('Free')];
        $this->publish(['type' => 'activity', 'activityCode' => 'platform-assessment', 'activityConfig' => ['assessmentId' => $referenced], 'dueAt' => null]);
        // Such revocation is refused now, but it was possible before.
        self::assertGreaterThan(0, $this->db->createCommand(
            "UPDATE activity.assignments SET status = 'CANCELLED', revoked_at = now() WHERE activity_id = CAST(:id AS uuid)",
            [':id' => $referenced],
        )->execute());
        $trash = $this->container->get(WorkspaceTrashService::class);
        foreach ([$referenced, $free] as $id) {
            $trash->moveToTrash($teacher, $org, 'activity.definition', $id);
        }
        $trash->emptyTrash($teacher, $org);
        self::assertSame([], array_column($trash->listTrash($teacher, $org, [])['items'], 'id'));
        self::assertSame([$referenced], $this->db->createCommand(
            'SELECT id::text FROM activity.items WHERE id = ANY(CAST(:ids AS uuid[]))',
            [':ids' => '{' . $referenced . ',' . $free . '}'],
        )->queryColumn());
    }

    public function testLateReviewOfEarlierAttemptCannotReplaceNewLessonOrHomeworkResult(): void
    {
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Retake journal',
            'startsAt' => '2026-01-10T15:00:00Z', 'endsAt' => '2026-01-10T16:00:00Z',
        ]);
        $this->education->write('complete_lesson', $this->teacher, [], $lesson['id']);
        $assignment = $this->typing(['dueAt' => null, 'lessonId' => $lesson['id']]);
        $first = $this->finish($assignment['id'], $this->learner['scope'], 20);
        $latest = $this->finish($assignment['id'], $this->learner['scope'], 25);
        self::assertSame($latest, $this->detail($assignment['id'])['submission']['selectedActivityAttemptId']);
        $lessonBefore = $this->education->read('lesson_results', $this->teacher, [], $lesson['id']);
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, 'test', [], [], 'en-US', 'UTC');
        $reviewed = $engine->reviewAttempt($teacher, $this->teacher->organizationId, $first, [
            'rawScore' => 0, 'publish' => true,
        ]);
        self::assertFalse($reviewed['passed']);
        self::assertSame($latest, $this->detail($assignment['id'])['submission']['selectedActivityAttemptId']);
        self::assertSame($lessonBefore, $this->education->read('lesson_results', $this->teacher, [], $lesson['id']));
        self::assertSame(1, $this->rowCount('result_revisions', 'source_activity_attempt_id', $first));
        self::assertSame(1, $this->rowCount('result_revisions', 'source_activity_attempt_id', $latest));
        self::assertSame(1, $this->rowCount('achievement_events', 'source_id', $first));
    }

    public function testAssignedTypingUsesServerConfigAndRejectsForeignOrUnassignedResults(): void
    {
        $assignment = $this->typing();
        $started = $this->activities->start($this->learner['scope'], $assignment['id']);
        OpenApiResponse::assertComponent('education-activities.yaml', 'AttemptExercise', $started);
        self::assertSame(15, $started['exercise']['timeLimitSeconds']);
        self::assertSame('en', $started['exercise']['language']);
        $bound = $this->db->createCommand('SELECT a.assignment_id::text,a.runtime_config,r.activity_assignment_id::text FROM activity.attempts a JOIN education.homework_recipients r ON r.activity_assignment_id=a.assignment_id WHERE a.id=CAST(:id AS uuid)', [':id' => $started['attempt']['id']])->queryOne();
        self::assertIsArray($bound);
        self::assertSame($bound['activity_assignment_id'], $bound['assignment_id']);
        $cfg = json_decode((string) $bound['runtime_config'], true);
        self::assertSame(15, $cfg['timeLimitSeconds'] ?? null);
        self::assertSame('en', $cfg['language'] ?? null);
        $this->rejection(422, fn() => $this->education->write(
            'student_start_attempt',
            $this->learner['scope'],
            ['assignmentId' => $bound['assignment_id'], 'elapsedSeconds' => 60, 'language' => 'ru'],
            'platform-typing',
        ));
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => $started['exercise']['text'], 'elapsedSeconds' => 15], $started['attempt']['id']);
        $detail = $this->detail($assignment['id']);
        self::assertSame($started['attempt']['id'], $detail['submission']['selectedActivityAttemptId']);
        OpenApiResponse::assertComponent('homework.yaml', 'ActivityResult', $detail['submission']['activityResult']);

        $peerAttempt = $this->finish($assignment['id'], $this->peer['scope'], 20);
        $this->rejection(404, fn() => $this->activities->attach($this->learner['scope'], $assignment['id'], $peerAttempt));
        $ordinary = $this->education->write('student_start_attempt', $this->learner['scope'], ['timeLimitSeconds' => 15, 'language' => 'en'], 'platform-typing');
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => $ordinary['exercise']['text'], 'elapsedSeconds' => 15], $ordinary['attempt']['id']);
        $this->rejection(404, fn() => $this->activities->attach($this->learner['scope'], $assignment['id'], $ordinary['attempt']['id']));
        $this->rejection(422, fn() => $this->homework->write(
            'save_draft',
            $this->learner['scope'],
            ['version' => $this->detail($assignment['id'])['submission']['version'], 'text' => '', 'wpm' => 999, 'accuracy' => 100],
            $assignment['id'],
        ));
    }

    public static function policies(): iterable
    {
        yield 'first result' => ['first', 0];
        yield 'latest result' => ['latest', 2];
        yield 'best verified result' => ['best', 1];
    }

    public static function submissionTimes(): iterable
    {
        foreach (self::policies() as $case => [$policy, $expected]) {
            yield $case => [$policy, $expected, false];
            yield $case . ' with tied submission times' => [$policy, $expected, true];
        }
    }

    #[DataProvider('submissionTimes')]
    public function testRegradingAnEarlierPassDoesNotChangeTheAttemptOrder(string $policy, int $expected, bool $tied): void
    {
        $id = $this->typing(['dueAt' => null, 'attemptPolicy' => $policy])['id'];
        $attempts = [];
        foreach ([20, 40, 25] as $index => $size) {
            $attempt = $this->finish($id, $this->learner['scope'], $size);
            $attempts[] = $attempt;
            // The fixture runs inside one transaction. Model both distinct times and UUID tiebreaks.
            $this->db->createCommand(<<<'SQL'
                UPDATE activity.attempts
                SET submitted_at=now()-make_interval(mins => :minutes), evaluated_at=now()-make_interval(mins => :minutes),
                    typing_started_at=now()-make_interval(mins => :minutes)-interval '15 seconds'
                WHERE id=CAST(:attempt AS uuid)
                SQL, [':attempt' => $attempt, ':minutes' => $tied ? 1 : 3 - $index])->execute();
        }
        self::assertSame($attempts[$expected], $this->detail($id)['submission']['selectedActivityAttemptId']);
        $regraded = $this->container->get(ActivityEngineService::class)
            ->regradeAttempt($this->teacher->identity(), $this->teacher->organizationId, $attempts[0]);
        self::assertTrue($regraded['passed']);
        self::assertSame($attempts[$expected], $this->detail($id)['submission']['selectedActivityAttemptId']);
        self::assertSame($attempts[$expected], $this->submit($id)['submission']['currentVersion']['activityAttemptId']);
    }

    #[DataProvider('policies')]
    public function testAttemptPolicySelectsVerifiedEvidenceAndReturnedWorkRequiresANewAttempt(string $policy, int $expected): void
    {
        $assignment = $this->typing(['attemptPolicy' => $policy, 'maxAttempts' => 3, 'dueAt' => null]);
        $attempts = [$this->finish($assignment['id'], $this->learner['scope'], 10),
            $this->finish($assignment['id'], $this->learner['scope']), $this->finish($assignment['id'], $this->learner['scope'], 20)];
        $preview = $this->activities->attach($this->learner['scope'], $assignment['id'], $attempts[($expected + 1) % 3])['submission'];
        self::assertSame($attempts[$expected], $preview['activityResult']['attemptId'] ?? null);
        self::assertSame($attempts[$expected], $preview['selectedActivityAttemptId']);
        $this->rejection(409, fn() => $this->activities->start($this->learner['scope'], $assignment['id']), 'attempt_limit_reached');
        $this->clock->instant = new \DateTimeImmutable();
        $this->submit($assignment['id']);
        $first = $this->detail($assignment['id'])['submission'];
        self::assertSame($attempts[$expected], $first['currentVersion']['activityAttemptId']);
        self::assertSame($attempts[$expected], $first['selectedActivityAttemptId']);
        self::assertSame($first['currentVersion']['activityResult'], $first['activityResult']);
        $review = $this->homework->read('teacher_submission_detail', $this->teacher, [], $first['id'])['submission'];
        self::assertSame($first['activityResult'], $review['activityResult']);
        self::assertCount(1, $first['versions']);
        $this->clock->instant = new \DateTimeImmutable();
        $this->homework->write(
            'review',
            $this->teacher,
            ['version' => $first['version'], 'idempotencyKey' => $this->id(), 'decision' => 'returned', 'comment' => 'Please try once more.'],
            $first['id'],
        );
        // Replayed attachment is harmless, but already consumed evidence cannot create another answer version.
        $this->activities->attach($this->learner['scope'], $assignment['id'], $attempts[$expected]);
        $returned = $this->detail($assignment['id'])['submission'];
        self::assertNull($returned['selectedActivityAttemptId']);
        self::assertNull($returned['activityResult']);
        self::assertSame($attempts[$expected], $returned['versions'][0]['activityResult']['attemptId']);
        // An unused attempt finished before the return is old work, not a new revision.
        $this->rejection([409,422], fn() => $this->submit($assignment['id']));
        self::assertSame(1, $this->rowCount('homework_submission_versions', 'submission_id', $first['id']));
        $this->homework->write('update', $this->teacher, ['version' => $assignment['version'], 'maxAttempts' => 4], $assignment['id']);
        $fresh = $this->finish($assignment['id'], $this->learner['scope'], 25);
        $this->clock->instant = new \DateTimeImmutable();
        $this->submit($assignment['id']);
        $resubmitted = $this->detail($assignment['id'])['submission'];
        self::assertSame('RESUBMITTED', $resubmitted['state']);
        self::assertSame($fresh, $resubmitted['currentVersion']['activityAttemptId']);
        self::assertSame($fresh, $resubmitted['activityResult']['attemptId']);
        self::assertCount(2, $resubmitted['versions']);
    }

    private function typing(array $overrides = []): array
    {
        return $this->publish(array_replace(['type' => 'typing', 'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'en'], 'maxAttempts' => 3], $overrides));
    }

    private function finish(string $assignment, Scope $scope, ?int $characters = null): string
    {
        $started = $this->activities->start($scope, $assignment);
        $this->observeTypingStart($this->education, $scope, $started['attempt']['id'], $started['exercise']['text'], 15);
        $typed = $characters === null ? $started['exercise']['text'] : substr($started['exercise']['text'], 0, $characters);
        $this->education->write('student_finish_attempt', $scope, ['typed' => $typed, 'elapsedSeconds' => 15], $started['attempt']['id']);
        return $started['attempt']['id'];
    }
}
