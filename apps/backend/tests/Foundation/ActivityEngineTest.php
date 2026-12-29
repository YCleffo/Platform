<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Api\ActivityAction;
use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityOverview;
use App\Activity\Application\ActivityPluginAvailability;
use App\Activity\Application\ActivityResultListenerInterface;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Application\ClientContextResolver;
use App\Core\Client\Domain\ClientContext;
use App\Education\Application\Scope;
use App\Notifications\Application\NotificationsService;
use App\Shared\Application\HttpError;
use App\Tests\Support\OpenApiResponse;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\Route;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityEngineTest extends ActivityEngineFixture
{
    public function testPendingReviewSurvivesTrashingAndPurgingItsDefinition(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $overview = $this->container->get(ActivityOverview::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-assessment', 'title' => 'Pending essay', 'publish' => true,
            'content' => ['questions' => [
                ['id' => 'essay', 'questionType' => 'long_text', 'content' => ['prompt' => 'Explain'], 'points' => 3],
            ]],
        ]);
        $assignment = $engine->assignActivity($teacher, $org, $activity['id'], [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $attempt = $engine->startAttempt($player, $org, $activity['id'], ['assignmentId' => $assignment['id']]);
        $id = $attempt['id'];
        $engine->submitAttempt($player, $org, $id, [
            'revision' => $attempt['revision'], 'answers' => ['essay' => 'Submitted'],
        ]);
        $engine->revokeAssignment($teacher, $org, $assignment['id']);
        $pending = fn() => array_column([...$overview->pending($teacher, $org)], 'attemptId');
        self::assertSame([$id], $pending());
        $entry = $trash->moveToTrash($teacher, $org, 'activity.definition', $activity['id']);
        self::assertSame([$id], $pending());
        self::assertTrue($trash->deletePermanent($teacher, $org, $entry['id'])['purged']);
        self::assertSame([$id], $pending());
        $this->assertActivityError(404, 'activity_not_found', fn() => $engine->getActivity($teacher, $org, $activity['id']));
        self::assertTrue($engine->getAttempt($teacher, $org, $id)['canReview']);
        self::assertFalse($engine->getAttempt($player, $org, $id)['canReview']);
        $this->assertActivityError(403, 'attempt_forbidden', fn() => $engine->getAttempt($this->peer['identity'], $org, $id));
        $result = $engine->reviewAttempt($teacher, $org, $id, [
            'questionReviews' => [['questionId' => 'essay', 'pointsEarned' => 3]], 'publish' => true,
        ]);
        self::assertSame('EVALUATED', $result['state']);
        self::assertSame([], $pending());
    }

    public function testPartialManualReviewKeepsUnmarkedAnswersPrivateUntilTheLastQuestionIsReviewed(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-assessment', 'title' => 'Two essays', 'publish' => true,
            'content' => ['questions' => [
                ['id' => 'one', 'questionType' => 'long_text', 'content' => ['prompt' => 'Explain'], 'points' => 3],
                ['id' => 'two', 'questionType' => 'long_text', 'content' => ['prompt' => 'Summarize'], 'points' => 1],
            ]],
        ]);
        $assigned = $engine->assignActivity($teacher, $org, $activity['id'], [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $start = $engine->startAttempt($player, $org, $activity['id'], ['assignmentId' => $assigned['id']]);
        $id = $start['id'];
        $engine->submitAttempt($player, $org, $id, [
            'revision' => $start['revision'], 'answers' => ['one' => 'First', 'two' => 'Second'],
        ]);
        $review = fn(string $qid, int $points) => $engine->reviewAttempt($teacher, $org, $id, [
            'questionReviews' => [['questionId' => $qid, 'pointsEarned' => $points]], 'publish' => true,
        ]);
        $partial = $review('one', 3);
        self::assertSame('PENDING_REVIEW', $partial['state']);
        self::assertTrue($partial['evaluation']['requiresManualReview']);
        self::assertNull($partial['evaluatedAt']);
        self::assertFalse($partial['resultsPublished']);
        self::assertNull($engine->getAttempt($player, $org, $id)['rawScore']);
        self::assertSame('PENDING_REVIEW', $engine->regradeAttempt($teacher, $org, $id)['state']);
        $final = $review('two', 1);
        self::assertSame('EVALUATED', $final['state']);
        self::assertTrue($final['resultsPublished']);
        self::assertSame(4.0, (float) $final['rawScore']);
        self::assertSame(4.0, (float) $engine->regradeAttempt($teacher, $org, $id)['rawScore']);
    }

    public function testAssignmentSelectionAndLimitRespectTheSameParticipantAndVisibility(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-assessment', 'title' => 'Controlled test', 'publish' => true,
            'maxAttempts' => 1, 'config' => ['openPractice' => false],
            'content' => ['questions' => [
                ['id' => 'essay', 'questionType' => 'long_text', 'content' => ['prompt' => 'Explain'], 'points' => 1],
            ]],
        ]);
        $aid = $activity['id'];
        $assigned = $engine->assignActivity($teacher, $org, $aid, [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $engine->assignActivity($teacher, $org, $aid, ['targetType' => 'student', 'targetId' => $this->peer['id']]);
        $filter = ['activityId' => $aid, 'runnableOnly' => '1'];
        $assignments = $engine->listAssignments($player, $org, $filter);
        OpenApiResponse::assertComponent('activity.yaml', 'AssignmentList', $assignments);
        self::assertSame([$assigned['id']], array_column($assignments['items'], 'id'));
        self::assertSame([], $engine->listAssignments($teacher, $org, $filter)['items']);
        $items = array_column($engine->listActivities($player, $org)['items'], null, 'id');
        self::assertFalse($items[$aid]['canStartOpenPractice']);
        $this->assertActivityError(403, 'assignment_required', fn() => $engine->startAttempt($player, $org, $aid, []));
        $input = ['assignmentId' => $assigned['id'], 'resumeActive' => true];
        $attempt = $engine->startAttempt($player, $org, $aid, $input);
        $engine->submitAttempt($player, $org, $attempt['id'], ['revision' => $attempt['revision'], 'answers' => ['essay' => 'Done']]);
        $this->assertActivityError(409, 'max_attempts_reached', fn() => $engine->startAttempt($player, $org, $aid, $input));
        $reopened = $engine->startAttempt($player, $org, $aid, $input + ['resumeLatestOnLimit' => true]);
        self::assertSame($attempt['id'], $reopened['id']);
        self::assertSame('PENDING_REVIEW', $reopened['state']);
        self::assertNull($reopened['rawScore']);
        self::assertFalse($reopened['canRevealAnswers']);
        $this->assertActivityError(403, 'assignment_forbidden', fn() => $engine->startAttempt($this->peer['identity'], $org, $aid, $input + ['resumeLatestOnLimit' => true]));
    }

    /** @return array<string, mixed> */
    private function attemptResponse(string $id, AuthenticatedIdentity $identity, string $locale): array
    {
        $route = new CurrentRoute();
        $route->setRouteWithArguments(Route::get('/api/activity/attempts/{id}'), ['operation' => 'get_attempt', 'id' => $id]);
        $request = new ServerRequest(headers: [
            'X-Platform-Organization' => $this->teacher->organizationId,
            'X-Client-Locale' => $locale,
        ]);
        $request = $request->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity)
            ->withAttribute(ClientContext::ATTRIBUTE, $this->container->get(ClientContextResolver::class)->resolve($request));
        $response = $this->container->get(ActivityAction::class)(
            $request,
            $route,
            $this->container->get(ActivityEngineService::class),
            $this->container->get(ResponseFactory::class),
        );
        self::assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        self::assertInstanceOf(DataStream::class, $body);
        $attempt = $body->getData()['data'];
        OpenApiResponse::assertComponent('activity.yaml', 'Attempt', $attempt);
        return $attempt;
    }

    public function testReviewCannotExposeDraftOrPublishAStaleRevision(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-assessment', 'title' => 'Review publication', 'publish' => true,
            'content' => ['questions' => [
                ['id' => 'essay', 'questionType' => 'long_text', 'content' => ['prompt' => 'Explain'], 'points' => 1],
            ]],
        ]);
        $assigned = $engine->assignActivity($teacher, $org, $activity['id'], [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $start = $engine->startAttempt($player, $org, $activity['id'], ['assignmentId' => $assigned['id']]);
        $id = $start['id'];
        OpenApiResponse::assertComponent('activity.yaml', 'Attempt', $start);
        $review = fn(mixed $points, string $text, bool $publish) => $engine->reviewAttempt($teacher, $org, $id, [
            'questionReviews' => [['questionId' => 'essay', 'pointsEarned' => $points, 'comment' => $text]],
            'reviewNotes' => $text, 'publish' => $publish,
        ]);
        $read = fn() => $engine->getAttempt($player, $org, $id);
        $this->assertActivityError(409, 'attempt_not_reviewable', fn() => $review(1, 'Early', true));
        $engine->submitAttempt($player, $org, $id, ['revision' => $start['revision'], 'answers' => ['essay' => 'Answer']]);
        $this->assertActivityError(422, 'invalid_score_bounds', fn() => $review('', '', false));
        $this->assertActivityError(422, 'invalid_score_bounds', fn() => $review(2, '', true));
        $published = $review(1, 'Public', true);
        $this->assertActivityError(409, 'results_already_published', fn() => $review(0, 'Private', false));
        self::assertSame(1.0, (float) $read()['rawScore']);
        self::assertSame('Public', $read()['evaluation']['breakdown'][0]['comment']);
        self::assertSame('Public', $this->attemptResponse($id, $player, 'ru-RU')['evaluation']['feedback']);
        OpenApiResponse::assertComponent('activity.yaml', 'ActivityList', $engine->listActivities($player, $org));
        OpenApiResponse::assertComponent('activity.yaml', 'AssignmentList', $engine->listAssignments($player, $org));
        $hidden = $engine->publishAttemptResults($teacher, $org, $id, false, $published['revision']);
        self::assertFalse($hidden['resultsPublished']);
        $events = $this->db->createCommand(
            "SELECT payload::text FROM realtime.outbox_events
             WHERE organization_id=CAST(:org AS uuid) AND event_type='activity.attempt.results_unpublished' AND channel=:channel",
            [':org' => $org, ':channel' => 'user:' . $player->personId],
        )->queryColumn();
        self::assertCount(1, $events);
        self::assertSame(['attemptId' => $id], json_decode($events[0], true, flags: JSON_THROW_ON_ERROR));
        $draft = $review(0.5, 'Private', false);
        self::assertSame(0.5, (float) $draft['rawScore']);
        foreach (['ru-RU' => 'Преподаватель ещё не опубликовал результаты.', 'en-US' => 'Results are pending publication by your teacher.'] as $tag => $message) {
            $response = $this->attemptResponse($id, $player, $tag);
            self::assertSame($message, $response['evaluation']['feedback']);
            self::assertNull($response['rawScore']);
            self::assertStringNotContainsString('Private', json_encode($response, JSON_THROW_ON_ERROR));
        }
        self::assertNull($read()['rawScore']);
        self::assertStringNotContainsString('Private', json_encode($read(), JSON_THROW_ON_ERROR));
        $this->assertActivityError(409, 'revision_conflict', fn() => $engine->publishAttemptResults($teacher, $org, $id, true, $hidden['revision']));
        $this->assertActivityError(409, 'revision_conflict', fn() => $engine->regradeAttempt($teacher, $org, $id, ['revision' => $hidden['revision']]));
        $cleared = $review(0, '', false);
        self::assertNull($cleared['evaluation']['breakdown'][0]['comment']);
        self::assertSame('Работа проверена. Баллы: 0 из 1 (0%).', $this->attemptResponse($id, $teacher, 'ru-RU')['evaluation']['feedback']);
        $engine->publishAttemptResults($teacher, $org, $id, true, $cleared['revision']);
        self::assertSame(0.0, (float) $read()['rawScore']);
        self::assertStringNotContainsString('Private', json_encode($read(), JSON_THROW_ON_ERROR));
    }

    public function testRegradePreservesWholeManualScoreUntilExplicitlyReset(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $result = $this->finishTyping(25);
        $id = $result['attemptId'];
        $before = (float) $this->savedAttempt($id)['raw_score'];
        self::assertGreaterThan(0, $before);
        $engine->reviewAttempt($teacher, $org, $id, ['rawScore' => 0]);
        $kept = $engine->regradeAttempt($teacher, $org, $id);
        self::assertSame(0.0, (float) $kept['rawScore']);
        self::assertFalse($kept['passed']);
        self::assertSame($before, (float) $engine->regradeAttempt($teacher, $org, $id, ['resetManual' => true])['rawScore']);
        self::assertSame($before, (float) $engine->regradeAttempt($teacher, $org, $id)['rawScore']);
    }

    public function testImportPreservesAllConstructorQuestionTypes(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $options = [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']];
        $items = [
            ['questionType' => 'single_choice', 'content' => ['prompt' => 'One', 'options' => $options], 'answerKey' => 'b'],
            ['questionType' => 'multi_choice', 'content' => ['prompt' => 'Many', 'options' => $options], 'answerKey' => ['a', 'b']],
            ['questionType' => 'true_false', 'content' => ['prompt' => 'T/F'], 'answerKey' => false],
            ['questionType' => 'short_text', 'content' => ['prompt' => 'Name'], 'answerKey' => 'Ada'],
            ['questionType' => 'long_text', 'content' => ['prompt' => 'Describe']],
            ['questionType' => 'numeric', 'content' => ['prompt' => 'Value', 'tolerance' => 0.25], 'answerKey' => 0],
            ['questionType' => 'matching', 'content' => ['prompt' => 'Match', 'pairs' => [['left' => 'A', 'right' => 'X'], ['left' => 'B', 'right' => 'Y']]], 'answerKey' => ['A' => 'X', 'B' => 'Y']],
            ['questionType' => 'ordering', 'content' => ['prompt' => 'Order', 'items' => ['A', 'B']], 'answerKey' => ['A', 'B']],
        ];
        $result = $engine->importQuestionBank($teacher, $org, ['items' => $items]);
        self::assertSame(8, $result['importedCount']);
        self::assertSame(array_column($items, 'questionType'), array_column($result['items'], 'questionType'));
        $stored = array_column($engine->listQuestionBank($teacher, $org)['items'], null, 'questionType');
        foreach ($items as $item) {
            self::assertSame($item['answerKey'] ?? null, $stored[$item['questionType']]['answerKey']);
        }
        self::assertSame(8, $engine->importQuestionBank($teacher, $org, ['items' => $items])['skippedCount']);
    }

    public function testQuestionImportValidatesTheEntireBatchAndIgnoresRepeatedRowsWithinTheAuthorScope(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $choice = [
            'questionType' => 'single_choice',
            'content' => ['prompt' => 'Choose', 'options' => [['id' => 'a', 'label' => 'A'], ['id' => 'b', 'label' => 'B']]],
            'answerKey' => 'b', 'tags' => ['unit'],
        ];
        $essay = ['questionType' => 'long_text', 'content' => ['prompt' => 'Explain']];
        $batch = ['items' => [$choice, $essay, array_reverse($choice, true)]];
        $this->assertActivityError(403, 'access_denied', fn() => $engine->importQuestionBank($this->learner['identity'], $org, ['items' => []]));
        $this->assertActivityError(403, 'organization_access_denied', fn() => $engine->importQuestionBank($teacher, $this->outsider->organizationId, $batch));
        foreach ([[], array_fill(0, 201, $choice)] as $invalid) {
            $this->assertActivityError(422, 'invalid_question_batch', fn() => $engine->importQuestionBank($teacher, $org, ['items' => $invalid]));
        }
        $invalidRows = [
            false, [], ['difficulty' => 4] + $choice, ['answerKey' => 'x'] + $choice,
            ['content' => ['prompt' => '']] + $essay,
            ['content' => ['prompt' => 'Select', 'options' => [null, 'b']]] + $choice,
            ['questionType' => 'matching', 'content' => ['prompt' => 'Match', 'pairs' => [123, false]]],
        ];
        foreach ($invalidRows as $invalid) {
            try {
                $engine->importQuestionBank($teacher, $org, ['items' => [$essay, $invalid]]);
                self::fail('An invalid second item must reject the batch');
            } catch (HttpError $error) {
                self::assertSame(422, $error->status);
                self::assertSame(['itemNumber' => 2], $error->meta);
            }
        }
        self::assertSame([], $engine->listQuestionBank($teacher, $org)['items']);
        $created = $engine->createQuestionBankItem($teacher, $org, $essay);
        $result = $engine->importQuestionBank($teacher, $org, $batch);
        self::assertSame(1, $result['importedCount']);
        self::assertSame(2, $result['skippedCount']);
        self::assertSame('b', $result['items'][0]['answerKey']);
        self::assertSame($choice['content'], $result['items'][0]['content']);
        $engine->archiveQuestionBankItem($teacher, $org, $created['id']);
        $batch['items'][0]['content'] = array_reverse($choice['content'], true);
        self::assertSame(['importedCount' => 0, 'skippedCount' => 3, 'items' => []], $engine->importQuestionBank($teacher, strtoupper($org), $batch));
        self::assertCount(1, $engine->listQuestionBank($teacher, $org)['items']);
        self::assertSame([$created['id']], array_column($engine->listQuestionBank($teacher, $org, ['archived' => '1'])['items'], 'id'));
        $colleague = new AuthenticatedIdentity($this->colleague->accountId, $this->colleague->personId, $this->id(), [], [], 'en-US', 'UTC');
        self::assertSame(2, $engine->importQuestionBank($colleague, $org, $batch)['importedCount']);
        self::assertCount(1, $engine->listQuestionBank($teacher, $org)['items']);
    }

    public function testQuestionValidationAndLiteralSearchMatchTheCatalog(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $this->assertActivityError(422, 'invalid_answer_key', fn() => $engine->createQuestionBankItem($teacher, $org, [
            'questionType' => 'true_false', 'content' => ['prompt' => 'Invalid'], 'answerKey' => 'false',
        ]));
        foreach (['Find!%_', 'Find!!A', 'Find!A_', 'Find!%B'] as $title) {
            $engine->createQuestionBankItem($teacher, $org, ['questionType' => 'long_text', 'content' => ['prompt' => $title]]);
            $engine->createActivity($teacher, $org, ['title' => $title]);
        }
        $query = ['q' => '!%_'];
        self::assertSame(['Find!%_'], array_column($engine->listActivities($teacher, $org, $query)['items'], 'title'));
        $questions = $engine->listQuestionBank($teacher, $org, $query)['items'];
        self::assertCount(1, $questions);
        self::assertSame('Find!%_', $questions[0]['content']['prompt']);
    }

    public function testQuestionBankPagesRespectAuthorAndFilter(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $question = fn(string $title) => ['questionType' => 'long_text', 'content' => ['prompt' => $title]];
        $engine->createQuestionBankItem($this->teacherIdentity($this->colleague), $org, $question('Hidden'));
        $engine->importQuestionBank($teacher, $org, ['items' => [$question('One'), $question('Two'), $question('Three')]]);
        $first = $engine->listQuestionBank($teacher, $org, ['limit' => '2']);
        self::assertCount(2, $first['items']);
        self::assertSame(2, $first['nextOffset']);
        $last = $engine->listQuestionBank($teacher, $org, ['limit' => '2', 'offset' => '2']);
        self::assertCount(1, $last['items']);
        self::assertNull($last['nextOffset']);
        self::assertNotContains($last['items'][0]['id'], array_column($first['items'], 'id'));
        $this->assertActivityError(422, 'invalid_pagination', fn() => $engine->listQuestionBank($teacher, $org, ['limit' => '201']));
    }

    public function testUpdatingTagsAndCheckingAssignmentDates(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $id = $engine->createActivity($teacher, $org, ['title' => 'Tagged', 'pluginCode' => 'platform-typing', 'tags' => ['old']])['id'];
        $engine->updateActivity($teacher, $org, $id, ['tags' => ['new']]);
        $published = $engine->updateActivity($teacher, $org, $id, ['publish' => true]);
        self::assertSame(['new'], $published['tags']);
        $assignment = ['targetType' => 'student', 'targetId' => $this->learner['id'], 'opensAt' => '2027-06-01T08:00:00Z'];
        $this->assertActivityError(422, 'invalid_range', fn() => $engine->assignActivity($teacher, $org, $id, [
            ...$assignment, 'dueAt' => '2027-06-01T09:00:00+02:00',
        ]));
        self::assertNotEmpty($engine->assignActivity($teacher, $org, $id, [
            ...$assignment, 'dueAt' => '2027-06-01T11:00:00+02:00',
        ])['id']);
    }

    public function testCatalogPagesCountOnlyVisibleItems(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $organization = $this->teacher->organizationId;
        $older = $engine->createActivity($teacher, $organization, [
            'pluginCode' => 'platform-typing', 'title' => 'Paged exercise older', 'publish' => true,
        ]);
        $newer = $engine->createActivity($teacher, $organization, [
            'pluginCode' => 'platform-typing', 'title' => 'Paged exercise newer', 'publish' => true,
        ]);
        $this->db->createCommand(
            "UPDATE activity.items SET updated_at = now() - interval '1 minute' WHERE id = CAST(:id AS uuid)",
            [':id' => $older['id']],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO activity.items (organization_id, plugin_code, author_person_id, author_account_id, title, updated_at)
             SELECT CAST(:org AS uuid), 'platform-typing', CAST(:person AS uuid), CAST(:account AS uuid),
                    'Paged exercise draft ' || entry, now() + interval '1 minute'
             FROM generate_series(1, 335) entry",
            [':org' => $organization, ':person' => $teacher->personId, ':account' => $teacher->accountId],
        )->execute();

        $learner = $this->learner['identity'];
        $first = $engine->listActivities($learner, $organization, ['q' => 'Paged exercise', 'limit' => '1']);
        self::assertSame([$newer['id']], array_column($first['items'], 'id'));
        self::assertSame(1, $first['nextOffset']);
        $last = $engine->listActivities($learner, $organization, ['q' => 'Paged exercise', 'limit' => '1', 'offset' => '1']);
        self::assertSame([$older['id']], array_column($last['items'], 'id'));
        self::assertSame(1, $last['offset']);
        self::assertNull($last['nextOffset']);
        $this->assertActivityError(422, 'invalid_pagination', fn() => $engine->listActivities($learner, $organization, ['limit' => '0']));
    }

    public function testPublicationRequiresAValidExplicitWriteAndRejectsStaleChanges(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $organization = $this->teacher->organizationId;
        $draft = $engine->createActivity($teacher, $organization, ['title' => 'Authoring contract']);
        $id = $draft['id'];

        $this->assertActivityError(
            422,
            'activity_publish_flag_required',
            fn() => $engine->updateActivity($teacher, $organization, $id, ['status' => 'PUBLISHED']),
        );
        $this->assertActivityError(
            422,
            'empty_assessment_questions',
            fn() => $engine->updateActivity($teacher, $organization, $id, ['publish' => true]),
        );

        $questions = [['id' => 'q1', 'type' => 'true_false', 'prompt' => 'The sky can appear blue', 'answerKey' => true, 'points' => 1]];
        $published = $engine->updateActivity($teacher, $organization, $id, [
            'publish' => true, 'content' => ['questions' => $questions], 'expectedUpdatedAt' => $draft['updatedAt'],
        ]);
        self::assertSame('PUBLISHED', $published['status']);
        self::assertSame($draft['activeVersionId'], $published['activeVersionId']);
        $this->assertActivityError(409, 'activity_changed', fn() => $engine->updateActivity($teacher, $organization, $id, [
            'publish' => true, 'title' => 'Stale edit', 'expectedUpdatedAt' => $draft['updatedAt'],
        ]));
        $this->assertActivityError(
            409,
            'published_version_immutable',
            fn() => $engine->updateActivity($teacher, $organization, $id, ['title' => 'Ordinary draft save']),
        );

        $new = $engine->updateActivity($teacher, $organization, $id, [
            'publish' => true, 'title' => 'Second publication', 'expectedUpdatedAt' => $published['updatedAt'],
        ]);
        self::assertNotSame($published['activeVersionId'], $new['activeVersionId']);
        self::assertSame(['Second publication', 'Authoring contract'], array_column($engine->listVersions($teacher, $organization, $id), 'title'));
    }

    public function testTrashHidesDefinitionsUntilRestoredAndPreservesActiveAssignments(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $teacher = $this->teacherIdentity();
        $organization = $this->teacher->organizationId;
        $activity = $engine->createActivity($teacher, $organization, [
            'title' => 'Trash lifecycle', 'publish' => true, 'pluginCode' => 'platform-typing',
        ]);
        $id = $activity['id'];
        $entry = $trash->moveToTrash($teacher, $organization, 'activity.definition', $id);

        self::assertSame([], $engine->listActivities($teacher, $organization, ['q' => 'Trash lifecycle'])['items']);
        $this->assertActivityError(404, 'activity_not_found', fn() => $engine->getActivity($teacher, $organization, $id));
        $this->assertActivityError(404, 'activity_not_found', fn() => $engine->startAttempt($teacher, $organization, $id));
        $this->assertActivityError(404, 'activity_not_found', fn() => $engine->updateActivity($teacher, $organization, $id, ['publish' => true]));

        $trash->restore($teacher, $organization, $entry['id']);
        self::assertSame($id, $engine->getActivity($teacher, $organization, $id)['id']);
        $engine->assignActivity($teacher, $organization, $id, ['targetType' => 'group', 'targetId' => $this->group['id']]);
        $engine->updateActivity($teacher, $organization, $id, ['status' => 'CLOSED']);
        $this->assertActivityError(
            409,
            'activity_active_cannot_trash',
            fn() => $trash->moveToTrash($teacher, $organization, 'activity.definition', $id),
        );
    }

    public function testPurgingPracticePreservesTheSubmittedAttemptAndItsVersion(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $create = fn(string $title) => $engine->createActivity($teacher, $org, [
            'title' => $title, 'publish' => true, 'pluginCode' => 'platform-typing',
        ])['id'];
        $purge = function (string $id) use ($trash, $teacher, $org): void {
            $entry = $trash->moveToTrash($teacher, $org, 'activity.definition', $id);
            self::assertTrue($trash->deletePermanent($teacher, $org, $entry['id'])['purged']);
        };
        $id = $create('Used');
        $player = $this->learner['identity'];
        $start = $engine->startAttempt($player, $org, $id);
        $engine->submitAttempt($player, $org, $start['id'], [
            'revision' => $start['revision'],
            'submission' => ['typedText' => mb_substr($start['exercise']['promptText'], 0, 25), 'elapsedSeconds' => 15],
        ]);
        $before = $this->savedAttempt($start['id']);
        $purge($id);
        self::assertSame($before, $this->savedAttempt($start['id']));
        $this->assertActivityError(404, 'activity_not_found', fn() => $engine->getActivity($teacher, $org, $id));
        $unused = $create('Unused');
        $purge($unused);
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.items WHERE id=CAST(:id AS uuid)',
            [':id' => $unused],
        )->queryScalar());
    }

    public function testOrganizationModuleManagementUsesLiveMembershipAndRolePermissions(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $modules = $engine->listModules($teacher, $org);
        self::assertFalse($modules['canManage']);
        self::assertFalse($engine->listModules($this->learner['identity'], $org)['canManage']);
        $byCode = array_column($modules['items'], null, 'code');
        foreach (['platform-quiz', 'platform-cps', 'platform-typing', 'platform-mafia'] as $code) {
            self::assertTrue($byCode[$code]['enabled']);
            self::assertTrue($byCode[$code]['available']);
        }
        $this->assertActivityError(403, 'access_denied', fn() => $engine->setModule($teacher, $org, 'platform-cps', ['enabled' => false]));
        $role = $this->grantModuleManagement();
        self::assertTrue($engine->listModules($teacher, $org)['canManage']);
        $this->assertActivityError(403, 'organization_access_denied', fn() => $engine->setModule(
            $teacher,
            $this->outsider->organizationId,
            'platform-cps',
            ['enabled' => false],
        ));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->setModule($teacher, $org, 'unknown', ['enabled' => false]));
        foreach ([[], ['enabled' => 'false'], ['enabled' => 1], ['enabled' => false, 'organizationId' => $org]] as $body) {
            $this->assertActivityError(422, 'invalid_input', fn() => $engine->setModule($teacher, $org, 'platform-cps', $body));
        }
        $this->db->createCommand(
            'DELETE FROM core.account_roles WHERE account_id=CAST(:account AS uuid) AND role_id=CAST(:role AS uuid)',
            [':role' => $role, ':account' => $teacher->accountId],
        )->execute();
        self::assertFalse($engine->listModules($teacher, $org)['canManage']);
        $this->assertActivityError(403, 'access_denied', fn() => $engine->setModule($teacher, $org, 'platform-cps', ['enabled' => false]));
        $this->grantModuleManagement();
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left', left_at=now()
             WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)",
            [':org' => $org, ':person' => $teacher->personId],
        )->execute();
        $this->assertActivityError(403, 'organization_access_denied', fn() => $engine->listModules($teacher, $org));
        $this->assertActivityError(403, 'organization_access_denied', fn() => $engine->setModule($teacher, $org, 'platform-cps', ['enabled' => false]));
    }

    public function testModuleChangesRequireLiveActivityUseOnTheOrganizationChannel(): void
    {
        $org = $this->teacher->organizationId;
        $learner = $this->learner['identity'];
        $this->grantModuleManagement();
        $this->container->get(ActivityEngineService::class)->setModule(
            $this->teacherIdentity(),
            $org,
            'platform-cps',
            ['enabled' => false],
        );
        $realtime = $this->container->get(\App\Realtime\Application\RealtimeService::class);
        $changes = static fn(): array => array_values(array_filter(
            $realtime->sinceSeq($learner->accountId, $learner->personId, $org, 'org:' . $org, 0, 500),
            static fn(array $event): bool => $event['eventType'] === 'activity.modules.changed',
        ));
        self::assertCount(1, $changes());
        $role = $this->db->createCommand(
            "INSERT INTO core.roles(code,name) VALUES(:code,'Realtime only') RETURNING id::text",
            [':code' => 'test.activity.' . bin2hex(random_bytes(6))],
        )->queryScalar();
        $this->db->createCommand(
            "INSERT INTO core.role_permissions(role_id,permission_id) SELECT CAST(:role AS uuid),id
             FROM core.permissions WHERE code='realtime.connect'",
            [':role' => $role],
        )->execute();
        $this->db->createCommand(
            'UPDATE core.account_roles SET role_id=CAST(:role AS uuid) WHERE account_id=CAST(:account AS uuid)',
            [':role' => $role, ':account' => $learner->accountId],
        )->execute();
        self::assertSame([], $changes());
    }

    public function testDisablingOneModuleHidesItsActivitiesAssignmentsAndAttemptsUntilReenabled(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $access = $this->container->get(ActivityAccess::class);
        $availability = $this->container->get(ActivityPluginAvailability::class);
        $teacher = $this->teacherIdentity();
        $learner = $this->learner['identity'];
        $org = $this->teacher->organizationId;
        $code = 'platform-typing';
        $this->grantModuleManagement();
        $activity = $engine->bootstrapTypingActivity($teacher, $org);
        $id = $activity['id'];
        $assignment = $engine->assignActivity($teacher, $org, $id, ['targetType' => 'group', 'targetId' => $this->group['id']]);
        $attempt = $engine->startAttempt($learner, $org, $id, ['assignmentId' => $assignment['id']]);
        $attemptId = $attempt['id'];
        $generation = $availability->generation($org, $code);
        self::assertSame([$assignment['id']], $access->visibleAssignments($learner->accountId, $learner->personId, $org, [$assignment['id']]));
        self::assertSame([$attemptId], $access->visibleAttemptEvents($learner->accountId, $learner->personId, $org, [$attemptId]));
        self::assertTrue($access->canSubscribe($learner->accountId, $org, $learner->personId, $id));

        $modules = $engine->setModule($teacher, $org, $code, ['enabled' => false]);
        $byCode = array_column($modules['items'], null, 'code');
        self::assertFalse($byCode[$code]['enabled']);
        self::assertTrue($byCode[$code]['available']);
        self::assertTrue($byCode['platform-cps']['enabled']);
        self::assertTrue($availability->isEnabled($this->outsider->organizationId, $code));
        self::assertNotSame($generation, $availability->generation($org, $code));
        self::assertSame($modules, $engine->setModule($teacher, $org, $code, ['enabled' => false]));
        $events = $this->db->createCommand(
            "SELECT payload::text FROM realtime.outbox_events
             WHERE organization_id=CAST(:org AS uuid) AND event_type='activity.modules.changed' AND channel=:channel",
            [':org' => $org, ':channel' => 'org:' . $org],
        )->queryColumn();
        self::assertCount(1, $events);
        self::assertEquals(['code' => $code, 'enabled' => false], json_decode($events[0], true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE resource_id=:org AND action='activity.module_changed'",
            [':org' => $org],
        )->queryScalar());

        self::assertNotContains($code, array_column($engine->listPlugins($learner, $org)['items'], 'code'));
        self::assertSame([], $engine->listActivities($teacher, $org)['items']);
        self::assertSame([], $engine->listAssignments($learner, $org)['items']);
        self::assertSame([], $engine->analytics($learner, $org)['recentAttempts']);
        self::assertSame(0, $engine->analytics($learner, $org)['summary']['totalAttempts']);
        self::assertSame([], $access->visibleAssignments($learner->accountId, $learner->personId, $org, [$assignment['id']]));
        self::assertSame([], $access->visibleAttemptEvents($learner->accountId, $learner->personId, $org, [$attemptId]));
        self::assertFalse($access->canSubscribe($learner->accountId, $org, $learner->personId, $id));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->analytics($learner, $org, ['pluginCode' => $code]));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->bootstrapTypingActivity($teacher, $org));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->getActivity($teacher, $org, $id));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->startAttempt($learner, $org, $id));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->getAttempt($learner, $org, $attemptId));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->saveDraft($learner, $org, $attemptId, ['revision' => 1]));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->submitAttempt($learner, $org, $attemptId, ['revision' => 1]));
        $scope = $this->learner['scope'];
        self::assertNotContains($code, array_column($this->education->read('student_activity_catalog', $scope, [])['items'], 'code'));
        self::assertSame([], $this->education->read('student_attempt_history', $scope, [])['items']);
        $this->rejection(404, fn() => $this->startActivity());
        $this->rejection(404, fn() => $this->education->read('student_attempt', $scope, [], $attemptId));

        $disabledGeneration = $availability->generation($org, $code);
        $engine->setModule($teacher, $org, $code, ['enabled' => true]);
        self::assertNotSame($disabledGeneration, $availability->generation($org, $code));
        self::assertSame($id, $engine->bootstrapTypingActivity($teacher, $org)['id']);
        self::assertSame($attempt['revision'], $engine->getAttempt($learner, $org, $attemptId)['revision']);
        self::assertContains($attemptId, array_column($this->education->read('student_attempt_history', $scope, [])['items'], 'id'));

        $this->db->createCommand("UPDATE activity.plugins SET enabled=false WHERE code='platform-typing'")->execute();
        $offline = array_column($engine->listModules($teacher, $org)['items'], null, 'code')[$code];
        self::assertFalse($offline['available']);
        self::assertFalse($offline['enabled']);
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->setModule($teacher, $org, $code, ['enabled' => true]));
    }

    public function testDisabledModulesStayHiddenInSearchTheDashboardAndNotifications(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $search = $this->container->get(WorkspaceSearchService::class);
        $dashboard = $this->container->get(WorkspaceDashboardService::class);
        $notifications = $this->container->get(NotificationsService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $student = $this->learner['identity'];
        $code = 'platform-typing';
        $this->grantModuleManagement();
        $activity = $engine->bootstrapTypingActivity($teacher, $org);
        $assignment = $engine->assignActivity($teacher, $org, $activity['id'], ['targetType' => 'group', 'targetId' => $this->group['id']]);
        $draft = $engine->createActivity($teacher, $org, ['pluginCode' => $code, 'title' => 'Disabled restoration']);
        $entry = $trash->moveToTrash($teacher, $org, 'activity.definition', $draft['id']);
        $this->finishTyping();
        $find = fn() => $search->search($teacher, $org, ['q' => $activity['title'], 'category' => 'activities']);
        $summary = fn() => $dashboard->getDashboard($student, $org)['summary'];
        $inbox = fn() => $notifications->listNotifications($student, $org, ['category' => 'activity', 'includeTotal' => true]);
        $notices = fn() => $inbox()['items'];
        $awards = fn() => array_column($this->education->read('student_achievements', $this->learner['scope'], [])['items'], null, 'code');
        self::assertSame(1, $find()['total']);
        self::assertSame(1, $summary()['activeActivities']);
        self::assertSame(1, $summary()['activeAssignments']);
        self::assertContains($assignment['id'], array_column($notices(), 'resourceId'));
        self::assertContains('achievement_unlocked', array_column($notices(), 'kind'));
        self::assertTrue($awards()['first-training']['unlocked']);

        $engine->setModule($teacher, $org, $code, ['enabled' => false]);
        self::assertSame(0, $find()['total']);
        self::assertSame(0, $summary()['activeActivities']);
        self::assertSame(0, $summary()['activeAssignments']);
        $disabledInbox = $inbox();
        self::assertSame([], $disabledInbox['items']);
        self::assertSame(0, $disabledInbox['total']);
        self::assertSame(0, $disabledInbox['unreadCount']);
        self::assertFalse($awards()['first-training']['unlocked']);
        self::assertNull($this->education->read('student_typing_history', $this->learner['scope'], [])['best']);
        $this->assertActivityError(404, 'module_unavailable', fn() => $trash->restore($teacher, $org, $entry['id']));
        $this->assertActivityError(404, 'module_unavailable', fn() => $trash->moveToTrash($teacher, $org, 'activity.definition', $activity['id']));

        $engine->setModule($teacher, $org, $code, ['enabled' => true]);
        self::assertSame(1, $find()['total']);
        self::assertTrue($awards()['first-training']['unlocked']);
        self::assertContains('achievement_unlocked', array_column($notices(), 'kind'));
        $trash->restore($teacher, $org, $entry['id']);
    }

    public function testTheSharedQuestionBankRequiresAtLeastOneEnabledConstructor(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $this->grantModuleManagement();
        $engine->setModule($teacher, $org, 'platform-quiz', ['enabled' => false]);
        $question = $engine->createQuestionBankItem($teacher, $org, [
            'questionType' => 'single_choice',
            'content' => ['prompt' => 'Which is even?', 'options' => [['id' => 'a', 'label' => '1'], ['id' => 'b', 'label' => '2']]],
            'answerKey' => 'b',
        ]);
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-quiz', 'title' => 'Unavailable quiz',
        ]));
        $engine->setModule($teacher, $org, 'platform-assessment', ['enabled' => false]);
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->listQuestionBank($teacher, $org));
        $this->assertActivityError(404, 'module_unavailable', fn() => $engine->archiveQuestionBankItem($teacher, $org, $question['id']));
        $dashboard = $this->container->get(WorkspaceDashboardService::class)->getDashboard($teacher, $org);
        self::assertNotContains('education.assessments', array_column($dashboard['quickActions'], 'key'));
        $engine->setModule($teacher, $org, 'platform-quiz', ['enabled' => true]);
        self::assertSame([$question['id']], array_column($engine->listQuestionBank($teacher, $org)['items'], 'id'));
        self::assertSame('PUBLISHED', $engine->bootstrapPluginActivity($teacher, $org, 'platform-cps')['status']);
    }

    public function testSchedulerExpiresAttemptsWithoutAReadAndRespectsTheModuleSwitch(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $rows = $this->container->get(ActivityAttemptRows::class);
        $this->grantModuleManagement();
        $teacher = $this->teacherIdentity();
        $org = $this->teacher->organizationId;
        $ids = [
            $this->startActivity()['attempt']['id'],
            $this->startActivity(scope: $this->peer['scope'])['attempt']['id'],
        ];
        $this->db->createCommand(
            "UPDATE activity.attempts SET expires_at = now() - interval '1 minute'
             WHERE id IN (CAST(:a AS uuid), CAST(:b AS uuid))",
            [':a' => $ids[0], ':b' => $ids[1]],
        )->execute();
        $engine->setModule($teacher, $org, 'platform-typing', ['enabled' => false]);
        self::assertSame(0, $rows->processDue(1));
        $engine->setModule($teacher, $org, 'platform-typing', ['enabled' => true]);
        self::assertSame(1, $rows->processDue(1));
        self::assertSame(1, $rows->processDue(1));
        self::assertSame(0, $rows->processDue(1));
        foreach ($ids as $id) {
            $saved = $this->savedAttempt($id);
            self::assertSame('EXPIRED', $saved['state']);
            self::assertSame(2, (int) $saved['revision']);
            self::assertSame(1, $this->rowCount('activity_journal_sync', 'attempt_id', $id));
        }
    }

    public function testAttemptsThatCannotFinishDoNotHoldBackTheRestOfTheQueue(): void
    {
        $broken = $this->startActivity()['attempt']['id'];
        $healthy = $this->startActivity(scope: $this->peer['scope'])['attempt']['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET expires_at = now() - CASE WHEN id = CAST(:broken AS uuid) THEN interval '2 hours' ELSE interval '1 hour' END
             WHERE id IN (CAST(:broken AS uuid), CAST(:healthy AS uuid))",
            [':broken' => $broken, ':healthy' => $healthy],
        )->execute();
        $listener = $this->createMock(ActivityResultListenerInterface::class);
        $listener->method('onResultChanged')->willReturnCallback(static function (string $org, string $attempt) use ($broken): void {
            if ($attempt === $broken) {
                throw new \RuntimeException('fixture projection failure');
            }
        });
        /** @var ActivityAttemptRows $rows */
        $rows = $this->withClock(ActivityAttemptRows::class, [ActivityResultListenerInterface::class => $listener]);

        try {
            $rows->processDue(1);
            self::fail('The scheduler must still report the attempt it could not finish.');
        } catch (\RuntimeException $error) {
            self::assertSame('fixture projection failure', $error->getMessage());
        }
        $before = $this->savedAttempt($broken);
        self::assertSame('IN_PROGRESS', $before['state']);
        self::assertSame(1, (int) $before['revision']);

        self::assertSame(1, $rows->processDue(1));
        self::assertSame('EXPIRED', $this->savedAttempt($healthy)['state']);
        self::assertSame(0, $rows->processDue(1), 'A failed attempt waits before the next try.');
        // Reading the attempt does not wait for the scheduler.
        self::assertTrue($this->container->get(ActivityAttemptRows::class)->expireAttemptIfOverdue($this->teacher->organizationId, $broken));
    }

    public static function deadlineEntries(): iterable
    {
        yield 'attempt read' => ['read'];
        yield 'draft write' => ['draft'];
        yield 'submission' => ['submit'];
    }

    #[DataProvider('deadlineEntries')]
    public function testDeadlineTransitionPersistsOnceAcrossEntryPoints(string $entry): void
    {
        $started = $this->startActivity();
        $attemptId = $started['attempt']['id'];
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $this->db->createCommand(
            "UPDATE activity.attempts SET expires_at = now() - interval '1 minute' WHERE id = CAST(:id AS uuid)",
            [':id' => $attemptId],
        )->execute();

        if ($entry === 'read') {
            self::assertSame('EXPIRED', $engine->getAttempt($identity, $org, $attemptId)['state']);
        } else {
            try {
                if ($entry === 'draft') {
                    $engine->saveDraft($identity, $org, $attemptId, ['revision' => 1, 'answers' => ['typedText' => 'late']]);
                } else {
                    $engine->submitAttempt($identity, $org, $attemptId, ['revision' => 1, 'submission' => ['typedText' => 'late']]);
                }
                self::fail('An overdue write must be rejected');
            } catch (HttpError $error) {
                self::assertSame('attempt_expired', $error->reason);
            }
        }

        $persisted = $engine->getAttempt($identity, $org, $attemptId);
        self::assertSame('EXPIRED', $persisted['state']);
        self::assertSame(2, $persisted['revision']);
        self::assertSame(0, $persisted['remainingSeconds']);
        self::assertSame([], $persisted['answers']);
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM activity.attempt_events WHERE attempt_id = CAST(:id AS uuid) AND to_state = 'EXPIRED'",
            [':id' => $attemptId],
        )->queryScalar());
    }

    public function testHomeworkUsesAnAuthorlessEntryInsteadOfTheOldestPublishedItem(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $private = $engine->createActivity($this->teacherIdentity($this->colleague), $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Private practice', 'visibility' => 'private',
            'maxAttempts' => 1, 'publish' => true,
        ]);
        $homework = $this->publish(['type' => 'typing', 'activityConfig' => ['language' => 'en', 'timeLimitSeconds' => 15]]);
        $recipient = $this->detail($homework['id'])['recipient'];
        $id = $recipient['activityId'];
        self::assertNotSame($private['id'], $id);
        self::assertSame(['author_person_id' => null, 'author_account_id' => null], $this->db->createCommand(
            'SELECT author_person_id, author_account_id FROM activity.items WHERE id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryOne());
        self::assertSame($id, $this->detail($homework['id'], $this->peer['scope'])['recipient']['activityId']);
        self::assertSame($id, $engine->bootstrapTypingActivity($this->teacherIdentity(), $org)['id']);

        $this->homework->write('update', $this->teacher, ['version' => $homework['version'], 'dueAt' => null], $homework['id']);
        $assignments = $this->db->createCommand(
            'SELECT due_at, assigned_by_person_id::text AS author FROM activity.assignments
             WHERE organization_id = CAST(:org AS uuid) AND activity_id = CAST(:id AS uuid)',
            [':org' => $org, ':id' => $id],
        )->queryAll();
        self::assertCount(2, $assignments);
        foreach ($assignments as $assigned) {
            self::assertNull($assigned['due_at']);
            self::assertSame($this->teacher->personId, $assigned['author']);
        }
        self::assertSame(0, (int) $this->db->createCommand(
            "SELECT count(*) FROM notifications.items WHERE organization_id = CAST(:org AS uuid) AND kind = 'activity_assigned'",
            [':org' => $org],
        )->queryScalar(), 'Homework already sends its own publication notification.');
    }

    public function testCanonicalSubmissionRetriesTheSameRequest(): void
    {
        $started = $this->startActivity();
        $attemptId = $started['attempt']['id'];
        $engine = $this->container->get(ActivityEngineService::class);
        $payload = [
            'revision' => 1,
            'idempotencyKey' => $this->id(),
            'submission' => ['typedText' => mb_substr($started['exercise']['text'], 0, 20), 'elapsedSeconds' => 15],
        ];
        $submit = fn(array $request): array => $engine->submitAttempt(
            $this->learner['identity'],
            $this->learner['scope']->organizationId,
            $attemptId,
            $request,
        );

        $submitted = $submit($payload);
        self::assertSame('EVALUATED', $submitted['state']);
        $retry = $submit(array_reverse($payload, true));
        self::assertSame($submitted['revision'], $retry['revision']);
        self::assertSame($submitted['resultHistory'], $retry['resultHistory']);

        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('attempt_already_finalized');
        $submit(array_replace($payload, ['idempotencyKey' => $this->id()]));
    }

    public function testLeavingAssignedGroupClosesAccessToTheRunningAttempt(): void
    {
        $assignment = $this->education->write('activities_assign', $this->teacher, [
            'groupId' => $this->group['id'],
            'config' => ['timeLimitSeconds' => 15, 'language' => 'en'],
        ], 'platform-typing');
        $started = $this->startActivity(config: ['assignmentId' => $assignment['id']]);
        $attemptId = $started['attempt']['id'];
        $this->education->write('remove_group_student', $this->teacher, [], $this->group['id'], $this->learner['id']);

        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('assignment_forbidden');
        $this->container->get(ActivityEngineService::class)->saveDraft(
            $this->learner['identity'],
            $this->learner['scope']->organizationId,
            $attemptId,
            ['revision' => 1, 'answers' => ['typedText' => 'draft']],
        );
    }

    public function testLegacyTypingCalculatesUnicodeAndReplaysOnlyIdenticalEvidence(): void
    {
        $started = $this->startActivity(config: ['language' => 'ru']);
        self::assertSame('ru', $started['exercise']['language']);
        self::assertSame(15, $started['exercise']['timeLimitSeconds']);
        $input = ['typed' => mb_substr($started['exercise']['text'], 0, 20), 'elapsedSeconds' => 15];
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $started['attempt']['id']);
        self::assertSame(20, $result['keystrokes']);
        self::assertSame(20, $result['correctChars']);
        self::assertEquals(16.0, $result['wpm']);
        self::assertFalse($result['speedMeasured']);
        self::assertTrue($result['passed']);
        self::assertSame(0, $result['incentiveCurrency']);
        self::assertEquals(100.0, $result['accuracy']);
        $this->sameResponse($result, $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $started['attempt']['id']));
        $this->rejection(409, fn() => $this->education->write('student_finish_attempt', $this->learner['scope'], array_replace($input, ['typed' => 'changed']), $started['attempt']['id']));
        self::assertSame(1, (int) $this->db->createCommand("SELECT count(*) FROM activity.attempts WHERE id=CAST(:id AS uuid) AND state='EVALUATED'", [':id' => $started['attempt']['id']])->queryScalar());
        self::assertSame(0, $this->rowCount('typing_results', 'attempt_id', $started['attempt']['id']));
        self::assertSame(0, $this->rowCount('activity_results', 'attempt_id', $started['attempt']['id']));
        self::assertSame(0, $this->rowCount('activity_attempts', 'id', $started['attempt']['id']));
        $history = $this->education->read('student_attempt_history', $this->learner['scope'], []);
        self::assertContains($started['attempt']['id'], array_column($history['items'], 'id'));
    }

    public static function invalidTypingSettings(): iterable
    {
        yield 'unsupported duration' => [['timeLimitSeconds' => 5]];
        yield 'duration string' => [['timeLimitSeconds' => '15']];
        yield 'language' => [['language' => 'xx']];
        yield 'difficulty zero' => [['difficulty' => 0]];
        yield 'difficulty high' => [['difficulty' => 4]];
        yield 'unknown mode' => [['mode' => 'free-xp']];
        yield 'negative target' => [['targetWpm' => -1]];
        yield 'invalid accuracy' => [['minAccuracy' => 101]];
        yield 'unbounded attempts' => [['maxAttempts' => 999]];
        yield 'injected score' => [['score' => 1000000]];
        yield 'substitute student' => [['studentId' => '019a0000-0000-7000-8000-000000000001']];
    }

    #[DataProvider('invalidTypingSettings')]
    public function testSettingsAreValidatedByServer(array $config): void
    {
        $this->rejection(422, fn() => $this->startActivity(config: $config));
    }

    public static function modes(): iterable
    {
        foreach (['words', 'sentences', 'numbers', 'code', 'accuracy', 'keys', 'python', 'js'] as $mode) {
            yield $mode => [$mode];
        }
    }

    #[DataProvider('modes')]
    public function testVersionedTypingModesCreateActualExercises(string $mode): void
    {
        $started = $this->startActivity(config: ['mode' => $mode, 'difficulty' => 2]);
        self::assertSame($mode, $started['exercise']['mode']);
        self::assertSame(2, $started['exercise']['difficulty']);
        self::assertGreaterThan(0, $started['attempt']['contractVersion']);
        self::assertNotSame('', trim($started['exercise']['text']));
    }

    public function testMemorySequenceIsOwnedByTheServerAndReplayKeepsTheStoredRoundNumbers(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $student = $this->learner['identity'];
        $activity = $engine->createActivity($this->teacherIdentity(), $org, [
            'pluginCode' => 'platform-memory',
            'title' => 'Sequence practice',
            'publish' => true,
            'config' => ['mode' => 'sequence', 'rounds' => 4, 'gridSize' => 4],
        ]);
        $input = ['idempotencyKey' => 'memory-session-1', 'config' => ['sequence' => 900, 'rounds' => 99]];
        $first = $engine->startAttempt($student, $org, $activity['id'], $input);
        self::assertSame('sequence', $first['exercise']['mode']);
        self::assertSame([1, 2, 3, 4], array_column($first['exercise']['rounds'], 'sequence'));
        $replay = $engine->startAttempt($student, $org, $activity['id'], $input);
        self::assertSame($first['id'], $replay['id']);
        self::assertSame($first['exercise']['rounds'], $replay['exercise']['rounds']);
        $this->db->createCommand(
            "UPDATE activity.attempts SET draft_state=draft_state #- '{rounds,1}' #- '{_answerKey,mem2}'
             WHERE id=CAST(:id AS uuid)",
            [':id' => $first['id']],
        )->execute();
        $resumed = $engine->startAttempt($student, $org, $activity['id'], $input);
        self::assertSame([1, 3, 4], array_column($resumed['exercise']['rounds'], 'sequence'));
        $other = $engine->startAttempt($student, $org, $activity['id'], ['idempotencyKey' => 'memory-session-2']);
        self::assertNotSame($first['id'], $other['id']);
        self::assertSame([1, 2, 3, 4], array_column($other['exercise']['rounds'], 'sequence'));
        $answers = array_column($resumed['exercise']['rounds'], 'pattern', 'id');
        $graded = $engine->submitAttempt($student, $org, $resumed['id'], [
            'revision' => $resumed['revision'], 'submission' => ['answers' => $answers, 'sequence' => 42],
        ]);
        self::assertSame(100.0, (float) $graded['percentage']);
        $reviewed = $engine->getAttempt($this->teacherIdentity(), $org, $first['id']);
        self::assertSame([1, 3, 4], array_column($reviewed['evaluation']['breakdown'], 'sequence'));
    }

    public function testCpsUsesOwnedPracticeAttemptsAndRecordsBeyondTheHistoryWindow(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $activity = $engine->bootstrapPluginActivity($identity, $org, 'platform-cps');
        foreach ([['mode' => 'unknown'], ['target' => 0], ['target' => '5'], ['mode' => 'clicks', 'target' => 1]] as $config) {
            $this->assertActivityError(422, 'invalid_input', fn() => $engine->startAttempt($identity, $org, $activity['id'], ['config' => $config]));
        }
        $first = $engine->startAttempt($identity, $org, $activity['id'], ['config' => ['mode' => 'time', 'target' => 5]]);
        self::assertNull($first['expiresAt']);
        $this->assertActivityError(422, 'invalid_input', fn() => $engine->saveDraft($identity, $org, $first['id'], [
            'revision' => $first['revision'], 'answers' => ['clicks' => 32, 'elapsedMs' => 5000],
        ]));
        $this->assertActivityError(422, 'invalid_input', fn() => $engine->submitAttempt($identity, $org, $first['id'], [
            'revision' => $first['revision'], 'submission' => ['answers' => ['clicks' => 32, 'elapsedMs' => 4999]],
        ]));
        $payload = [
            'revision' => $first['revision'], 'idempotencyKey' => 'cps-first',
            'submission' => ['answers' => ['clicks' => 45, 'elapsedMs' => 5000]],
        ];
        $result = $engine->submitAttempt($identity, $org, $first['id'], $payload);
        self::assertSame('EVALUATED', $result['state']);
        self::assertEquals(9, $result['evaluation']['metrics']['cps']);
        self::assertSame($result['revision'], $engine->submitAttempt($identity, $org, $first['id'], $payload)['revision']);
        $this->assertActivityError(404, 'attempt_not_found', fn() => $engine->startAttempt($this->peer['identity'], $org, $activity['id'], ['repeatAttemptId' => $first['id']]));
        $this->assertActivityError(422, 'invalid_input', fn() => $engine->startAttempt($identity, $org, $activity['id'], ['repeatAttemptId' => $first['id'], 'config' => ['target' => 10]]));
        $this->db->createCommand(
            "UPDATE activity.attempts SET submitted_at = now() - interval '1 day' WHERE id = CAST(:id AS uuid)",
            [':id' => $first['id']],
        )->execute();
        for ($i = 0; $i < 30; $i++) {
            $retry = $engine->startAttempt($identity, $org, $activity['id'], ['repeatAttemptId' => $first['id']]);
            self::assertNotSame($first['id'], $retry['id']);
            self::assertSame($first['exercise'], $retry['exercise']);
            self::assertEmpty($retry['answers']);
            $engine->submitAttempt($identity, $org, $retry['id'], [
                'revision' => $retry['revision'], 'submission' => ['answers' => ['clicks' => 25, 'elapsedMs' => 5000]],
            ]);
        }
        $clicks = $engine->startAttempt($identity, $org, $activity['id'], ['config' => ['mode' => 'clicks', 'target' => 10]]);
        $engine->submitAttempt($identity, $org, $clicks['id'], [
            'revision' => $clicks['revision'], 'submission' => ['answers' => ['clicks' => 10, 'elapsedMs' => 1700]],
        ]);
        $analytics = $engine->analytics($identity, $org, ['pluginCode' => 'platform-cps']);
        self::assertCount(30, $analytics['recentAttempts']);
        self::assertNotContains($first['id'], array_column($analytics['recentAttempts'], 'id'));
        $records = array_column($analytics['summary']['cpsRecords'], null, 'mode');
        self::assertCount(2, $records);
        self::assertSame(45, $records['time']['clicks']);
        self::assertSame(1700, $records['clicks']['elapsedMs']);
        self::assertSame([], $engine->analytics($this->peer['identity'], $org, ['pluginCode' => 'platform-cps'])['summary']['cpsRecords']);
    }

    public static function speedPlugins(): iterable
    {
        yield 'typing' => ['platform-typing'];
        yield 'math sprint' => ['platform-math-sprint'];
    }

    #[DataProvider('speedPlugins')]
    public function testMeasuredElapsedTimeCapsSpeedAndStaysStableAcrossReplayAndRegrade(string $code): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $activity = $engine->bootstrapPluginActivity($identity, $org, $code);
        $started = $engine->startAttempt($identity, $org, $activity['id'], []);
        $id = $started['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET started_at = now() - interval '10.75 seconds' WHERE id = CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $input = [
            'revision' => $started['revision'],
            'submission' => $code === 'platform-typing'
                ? ['typedText' => mb_substr($started['exercise']['promptText'], 0, 25), 'elapsedSeconds' => 1]
                : ['answers' => []],
            'telemetry' => ['elapsedSeconds' => 1],
            'idempotencyKey' => 'measured-speed-' . $code,
        ];
        $result = $engine->submitAttempt($identity, $org, $id, $input);
        self::assertSame(10.0, (float) $result['evaluation']['metrics']['elapsedSeconds']);
        $replay = $engine->submitAttempt($identity, $org, $id, $input);
        self::assertSame($result['evaluation']['metrics'], $replay['evaluation']['metrics']);
        $this->db->createCommand(
            "UPDATE activity.attempts SET started_at = started_at - interval '1 day',
                submitted_at = submitted_at - interval '1 day' WHERE id = CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $regraded = $engine->regradeAttempt($this->teacherIdentity(), $org, $id);
        self::assertSame(10.0, (float) $regraded['evaluation']['metrics']['elapsedSeconds']);
    }

    public function testUntimedTypingDoesNotCountWaitingForTheFirstKey(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $activity = $engine->bootstrapTypingActivity($identity, $org);
        $started = $engine->startAttempt($identity, $org, $activity['id'], ['config' => ['submode' => 'words']]);
        $this->db->createCommand(
            "UPDATE activity.attempts SET started_at = now() - interval '10 minutes' WHERE id = CAST(:id AS uuid)",
            [':id' => $started['id']],
        )->execute();
        self::assertNull($this->savedAttempt($started['id'])['expires_at']);
        $result = $engine->submitAttempt($identity, $org, $started['id'], [
            'revision' => $started['revision'],
            'submission' => ['typedText' => mb_substr($started['exercise']['promptText'], 0, 25), 'elapsedSeconds' => 15],
        ]);
        self::assertSame(15.0, (float) $result['evaluation']['metrics']['elapsedSeconds']);
    }

    public function testExpiredTypingCountsOnlyTimeBeforeTheDeadline(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->learner['scope']->organizationId;
        $id = $this->startActivity()['attempt']['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET started_at = now() - interval '1 hour 15 seconds',
                expires_at = now() - interval '1 hour' WHERE id = CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        self::assertTrue($this->container->get(ActivityAttemptRows::class)->expireAttemptIfOverdue($org, $id));
        $expired = $engine->getAttempt($this->teacherIdentity(), $org, $id);
        self::assertSame(15.0, (float) $expired['evaluation']['metrics']['elapsedSeconds']);
        $regraded = $engine->regradeAttempt($this->teacherIdentity(), $org, $id);
        self::assertSame(15.0, (float) $regraded['evaluation']['metrics']['elapsedSeconds']);
    }

    public function testTypingRepeatIsAnOwnedNewAttemptAndRecordsIncludeOlderResults(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $activity = $engine->bootstrapTypingActivity($identity, $org);
        $first = $engine->startAttempt($identity, $org, $activity['id'], ['config' => ['language' => 'ru', 'mode' => 'words', 'timeLimitSeconds' => 15]]);
        $this->observeTypingStart($this->education, $this->learner['scope'], $first['id'], $first['exercise']['promptText'], 15);
        $submitted = $engine->submitAttempt($identity, $org, $first['id'], [
            'revision' => $first['revision'] + 1,
            'submission' => ['typedText' => mb_substr($first['exercise']['promptText'], 0, 60), 'elapsedSeconds' => 15],
            'idempotencyKey' => 'typing-first-result',
        ]);
        $expectedBest = $submitted['evaluation']['metrics']['wpm'];
        self::assertGreaterThan(0, $expectedBest);
        $this->db->createCommand("UPDATE activity.attempts SET submitted_at = now() - interval '1 day', evaluated_at = now() - interval '1 day' WHERE id = CAST(:id AS uuid)", [':id' => $first['id']])->execute();
        $this->assertActivityError(404, 'attempt_not_found', fn() => $engine->startAttempt($this->peer['identity'], $org, $activity['id'], ['repeatAttemptId' => $first['id']]));
        $this->assertActivityError(422, 'invalid_input', fn() => $engine->startAttempt($identity, $org, $activity['id'], ['repeatAttemptId' => $first['id'], 'config' => ['mode' => 'zen']]));
        $repeat = $engine->startAttempt($identity, $org, $activity['id'], ['repeatAttemptId' => $first['id']]);
        self::assertNotSame($first['id'], $repeat['id']);
        self::assertSame($first['seed'], $repeat['seed']);
        self::assertSame($first['exercise'], $repeat['exercise']);
        self::assertSame('IN_PROGRESS', $repeat['state']);
        self::assertEmpty($repeat['answers']);
        $engine->submitAttempt($identity, $org, $repeat['id'], [
            'revision' => $repeat['revision'],
            'submission' => ['typedText' => mb_substr($repeat['exercise']['promptText'], 0, 5), 'elapsedSeconds' => 15],
            'idempotencyKey' => 'typing-repeat-result',
        ]);
        for ($i = 0; $i < 29; $i++) {
            $this->finishTyping(5);
        }
        $analytics = $engine->analytics($identity, $org, ['pluginCode' => 'platform-typing']);
        self::assertCount(30, $analytics['recentAttempts']);
        self::assertNotContains($first['id'], array_column($analytics['recentAttempts'], 'id'));
        self::assertSame(31, $analytics['summary']['typingResultCount']);
        self::assertEquals($expectedBest, $analytics['summary']['typingBestWpm']);
        self::assertEquals(100, $analytics['summary']['typingBestAccuracy']);
        $history = $this->education->read('student_typing_history', $this->learner['scope'], []);
        self::assertEquals($history['best']['wpm'], $analytics['summary']['typingBestWpm']);
        self::assertSame(0, $engine->analytics($this->peer['identity'], $org, ['pluginCode' => 'platform-typing'])['summary']['typingResultCount']);
    }

    public function testEducationRequestAndResponseContractsUseTheEngineExerciseAndPublishedMetrics(): void
    {
        $contract = 'education-activities.yaml';
        $scope = $this->learner['scope'];
        OpenApiResponse::assertComponent($contract, 'Catalog', $this->education->read('student_activity_catalog', $scope, []));

        $config = ['language' => 'ru', 'mode' => 'quote', 'submode' => 'words', 'wordCount' => 12, 'timeLimitSeconds' => 45];
        OpenApiResponse::assertComponent($contract, 'TypingStart', $config);
        $typing = $this->startActivity(config: $config);
        $id = $typing['attempt']['id'];
        self::assertSame(0, $typing['exercise']['timeLimitSeconds']);
        self::assertSame($typing['exercise']['promptText'], $typing['exercise']['text']);
        OpenApiResponse::assertComponent($contract, 'AttemptExercise', $typing);
        $text = mb_substr($typing['exercise']['text'], 0, 3);
        foreach (['durationSeconds' => 45, 'elapsedSeconds' => 45] as $key => $value) {
            $this->rejection(422, fn() => $this->education->write(
                'student_finish_attempt',
                $scope,
                ['typedText' => $text, $key => $value],
                $id,
            ), 'invalid_input');
        }
        $input = ['typedText' => $text, 'telemetry' => ['backspaceCount' => 1]];
        OpenApiResponse::assertComponent($contract, 'TypingFinish', $input);
        $result = $this->education->write('student_finish_attempt', $scope, $input, $id);
        self::assertSame(1, $result['corrections']);
        OpenApiResponse::assertComponent($contract, 'TypingResult', $result);
        OpenApiResponse::assertComponent($contract, 'AttemptExercise', $this->education->read('student_attempt', $scope, [], $id));

        $config = ['rounds' => 3, 'language' => 'en'];
        OpenApiResponse::assertComponent($contract, 'LogicStart', $config);
        $logic = $this->startActivity('platform-logic', $config);
        $id = $logic['attempt']['id'];
        self::assertCount(3, $logic['exercise']['rounds']);
        self::assertIsString($logic['exercise']['rounds'][0]['options'][0]);
        $this->assertNoSolutions($logic);
        OpenApiResponse::assertComponent($contract, 'AttemptExercise', $logic);
        $answers = $this->correctLogicAnswers($id);
        $first = array_key_first($answers);
        $partial = [$first => $answers[$first]];
        $draft = ['version' => 0, 'state' => ['answers' => $partial, 'currentRound' => 1]];
        OpenApiResponse::assertComponent($contract, 'StateUpdate', $draft);
        $saved = $this->education->write('student_save_attempt_state', $scope, $draft, $id);
        OpenApiResponse::assertComponent($contract, 'AttemptExercise', $saved);
        $this->rejection(409, fn() => $this->education->write('student_save_attempt_state', $scope, $draft, $id), 'state_conflict');
        $list = ['answers' => [['roundId' => $first, 'optionId' => $answers[$first]]]];
        OpenApiResponse::assertComponent($contract, 'LogicFinish', $list);
        $result = $this->education->write('student_finish_attempt', $scope, $list, $id);
        self::assertSame(1, $result['correctAnswers']);
        self::assertSame(2, $result['errors']);
        OpenApiResponse::assertComponent($contract, 'LogicResult', $result);
        OpenApiResponse::assertComponent($contract, 'LogicFinish', ['answers' => $partial]);
        $this->sameResponse($result, $this->education->write('student_finish_attempt', $scope, ['answers' => $partial], $id));
        $this->rejection(409, fn() => $this->education->write('student_save_attempt_state', $scope, $draft, $id), 'attempt_finished');
        OpenApiResponse::assertComponent($contract, 'AttemptExercise', $this->education->read('student_attempt', $scope, [], $id));
        OpenApiResponse::assertComponent($contract, 'ActivityProgress', $this->education->read('student_activity_progress', $scope, []));
        OpenApiResponse::assertComponent('education.yaml', 'AttemptPage', $this->education->read('student_attempt_history', $scope, []));
        OpenApiResponse::assertComponent('education.yaml', 'TypingHistory', $this->education->read('student_typing_history', $scope, []));
    }

    public function testMemoryAndMathSprintUseTheirOwnEducationExerciseAndResultShapes(): void
    {
        $contract = 'education-activities.yaml';
        foreach ([
            'platform-memory' => ['MemoryStart', ['mode' => 'sequence', 'rounds' => 3]],
            'platform-math-sprint' => ['MathSprintStart', ['questionCount' => 5, 'operations' => ['add']]],
        ] as $code => [$schema, $config]) {
            $scope = $this->learner['scope'];
            OpenApiResponse::assertComponent($contract, $schema, $config);
            $started = $this->education->write('student_start_attempt', $scope, $config, $code);
            $this->assertNoSolutions($started);
            OpenApiResponse::assertComponent($contract, 'AttemptExercise', $started);
            $input = ['activityCode' => $code, 'answers' => []];
            OpenApiResponse::assertComponent($contract, 'OtherActivityFinish', $input);
            $result = $this->education->write('student_finish_attempt', $scope, $input, $started['attempt']['id']);
            self::assertSame($code, $result['type']);
            OpenApiResponse::assertComponent($contract, 'OtherActivityResult', $result);
        }
    }

    public function testLogicAnswersArePrivateUntilServerVerifiedFinishAndStateResumes(): void
    {
        $started = $this->startActivity('platform-logic');
        $id = $started['attempt']['id'];
        self::assertCount(5, $started['exercise']['rounds']);
        $this->assertNoSolutions($started);
        $answers = $this->correctLogicAnswers($id);
        $firstRoundId = array_key_first($answers);
        $saved = $this->education->write('student_save_attempt_state', $this->learner['scope'], ['version' => 0, 'state' => ['answers' => [$firstRoundId => $answers[$firstRoundId]], 'currentRound' => 1]], $id);
        self::assertSame(1, $saved['attempt']['stateVersion']);
        $loaded = $this->education->read('student_attempt', $this->learner['scope'], [], $id);
        self::assertSame([$firstRoundId => $answers[$firstRoundId]], $loaded['attempt']['state']['answers']);
        self::assertSame($started['exercise'], $loaded['exercise']);
        $this->assertNoSolutions($loaded);
        $this->rejection(409, fn() => $this->education->write('student_save_attempt_state', $this->learner['scope'], ['version' => 0, 'state' => ['answers' => []]], $id));
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $id);
        self::assertSame(5, $result['correctAnswers']);
        self::assertSame(5, $result['totalRounds']);
        self::assertSame(0, $result['errors']);
        self::assertEquals(100, $result['accuracy']);
        self::assertTrue($result['passed']);
        foreach ($result['rounds'] as $round) {
            self::assertTrue($round['correct']);
            self::assertNotEmpty($round['explanation']);
        }
        $this->sameResponse($result, $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $id));
        $changed = $answers;
        $firstOpts = $started['exercise']['rounds'][0]['options'];
        $changed[$firstRoundId] = (string) ($firstOpts[0] === $answers[$firstRoundId] ? $firstOpts[1] : $firstOpts[0]);
        $this->rejection(409, fn() => $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $changed], $id));
        self::assertSame(1, (int) $this->db->createCommand("SELECT count(*) FROM activity.attempts WHERE id=CAST(:id AS uuid) AND state='EVALUATED'", [':id' => $id])->queryScalar());
        self::assertSame(0, $this->rowCount('logic_results', 'attempt_id', $id));
        self::assertSame(0, $this->rowCount('activity_results', 'attempt_id', $id));
    }

    public function testLogicRejectsClientScoresUnknownOptionsDuplicateAndUnknownRounds(): void
    {
        $started = $this->startActivity('platform-logic');
        $id = $started['attempt']['id'];
        $answers = $this->correctLogicAnswers($id);
        $firstRoundId = (string) array_key_first($answers);
        $bad = $answers;
        $bad[$firstRoundId] = 'nonexistent';
        $unknown = $answers;
        $unknown['not-a-round'] = '12';
        $dupList = [];
        foreach ($answers as $rid => $opt) {
            $dupList[] = ['roundId' => $rid, 'optionId' => $opt];
        }
        $dupList[] = ['roundId' => $firstRoundId, 'optionId' => $answers[$firstRoundId]];
        foreach ([['answers' => $answers, 'score' => 99999], ['answers' => $bad], ['answers' => $unknown], ['answers' => $dupList], ['typed' => 'answer', 'elapsedSeconds' => 15]] as $input) {
            $this->rejection(422, fn() => $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $id));
        }
        self::assertSame('IN_PROGRESS', $this->savedAttempt($id)['state']);
        self::assertSame(0, $this->rowCount('activity_results', 'attempt_id', $id));
        $wrong = [];
        foreach ($started['exercise']['rounds'] as $round) {
            $wrong[$round['id']] = (string) $round['options'][0];
        }
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $wrong], $id);
        self::assertSame(5 - $result['correctAnswers'], $result['errors']);
        self::assertEquals($result['correctAnswers'] / 5 * 100, $result['accuracy']);
    }

    public function testOwnershipUsesAccountOrganizationAndStudentAndRevocationIsImmediate(): void
    {
        $started = $this->startActivity();
        $id = $started['attempt']['id'];
        $own = $this->learner['scope'];
        $scopes = [$this->peer['scope'], new Scope($own->organizationId, $this->peer['accountId'], $own->personId, $own->locale, $own->timezone, $own->studentId),
            new Scope($this->outsider->organizationId, $own->accountId, $own->personId, $own->locale, $own->timezone, $own->studentId)];
        foreach ($scopes as $scope) {
            $this->rejection([403,404], fn() => $this->education->read('student_attempt', $scope, [], $id));
            $this->rejection([403,404], fn() => $this->education->write('student_finish_attempt', $scope, ['typed' => '', 'elapsedSeconds' => 15], $id));
            $this->rejection([403,404], fn() => $this->education->write('student_save_attempt_state', $scope, ['version' => 0, 'state' => ['typed' => 'stolen']], $id));
        }
        $this->education->write('revoke_student_account', $this->teacher, [], $this->learner['id']);
        $this->rejection([403,404], fn() => $this->education->write('student_finish_attempt', $own, ['typed' => '', 'elapsedSeconds' => 15], $id));
        $this->rejection([403,404], fn() => $this->startActivity(scope: $own));
    }

    public function testGroupAndIndividualAssignmentsAreScopedAndUseTheirImmutableConfig(): void
    {
        $group = $this->education->write('activities_assign', $this->teacher, ['groupId' => $this->group['id'], 'config' => ['timeLimitSeconds' => 15, 'language' => 'en']], 'platform-typing');
        $individual = $this->education->write('activities_assign', $this->teacher, ['studentId' => $this->learner['id'], 'config' => ['difficulty' => 2, 'language' => 'ru', 'rounds' => 5]], 'platform-logic');
        OpenApiResponse::assertComponent('education-activities.yaml', 'ActivityAssignment', $group);
        OpenApiResponse::assertComponent('education-activities.yaml', 'ActivityAssignment', $individual);
        OpenApiResponse::assertComponent('education.yaml', 'StudentActivityConfig', $this->education->read(
            'student_activity_config',
            $this->learner['scope'],
            [],
            'platform-logic',
        ));
        $typing = $this->startActivity(config: ['assignmentId' => $group['id']]);
        self::assertSame($group['id'], $typing['attempt']['assignmentId']);
        $logic = $this->startActivity('platform-logic', ['assignmentId' => $individual['id'], 'difficulty' => 2, 'language' => 'ru']);
        self::assertSame('ru', $logic['exercise']['language']);
        $this->rejection([403,404], fn() => $this->startActivity('platform-logic', ['assignmentId' => $individual['id'], 'difficulty' => 2, 'language' => 'ru'], $this->peer['scope']));
        $this->rejection(422, fn() => $this->startActivity(config: ['assignmentId' => $group['id'], 'timeLimitSeconds' => 60]));
        $this->rejection([403,404], fn() => $this->education->write('activities_assign', $this->outsider, ['groupId' => $this->group['id'], 'config' => ['timeLimitSeconds' => 15, 'language' => 'en']], 'platform-typing'));
        $this->rejection(422, fn() => $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => '', 'elapsedSeconds' => 15, 'activityCode' => 'platform-logic'], $typing['attempt']['id']));
    }

    public function testStartedExerciseAndFinishedHistoryKeepTheirVersionAfterCatalogChanges(): void
    {
        $started = $this->startActivity();
        $id = $started['attempt']['id'];
        $activityId = $started['attempt']['activityId'];
        $newVerId = (string) $this->db->createCommand(
            "INSERT INTO activity.versions (activity_id, version_number, title, instructions, config, content, time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, auto_publish_results)
             SELECT activity_id, version_number + 1, title, instructions, config, '{\"promptText\":\"Newer catalog content\"}'::jsonb, time_limit_seconds, max_attempts, passing_score_percent, grading_policy, reveal_answers_policy, auto_publish_results
             FROM activity.versions WHERE activity_id = CAST(:aid AS uuid) ORDER BY version_number DESC LIMIT 1 RETURNING id::text",
            [':aid' => $activityId],
        )->queryScalar();
        $this->db->createCommand('UPDATE activity.items SET active_version_id = CAST(:vid AS uuid) WHERE id = CAST(:aid AS uuid)', [':vid' => $newVerId, ':aid' => $activityId])->execute();
        $loaded = $this->education->read('student_attempt', $this->learner['scope'], [], $id);
        self::assertSame($started['exercise'], $loaded['exercise']);
        self::assertSame($started['attempt']['contractVersion'], $loaded['attempt']['contractVersion']);
        $input = ['typed' => mb_substr($started['exercise']['text'], 0, 25), 'elapsedSeconds' => 15];
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $id);
        self::assertSame(25, $result['correctChars']);
        $this->sameResponse($result, $this->education->write('student_finish_attempt', $this->learner['scope'], $input, $id));
        self::assertSame($started['exercise'], $this->education->read('student_attempt', $this->learner['scope'], [], $id)['exercise']);
    }

    public function testAttemptRevocationAndDisabledActivityApplyToExistingStateAndFinishes(): void
    {
        $started = $this->startActivity('platform-logic');
        $id = $started['attempt']['id'];
        $this->rejection([403,404], fn() => $this->education->write('revoke_activity_attempt', $this->outsider, [], $id));
        $this->education->write('revoke_activity_attempt', $this->teacher, [], $id);
        $this->rejection(409, fn() => $this->education->read('student_attempt', $this->learner['scope'], [], $id));
        $this->rejection(409, fn() => $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $this->correctLogicAnswers($id)], $id));
        $this->rejection(409, fn() => $this->education->write('student_save_attempt_state', $this->learner['scope'], ['version' => 0, 'state' => ['answers' => []]], $id));
        $assigned = $this->education->write('activities_assign', $this->teacher, ['studentId' => $this->learner['id'], 'config' => ['timeLimitSeconds' => 15, 'language' => 'en']], 'platform-typing');
        $this->db->createCommand("UPDATE activity.items SET status='ARCHIVED' WHERE id=CAST(:aid AS uuid)", [':aid' => $assigned['activityId']])->execute();
        $this->rejection([403,404,409], fn() => $this->startActivity(config: ['assignmentId' => $assigned['id']]));
    }
}
