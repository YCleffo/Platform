<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Education\Application\Scope;
use App\Shared\Application\HttpError;
use App\Workspace\Application\WorkspaceTrashService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityEngineTest extends ActivityEngineFixture
{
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

    private function teacherIdentity(): AuthenticatedIdentity
    {
        return new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], 'en-US', 'UTC');
    }

    private function assertActivityError(int $status, string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected rejection: ' . $reason);
        } catch (HttpError $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame($status, $error->status);
        }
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

    public function testTypingRepeatIsAnOwnedNewAttemptAndRecordsIncludeOlderResults(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $identity = $this->learner['identity'];
        $org = $this->learner['scope']->organizationId;
        $activity = $engine->bootstrapTypingActivity($identity, $org);
        $first = $engine->startAttempt($identity, $org, $activity['id'], ['config' => ['language' => 'ru', 'mode' => 'words', 'timeLimitSeconds' => 15]]);
        $submitted = $engine->submitAttempt($identity, $org, $first['id'], [
            'revision' => $first['revision'],
            'submission' => ['typedText' => mb_substr($first['exercise']['promptText'], 0, 60), 'elapsedSeconds' => 15],
            'idempotencyKey' => 'typing-first-result',
        ]);
        $expectedBest = $submitted['evaluation']['metrics']['wpm'];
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
