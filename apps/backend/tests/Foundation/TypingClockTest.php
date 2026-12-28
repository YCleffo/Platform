<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class TypingClockTest extends ActivityEngineFixture
{
    private ActivityEngineService $engine;
    private AuthenticatedIdentity $actor;
    private string $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->engine = $this->container->get(ActivityEngineService::class);
        $this->actor = $this->learner['identity'];
        $this->org = $this->learner['scope']->organizationId;
    }

    private function start(string $mode = 'time'): array
    {
        $activity = $this->engine->bootstrapTypingActivity($this->actor, $this->org);
        return $this->engine->startAttempt($this->actor, $this->org, $activity['id'], [
            'config' => ['language' => 'en', 'submode' => $mode, 'timeLimitSeconds' => 60],
        ]);
    }

    public static function unobservedStarts(): iterable
    {
        foreach (['words', 'quote', 'time'] as $mode) {
            yield $mode . ' direct' => [$mode, false];
            yield $mode . ' bulk first draft' => [$mode, true];
        }
    }

    #[DataProvider('unobservedStarts')]
    public function testUnobservedStartCannotEstablishSpeedOrIncentives(string $mode, bool $bulk): void
    {
        $activity = $this->engine->createActivity($this->teacherIdentity(), $this->org, [
            'title' => 'Teacher speed goal', 'pluginCode' => 'platform-typing', 'publish' => true,
            'config' => ['language' => 'en', 'submode' => $mode, 'timeLimitSeconds' => 60, 'targetWpm' => 1],
        ]);
        $started = $this->engine->startAttempt($this->actor, $this->org, $activity['id']);
        self::assertEquals(1, $started['config']['targetWpm']);
        $id = $started['id'];
        $revision = $started['revision'];
        $this->db->createCommand("UPDATE activity.attempts SET started_at=now()-interval '10 seconds'
            WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        $text = mb_substr($started['exercise']['promptText'], 0, 25);
        if ($bulk) {
            $first = $this->engine->saveDraft($this->actor, $this->org, $id, [
                'revision' => $revision, 'answers' => ['typedText' => $text],
            ]);
            $later = $this->engine->saveDraft($this->actor, $this->org, $id, [
                'revision' => $first['revision'], 'answers' => ['typedText' => 'a'],
            ]);
            $revision = $later['revision'];
        }
        $input = [
            'revision' => $revision, 'submission' => ['typedText' => $text, 'elapsedSeconds' => 1],
            'telemetry' => ['speedMeasured' => true], 'idempotencyKey' => 'speed-replay',
        ];
        $result = $this->engine->submitAttempt($this->actor, $this->org, $id, $input);
        $metrics = $result['evaluation']['metrics'];
        self::assertFalse($metrics['speedMeasured']);
        self::assertNull($metrics['wpm']);
        self::assertNull($metrics['rawWpm']);
        self::assertNull($metrics['cpm']);
        self::assertSame(0.0, (float) $result['rawScore']);
        self::assertFalse($result['passed']);
        self::assertEquals(100, $metrics['accuracy']);
        self::assertSame(0, $metrics['incentiveCurrency']);
        if ($bulk) {
            self::assertEquals(10, $metrics['elapsedSeconds']);
        }
        $summary = $this->engine->analytics($this->actor, $this->org, ['pluginCode' => 'platform-typing'])['summary'];
        self::assertNull($summary['typingBestWpm']);
        self::assertNull($summary['typingAverageWpm']);
        $history = $this->education->read('student_typing_history', $this->learner['scope'], []);
        self::assertNull($history['best']);
        self::assertFalse($history['items'][0]['speedMeasured']);
        self::assertIsNumeric($history['items'][0]['wpm']);
        self::assertEquals($metrics['estimatedWpm'] ?? 0, $history['items'][0]['wpm']);
        $replay = $this->engine->submitAttempt($this->actor, $this->org, $id, $input);
        self::assertSame($metrics, $replay['evaluation']['metrics']);
        $regraded = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertFalse($regraded['evaluation']['metrics']['speedMeasured']);
        self::assertSame(0, $regraded['evaluation']['metrics']['incentiveCurrency']);
    }

    #[DataProvider('modes')]
    public function testSingleUnicodeGraphemeStartsEligibleServerMeasurement(string $mode): void
    {
        $start = $this->start($mode);
        $id = $start['id'];
        $first = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $start['revision'], 'answers' => ['typedText' => "e\u{0301}"],
        ]);
        $this->db->createCommand("UPDATE activity.attempts SET typing_started_at=now()-interval '10 seconds'
            WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        $result = $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $first['revision'],
            'submission' => ['typedText' => mb_substr($start['exercise']['promptText'], 0, 25), 'elapsedSeconds' => 1],
        ]);
        $metrics = $result['evaluation']['metrics'];
        self::assertTrue($metrics['speedMeasured']);
        self::assertEquals(30, $metrics['wpm']);
        self::assertSame(1, $metrics['incentiveCurrency']);
    }

    private function upgradeObservation(string $id, ?bool $expected): void
    {
        self::assertInstanceOf(PdoConnectionInterface::class, $this->db);
        $before = $this->savedAttempt($id);
        $file = dirname(__DIR__, 2) . '/migrations/activity/014_typing_observation_history.sql';
        $sql = file_get_contents($file);
        self::assertIsString($sql);
        $this->db->getActivePdo()->exec($sql);
        $before['typing_first_key_observed'] = $expected;
        self::assertSame($before, $this->savedAttempt($id));
        $this->db->getActivePdo()->exec($sql);
        self::assertSame($before, $this->savedAttempt($id));
    }

    private function speedGoal(string $mode = 'words', int $wordCount = 50): array
    {
        $activity = $this->engine->createActivity($this->teacherIdentity(), $this->org, [
            'title' => 'Typing before the first-key observation', 'pluginCode' => 'platform-typing', 'publish' => true,
            'config' => ['language' => 'en', 'submode' => $mode, 'timeLimitSeconds' => 60, 'wordCount' => $wordCount, 'targetWpm' => 55],
        ]);

        return $this->engine->startAttempt($this->actor, $this->org, $activity['id']);
    }

    public static function rapidTyping(): iterable
    {
        yield 'single key then full submission' => [300, 1.5, false];
        yield 'exact upper limit' => [70, 2.0, true];
        yield 'minimum after a minute' => [10, 60.0, false];
    }

    #[DataProvider('rapidTyping')]
    public function testMeasuredPaceProtectsGradesAndRecords(int $size, float $seconds, bool $eligible): void
    {
        $attempt = $this->speedGoal(wordCount: 250);
        $id = $attempt['id'];
        $text = mb_substr($attempt['exercise']['promptText'], 0, $size);
        self::assertSame($size, mb_strlen($text));
        $first = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $attempt['revision'], 'answers' => ['typedText' => mb_substr($text, 0, 1)],
        ]);
        $this->db->createCommand(
            "UPDATE activity.attempts SET typing_started_at=now()-make_interval(secs => :seconds)-interval '10 seconds',
                typing_pause_duration=interval '10 seconds' WHERE id=CAST(:id AS uuid)",
            [':id' => $id, ':seconds' => $seconds],
        )->execute();
        $input = [
            'revision' => $first['revision'], 'idempotencyKey' => 'pace',
            'submission' => ['typedText' => $text, 'elapsedSeconds' => 12, '_recordedSpeed' => ['wpm' => 100]],
            'telemetry' => ['speedMeasured' => true, 'wpmSamples' => [70]],
        ];
        $result = $this->engine->submitAttempt($this->actor, $this->org, $id, $input);
        $metrics = $result['evaluation']['metrics'];
        self::assertSame($eligible, $metrics['speedMeasured']);
        self::assertSame($eligible, $result['passed']);
        self::assertEquals($eligible ? 420 : 0, $result['rawScore']);
        self::assertEquals(100, $result['percentage']);
        self::assertEquals($size, $metrics['correctChars']);
        self::assertSame($eligible ? 1 : 0, $metrics['incentiveCurrency']);
        self::assertSame($text, json_decode($this->savedAttempt($id)['answers'], true, 512, JSON_THROW_ON_ERROR)['typedText']);
        $replay = $this->engine->submitAttempt($this->actor, $this->org, $id, $input);
        self::assertSame($metrics, $replay['evaluation']['metrics']);
        $regraded = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertSame($metrics, $regraded['evaluation']['metrics']);
        $summary = $this->engine->analytics($this->actor, $this->org, ['pluginCode' => 'platform-typing'])['summary'];
        self::assertEquals($eligible ? 420 : null, $summary['typingBestWpm']);
        self::assertEquals($eligible ? 420 : null, $summary['typingAverageWpm']);
        $history = $this->education->read('student_typing_history', $this->learner['scope'], []);
        self::assertSame($eligible, $history['items'][0]['speedMeasured']);
        if (!$eligible) {
            self::assertNull($history['best']);
            self::assertNull($summary['typingBestWpm']);
            self::assertNull($summary['typingAverageWpm']);
        }
    }

    public function testRegradeDoesNotApplyTheNewPaceRuleToAnExistingMeasurement(): void
    {
        $attempt = $this->speedGoal();
        $id = $attempt['id'];
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=600, max_score=600, percentage=100, passed=true,
                typing_started_at=now()-interval '1 second', typing_first_key_observed=true, submitted_at=now(), evaluated_at=now(),
                answers=jsonb_build_object('typedText',left(draft_state->>'promptText', 50)),
                evaluation='{"metrics":{"wpm":600,"accuracy":100,"elapsedSeconds":1,"speedMeasured":true,"incentiveCurrency":1},"passed":true}'
            WHERE id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        $result = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertEquals(600, $result['rawScore']);
        self::assertTrue($result['passed']);
        self::assertTrue($result['evaluation']['metrics']['speedMeasured']);
        self::assertSame(1, $result['evaluation']['metrics']['incentiveCurrency']);
    }

    public static function priorClocks(): iterable
    {
        yield 'before the server clock' => [false];
        yield 'before first-key observation' => [true];
    }

    #[DataProvider('priorClocks')]
    public function testRegradeKeepsRecordedSpeedFromBeforeObservation(bool $clock): void
    {
        $attempt = $this->speedGoal();
        $id = $attempt['id'];
        $text = mb_substr($attempt['exercise']['promptText'], 0, 50);
        $this->db->createCommand(
            "UPDATE activity.attempts SET typing_started_at=now()-interval '10 seconds', typing_first_key_observed=true
             WHERE id=CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $graded = $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $attempt['revision'], 'submission' => ['typedText' => $text, 'elapsedSeconds' => 1],
        ]);
        self::assertEquals(60, $graded['rawScore']);
        self::assertTrue($graded['passed']);
        // An older evaluation has a WPM value but no observation flag. The original
        // client duration cannot be reused as a substitute for the recorded speed.
        $this->db->createCommand(
            "UPDATE activity.attempts SET created_at=m.applied_at-interval '2 minutes',
                started_at=m.applied_at-interval '50 seconds',
                typing_started_at=CASE WHEN CAST(:clock AS boolean) THEN m.applied_at-interval '20 seconds' END,
                submitted_at=m.applied_at-interval '10 seconds', evaluated_at=m.applied_at-interval '10 seconds',
                typing_first_key_observed=false, evaluation=evaluation #- '{metrics,speedMeasured}' #- '{metrics,estimatedWpm}'
             FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)",
            [':id' => $id, ':clock' => $clock],
        )->execute();
        $this->upgradeObservation($id, null);
        $before = $this->savedAttempt($id);
        foreach ([1, 2] as $revision) {
            $result = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
            self::assertEquals(60, $result['rawScore']);
            self::assertTrue($result['passed']);
            self::assertEquals(60, $result['evaluation']['metrics']['wpm']);
            self::assertEquals(10, $result['evaluation']['metrics']['elapsedSeconds']);
            self::assertSame(1, $result['evaluation']['metrics']['incentiveCurrency']);
            $saved = $this->savedAttempt($id);
            self::assertSame($before['answers'], $saved['answers']);
            self::assertSame($before['submitted_at'], $saved['submitted_at']);
            self::assertSame($before['results_published_at'], $saved['results_published_at']);
            self::assertSame((int) $before['revision'] + $revision, (int) $saved['revision']);
        }
        $summary = $this->engine->analytics($this->actor, $this->org, ['pluginCode' => 'platform-typing'])['summary'];
        self::assertEquals(60, $summary['typingBestWpm']);
        self::assertEquals(60, $summary['typingAverageWpm']);
    }

    public function testRegradeKeepsSpeedRecordedByAnEarlierReleaseAfterObservationWasDeployed(): void
    {
        $attempt = $this->speedGoal();
        $id = $attempt['id'];
        // A rolled back image or a writer that outlived migration 013 leaves the
        // column default and an evaluation without the observation flag.
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=60, max_score=60, percentage=100, passed=true,
                typing_started_at=now()-interval '10 seconds', submitted_at=now(), evaluated_at=now(),
                answers=jsonb_build_object('typedText',left(draft_state->>'promptText', 50)),
                evaluation='{"metrics":{"wpm":60,"accuracy":100,"elapsedSeconds":10,"incentiveCurrency":1},"passed":true}'
            WHERE id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        $this->upgradeObservation($id, false);
        $result = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertEquals(60, $result['rawScore']);
        self::assertTrue($result['passed']);
        self::assertEquals(60, $result['evaluation']['metrics']['wpm']);
        self::assertSame(1, $result['evaluation']['metrics']['incentiveCurrency']);
    }

    public function testResettingManualGradesKeepsAnImportedPassWithoutAReview(): void
    {
        $id = $this->speedGoal()['id'];
        // The first Education contract passed every non-empty result and its
        // configuration has no accuracy threshold to calculate the pass again.
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=60, max_score=60, percentage=80, passed=true,
                created_at=m.applied_at-interval '2 minutes', started_at=m.applied_at-interval '50 seconds',
                submitted_at=m.applied_at-interval '40 seconds', evaluated_at=m.applied_at-interval '40 seconds',
                answers='{}', runtime_config='{"language":"en","durationSeconds":30}',
                source_legacy_type='education_activity_attempt', source_legacy_id=id,
                evaluation='{"metrics":{"wpm":60,"accuracy":80,"durationSeconds":30,"correctChars":120},"passed":true}'
            FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        $this->upgradeObservation($id, null);
        $result = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id, ['resetManual' => true]);
        self::assertEquals(60, $result['rawScore']);
        self::assertEquals(80, $result['percentage']);
        self::assertTrue($result['passed']);
    }

    public function testHistoricalRegradeDiagnosticCountsAttemptsWithoutChangingResults(): void
    {
        // A fresh install records both migrations in the same transaction. Model
        // separate deployments only within this isolated, rolled-back fixture.
        $this->db->createCommand(
            "UPDATE activity.module_migrations SET applied_at=CASE name
                WHEN '013_observed_typing_start.sql' THEN now()+interval '1 hour'
                ELSE now()+interval '2 hours' END
             WHERE name IN ('013_observed_typing_start.sql', '014_typing_observation_history.sql')",
        )->execute();
        $legacy = function (int $score, ?string $id = null): string {
            $id ??= $this->speedGoal()['id'];
            $this->db->createCommand(
                "UPDATE activity.attempts SET created_at=now()-interval '4 hours', submitted_at=now()-interval '3 hours',
                    state='EVALUATED', typing_first_key_observed=NULL, raw_score=:score WHERE id=CAST(:id AS uuid)",
                [':id' => $id, ':score' => $score],
            )->execute();

            return $id;
        };
        $event = function (string $id, array $metadata, int $minutes = 90, string $reason = 'regrade'): void {
            $this->db->createCommand(
                "INSERT INTO activity.attempt_events (attempt_id, from_state, to_state, reason, metadata, created_at)
                 VALUES (CAST(:id AS uuid), 'EVALUATED', 'EVALUATED', :reason, CAST(:meta AS jsonb),
                         now()+make_interval(mins => :minutes))",
                [':id' => $id, ':meta' => json_encode($metadata, JSON_THROW_ON_ERROR), ':reason' => $reason, ':minutes' => $minutes],
            )->execute();
        };
        $zero = $legacy(0);
        $changed = $legacy(60);
        $reset = $legacy(0);
        $outside = $legacy(0);
        $loss = ['previousScore' => 60, 'newScore' => 0, 'previousPassed' => true, 'newPassed' => false, 'resetManual' => false];
        $event($outside, $loss, 59);
        $event($outside, $loss, 120);
        $event($outside, $loss, reason: 'manual_review');
        $event($this->speedGoal()['id'], $loss);
        $event($legacy(0, $this->startActivity('platform-logic')['attempt']['id']), $loss);

        $file = dirname(__DIR__, 2) . '/resources/diagnostics/typing_regrades.sql';
        self::assertFileExists($file);
        $sql = file_get_contents($file);
        self::assertIsString($sql);
        $diagnose = function () use ($sql): array {
            $rows = $this->db->createCommand($sql)->queryAll();
            self::assertCount(1, $rows);

            return array_map('intval', $rows[0]);
        };
        self::assertSame([
            'regraded' => 0, 'positive_to_zero' => 0, 'still_zero' => 0, 'pass_lost' => 0, 'reset_to_zero' => 0,
            'submitted_without_speed' => 0, 'imported_reset_still_zero' => 0,
        ], $diagnose());
        $event($zero, $loss, 60);
        $event($zero, ['previousScore' => 0] + $loss);
        $event($changed, ['previousPassed' => false] + $loss);
        $event($reset, ['resetManual' => true] + $loss);
        $event($outside, ['previousScore' => 'unknown'] + $loss);
        // Attempts opened before 013 and first graded before 014 have no regrade event.
        $unmeasured = '{"metrics":{"speedMeasured":false,"correctChars":25}}';
        foreach ([
            ['attempt_submitted', 90, 0, $unmeasured],
            ['deadline_exceeded', 90, 0, $unmeasured],
            ['attempt_submitted', 59, 0, $unmeasured],
            ['attempt_submitted', 120, 0, $unmeasured],
            ['attempt_submitted', 90, 60, '{"metrics":{"speedMeasured":true,"correctChars":25}}'],
            ['attempt_submitted', 90, 0, '{"metrics":{"speedMeasured":false,"correctChars":0}}'],
        ] as [$reason, $minutes, $score, $evaluation]) {
            $submitted = $legacy($score);
            $this->db->createCommand(
                'UPDATE activity.attempts SET evaluation=CAST(:evaluation AS jsonb) WHERE id=CAST(:id AS uuid)',
                [':id' => $submitted, ':evaluation' => $evaluation],
            )->execute();
            $event($submitted, [], $minutes, $reason);
        }
        $before = $this->savedAttempt($zero);
        $summary = $diagnose();
        self::assertSame([
            'regraded' => 4, 'positive_to_zero' => 2, 'still_zero' => 1, 'pass_lost' => 1, 'reset_to_zero' => 1,
            'submitted_without_speed' => 2, 'imported_reset_still_zero' => 0,
        ], $summary);
        self::assertSame($summary, $diagnose());
        self::assertSame($before, $this->savedAttempt($zero));

        $this->db->createCommand(
            "UPDATE activity.module_migrations SET applied_at=now()+interval '1 hour'
             WHERE name='014_typing_observation_history.sql'",
        )->execute();
        self::assertSame(0, $diagnose()['regraded']);

        // An imported score can be lost when resetting a review even outside the 013–014 window.
        $import = function (int $current, mixed $original) use ($event): string {
            $id = $this->importedResult('{}', $current, null, 80, false, 0);
            $event($id, ['previousScore' => $original, 'newScore' => 40], 130, 'manual_review');
            $event($id, ['previousScore' => 40, 'newScore' => 0, 'resetManual' => true], 131);

            return $id;
        };
        $affected = $import(0, 60);
        $event($affected, ['previousScore' => 0, 'newScore' => 0, 'resetManual' => false], 132);
        $import(60, 60); // Already restored.
        $originallyZero = $import(0, 0);
        $event($originallyZero, ['previousScore' => 40, 'newScore' => 30], 132, 'manual_review');
        $event($originallyZero, ['previousScore' => 30, 'newScore' => 0, 'resetManual' => true], 133);
        $import(0, 'unknown');
        $override = $import(0, 60);
        $event($override, ['previousScore' => 0, 'newScore' => 60, 'resetManual' => false], 132);
        $event($override, ['previousScore' => 60, 'newScore' => 0, 'resetManual' => false], 133);
        $event($import(0, 60), ['previousScore' => 0, 'newScore' => 0], 132, 'manual_review');
        $event($outside, ['previousScore' => 40, 'newScore' => 0, 'resetManual' => true], 131);
        $original = $this->savedAttempt($affected);
        self::assertSame(1, $diagnose()['imported_reset_still_zero']);
        self::assertSame(0, $diagnose()['regraded']);
        self::assertSame($original, $this->savedAttempt($affected));
        $this->db->createCommand(
            "UPDATE activity.module_migrations SET applied_at=now() WHERE name='014_typing_observation_history.sql'",
        )->execute();
        self::assertSame([], $this->db->createCommand($sql)->queryAll());
    }

    #[DataProvider('modes')]
    public function testStartedDraftUsesItsExistingServerClockAcrossUpgrade(string $mode): void
    {
        $attempt = $this->speedGoal($mode);
        $id = $attempt['id'];
        $text = mb_substr($attempt['exercise']['promptText'], 0, 50);
        $draft = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $attempt['revision'], 'answers' => ['typedText' => mb_substr($text, 0, 2)],
        ]);
        $this->db->createCommand(
            "UPDATE activity.attempts SET created_at=m.applied_at-interval '2 minutes',
                started_at=m.applied_at-interval '50 seconds', typing_started_at=m.applied_at-interval '15 seconds',
                typing_pause_duration=now()-m.applied_at+interval '5 seconds',
                expires_at=CASE WHEN expires_at IS NOT NULL THEN now()+interval '50 seconds' END
             FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $this->upgradeObservation($id, null);
        $submitted = $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $draft['revision'], 'submission' => ['typedText' => $text, 'elapsedSeconds' => 1],
        ]);
        self::assertEquals(60, $submitted['rawScore']);
        self::assertTrue($submitted['passed']);
        self::assertEquals(10, $submitted['evaluation']['metrics']['elapsedSeconds']);
        self::assertSame(1, $submitted['evaluation']['metrics']['incentiveCurrency']);
        $regrade = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertEquals(60, $regrade['rawScore']);
        self::assertTrue($regrade['passed']);
    }

    public static function importedSummaries(): iterable
    {
        yield 'typing results' => [true];
        yield 'activity metrics without timing fields' => [false];
    }

    #[DataProvider('importedSummaries')]
    public function testImportedResultWithoutKeystrokesSurvivesRegradeAndManualReview(bool $timing): void
    {
        $id = $this->speedGoal()['id'];
        // Migration 002 imports finished Education attempts with aggregate
        // metrics and a client state, which need not contain the typed text.
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=60, max_score=60, percentage=96, passed=true,
                created_at=m.applied_at-interval '2 minutes', started_at=m.applied_at-interval '50 seconds',
                submitted_at=m.applied_at-interval '40 seconds', evaluated_at=m.applied_at-interval '40 seconds',
                answers='{}', source_legacy_type='education_activity_attempt', source_legacy_id=id,
                evaluation='{"metrics":{"wpm":60,"accuracy":96,"durationSeconds":10,"correctChars":50},"passed":true}'
            FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        if (!$timing) {
            $this->db->createCommand(
                "UPDATE activity.attempts SET evaluation=evaluation #- '{metrics,wpm}' #- '{metrics,accuracy}'
                 WHERE id=CAST(:id AS uuid)",
                [':id' => $id],
            )->execute();
        }
        $this->upgradeObservation($id, null);
        $teacher = $this->teacherIdentity();
        $result = $this->engine->regradeAttempt($teacher, $this->org, $id);
        self::assertEquals(60, $result['rawScore']);
        self::assertEquals(96, $result['percentage']);
        self::assertTrue($result['passed']);
        self::assertEquals(50, $result['evaluation']['metrics']['correctChars']);
        foreach (['wpm', 'accuracy'] as $metric) {
            $value = $result['evaluation']['metrics'][$metric];
            self::assertTrue(is_int($value) || is_float($value), $metric . ' must be a JSON number');
        }
        self::assertEquals(60, $result['evaluation']['metrics']['wpm']);
        self::assertEquals(96, $result['evaluation']['metrics']['accuracy']);
        self::assertSame(0, $result['evaluation']['metrics']['incentiveCurrency']);
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => 0]);
        $kept = $this->engine->regradeAttempt($teacher, $this->org, $id);
        self::assertEquals(0, $kept['rawScore']);
        self::assertFalse($kept['passed']);
        $restored = $this->engine->regradeAttempt($teacher, $this->org, $id, ['resetManual' => true]);
        self::assertEquals(60, $restored['rawScore']);
        self::assertEquals(96, $restored['percentage']);
        self::assertTrue($restored['passed']);
    }

    /** Reproduces the columns written by the Education imports of migrations 002 and 004. */
    private function importedResult(string $evaluation, ?int $score, ?int $max, int $accuracy, bool $passed, int $target): string
    {
        $id = $this->speedGoal()['id'];
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=:score, max_score=:max, percentage=:accuracy, passed=:passed,
                created_at=m.applied_at-interval '2 minutes', started_at=m.applied_at-interval '50 seconds',
                submitted_at=m.applied_at-interval '40 seconds', evaluated_at=m.applied_at-interval '40 seconds',
                answers='{}', runtime_config=jsonb_build_object('language','en','targetWpm',CAST(:target AS int)),
                source_legacy_type='education_activity_attempt', source_legacy_id=id, evaluation=CAST(:evaluation AS jsonb)
            FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)
            SQL,
            [
                ':id' => $id, ':score' => $score, ':max' => $max, ':accuracy' => $accuracy, ':passed' => $passed,
                ':target' => $target, ':evaluation' => $evaluation,
            ],
        )->execute();
        $this->upgradeObservation($id, null);

        return $id;
    }

    /** @return array<string, mixed> */
    private function grade(string $id): array
    {
        return array_intersect_key($this->savedAttempt($id), array_flip(['state', 'raw_score', 'max_score', 'percentage', 'passed']));
    }

    public static function reviewedImports(): iterable
    {
        $payload = '{"wpm":60,"accuracy":80,"passed":true}';
        $metrics = '{"metrics":{"wpm":60,"accuracy":%d,"durationSeconds":30,"correctChars":120}}';
        yield 'payload without metrics' => [$payload, null, 80, true, 0, 50];
        yield 'payload without metrics and a higher goal' => [$payload, null, 80, true, 120, 70];
        yield 'metrics below the accuracy threshold' => [sprintf($metrics, 80), 60, 80, true, 0, 50];
        yield 'metrics below the speed goal' => [sprintf($metrics, 96), 60, 96, true, 100, 50];
        yield 'failed result above both thresholds' => [sprintf($metrics, 96), 60, 96, false, 0, 50];
    }

    #[DataProvider('reviewedImports')]
    public function testRegradeKeepsTheManualGradeOfAnImport(
        string $evaluation,
        ?int $max,
        int $accuracy,
        bool $passed,
        int $target,
        int $manual,
    ): void {
        $id = $this->importedResult($evaluation, 60, $max, $accuracy, $passed, $target);
        $teacher = $this->teacherIdentity();
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => $manual]);
        $reviewed = $this->grade($id);
        self::assertEquals($max ?? 100, $reviewed['max_score']);
        foreach ([1, 2] as $_) {
            $result = $this->engine->regradeAttempt($teacher, $this->org, $id);
            self::assertSame($reviewed, $this->grade($id));
            self::assertSame(0, $result['evaluation']['metrics']['incentiveCurrency']);
        }
    }

    #[DataProvider('reviewedImports')]
    public function testResettingManualGradesRestoresTheImportedResult(
        string $evaluation,
        ?int $max,
        int $accuracy,
        bool $passed,
        int $target,
        int $manual,
    ): void {
        $id = $this->importedResult($evaluation, 60, $max, $accuracy, $passed, $target);
        $teacher = $this->teacherIdentity();
        // The second review replaces the first manual grade, not the imported result.
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => $manual]);
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => 10]);
        foreach ([true, false, true] as $reset) {
            $result = $this->engine->regradeAttempt($teacher, $this->org, $id, ['resetManual' => $reset]);
            self::assertEquals(60, $result['rawScore']);
            self::assertEquals($accuracy, $result['percentage']);
            self::assertSame($passed, $result['passed']);
            self::assertEquals(60, $result['evaluation']['metrics']['wpm']);
            self::assertEquals($accuracy, $result['evaluation']['metrics']['accuracy']);
        }
    }

    public function testManualGradeWithoutRecordedOriginalSurvivesRegradeAndReset(): void
    {
        $id = $this->importedResult('{"wpm":60,"accuracy":80,"passed":true}', 60, null, 80, true, 120);
        $teacher = $this->teacherIdentity();
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => 70]);
        $this->db->createCommand('DELETE FROM activity.attempt_events WHERE attempt_id=CAST(:id AS uuid)', [':id' => $id])->execute();
        $reviewed = $this->grade($id);
        foreach ([1, 2] as $_) {
            $this->engine->regradeAttempt($teacher, $this->org, $id);
            self::assertSame($reviewed, $this->grade($id));
        }
        $reset = $this->engine->regradeAttempt($teacher, $this->org, $id, ['resetManual' => true]);
        self::assertEquals(0, $reset['rawScore']);
        self::assertFalse($reset['passed']);
    }

    public function testResetDoesNotCombineAnOriginalPassWithAnotherRecordedSpeed(): void
    {
        $id = $this->importedResult('{"wpm":60,"accuracy":96,"passed":true}', 60, null, 96, true, 0);
        $teacher = $this->teacherIdentity();
        $this->engine->reviewAttempt($teacher, $this->org, $id, ['rawScore' => 50]);
        // Releases before migration 013 recalculated a reset import without its text as zero.
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET raw_score=0, max_score=1, percentage=0, passed=false,
                evaluation='{"metrics":{"wpm":0,"accuracy":0,"elapsedSeconds":1},"manualTotal":false,"passed":false}'
            WHERE id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        $reset = $this->engine->regradeAttempt($teacher, $this->org, $id, ['resetManual' => true]);
        self::assertEquals(0, $reset['rawScore']);
        self::assertFalse($reset['passed']);
    }

    public function testManualGradeRegainsTheScaleOfARestoredSpeed(): void
    {
        $attempt = $this->speedGoal();
        $id = $attempt['id'];
        // Regrading between migrations 013 and 014 removed the speed of a reviewed
        // result and shrank its scale from 60 to the goal of 55.
        $this->db->createCommand(
            <<<'SQL'
            UPDATE activity.attempts SET state='EVALUATED', raw_score=57, max_score=55, percentage=103.64, passed=true,
                created_at=m.applied_at-interval '2 minutes', started_at=m.applied_at-interval '50 seconds',
                typing_started_at=m.applied_at-interval '20 seconds', submitted_at=m.applied_at-interval '10 seconds',
                evaluated_at=now(), reviewer_person_id=participant_person_id,
                answers=jsonb_build_object('typedText',left(draft_state->>'promptText', 50)),
                evaluation='{"metrics":{"speedMeasured":false,"wpm":null,"accuracy":100},"manualTotal":true,"passed":true}'
            FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)
            SQL,
            [':id' => $id],
        )->execute();
        $this->upgradeObservation($id, null);
        $result = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertEquals(57, $result['rawScore']);
        self::assertEquals(60, $result['maxScore']);
        self::assertEquals(95, $result['percentage']);
    }

    public function testOldEmptyAttemptDoesNotMakeANewBulkStartEligible(): void
    {
        $attempt = $this->speedGoal();
        $id = $attempt['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET created_at=m.applied_at-interval '2 minutes', started_at=m.applied_at-interval '50 seconds'
             FROM activity.module_migrations m WHERE m.name='013_observed_typing_start.sql' AND id=CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $this->upgradeObservation($id, false);
        $text = mb_substr($attempt['exercise']['promptText'], 0, 50);
        $draft = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $attempt['revision'], 'answers' => ['typedText' => $text],
        ]);
        $submitted = $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $draft['revision'], 'submission' => ['typedText' => $text, 'elapsedSeconds' => 1],
            'telemetry' => ['speedMeasured' => true, 'wpm' => 600],
        ]);
        self::assertFalse($submitted['evaluation']['metrics']['speedMeasured']);
        self::assertFalse($submitted['passed']);
        self::assertEquals(0, $submitted['rawScore']);
        self::assertSame(0, $submitted['evaluation']['metrics']['incentiveCurrency']);
    }

    public static function migratedDrafts(): iterable
    {
        yield 'timed input' => ['time', ['typedText' => 'a'], true];
        yield 'untimed legacy input' => ['words', ['text' => 'a'], true];
        yield 'no input' => ['time', ['typedText' => ''], false];
    }

    #[DataProvider('migratedDrafts')]
    public function testUpgradeRestoresMissingStartOnlyForDraftsWithInput(string $mode, array $answers, bool $running): void
    {
        $id = $this->start($mode)['id'];
        $this->db->createCommand(
            "UPDATE activity.attempts SET started_at=NULL, created_at=now()-interval '5 seconds',
                expires_at=CASE WHEN :deadline=1 THEN now()+interval '55 seconds' END, answers=CAST(:answers AS jsonb)
             WHERE id=CAST(:id AS uuid)",
            [':id' => $id, ':deadline' => (int) ($running && $mode === 'time'), ':answers' => json_encode($answers, JSON_THROW_ON_ERROR)],
        )->execute();
        $before = $this->savedAttempt($id);
        self::assertNull($before['typing_started_at']);
        $file = dirname(__DIR__, 2) . '/migrations/activity/011_backfill_typing_start.sql';
        self::assertFileExists($file);
        $sql = file_get_contents($file);
        self::assertIsString($sql);
        $this->db->createCommand($sql)->execute();
        $expected = $before;
        if ($running) {
            $expected['typing_started_at'] = $before['created_at'];
        }
        self::assertSame($expected, $this->savedAttempt($id));
        self::assertFalse($this->savedAttempt($id)['typing_first_key_observed']);
        self::assertSame(0, $this->db->createCommand($sql)->execute());
        $fresh = $this->engine->getAttempt($this->actor, $this->org, $id);
        self::assertSame($running ? 'running' : 'waiting', $fresh['typingClock']['state']);
        if ($running) {
            self::assertGreaterThanOrEqual(5000, $fresh['typingClock']['elapsedMs']);
        } else {
            self::assertSame(0, $fresh['typingClock']['elapsedMs']);
        }
    }

    public static function modes(): iterable
    {
        yield 'timed' => ['time'];
        yield 'words' => ['words'];
    }

    #[DataProvider('modes')]
    public function testFirstCharacterAndOnlyExplicitPausesDetermineServerDuration(string $mode): void
    {
        $start = $this->start($mode);
        $id = $start['id'];
        $this->db->createCommand("UPDATE activity.attempts SET started_at = now() - interval '1 hour'
            WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        self::assertNull($start['expiresAt']);
        self::assertSame(['state' => 'waiting', 'elapsedMs' => 0], $start['typingClock']);
        $write = fn(array $change) => $this->engine->saveDraft($this->actor, $this->org, $id, $change);
        $empty = $write(['revision' => $start['revision'], 'answers' => ['typedText' => '']]);
        self::assertSame('waiting', $empty['typingClock']['state']);
        $this->assertActivityError(409, 'typing_not_started', fn() => $write(['revision' => $empty['revision'], 'typingAction' => 'pause']));
        $first = $write(['revision' => $empty['revision'], 'answers' => ['typedText' => 'a']]);
        self::assertSame('running', $first['typingClock']['state']);
        self::assertLessThan(5000, $first['typingClock']['elapsedMs']);
        self::assertSame($mode === 'time', $first['expiresAt'] !== null);
        $this->db->createCommand("UPDATE activity.attempts SET typing_started_at = clock_timestamp() - interval '9 seconds'
            WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        $this->assertActivityError(404, 'attempt_not_found', fn() => $this->engine->saveDraft(
            $this->peer['identity'],
            $this->org,
            $id,
            ['revision' => $first['revision'], 'typingAction' => 'pause'],
        ));
        $pause = $write(['revision' => $first['revision'], 'typingAction' => 'pause']);
        self::assertSame('paused', $pause['typingClock']['state']);
        self::assertGreaterThanOrEqual(9000, $pause['typingClock']['elapsedMs']);
        self::assertNull($pause['expiresAt']);
        $this->db->createCommand("UPDATE activity.attempts SET typing_started_at=typing_started_at-interval '1 hour',
            typing_paused_at=typing_paused_at-interval '1 hour' WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        $fresh = $this->engine->getAttempt($this->actor, $this->org, $id);
        self::assertSame($pause['typingClock'], $fresh['typingClock']);
        self::assertSame('IN_PROGRESS', $fresh['state']);
        $this->assertActivityError(409, 'typing_paused', fn() => $write(['revision' => $pause['revision'], 'answers' => ['typedText' => 'forbidden']]));
        $this->assertActivityError(409, 'typing_paused', fn() => $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $pause['revision'], 'submission' => ['typedText' => 'forbidden'],
        ]));
        $this->assertActivityError(409, 'revision_conflict', fn() => $write(['revision' => $first['revision'], 'typingAction' => 'resume']));
        $this->assertActivityError(422, 'invalid_input', fn() => $write(['revision' => $pause['revision'], 'typingAction' => 'resume', 'answers' => ['typedText' => 'forbidden']]));
        $resume = $write(['revision' => $pause['revision'], 'typingAction' => 'resume']);
        self::assertSame('running', $resume['typingClock']['state']);
        self::assertSame($mode === 'time', $resume['expiresAt'] !== null);
        if ($mode === 'time') {
            self::assertGreaterThan(45, $resume['remainingSeconds']);
            self::assertLessThanOrEqual(52, $resume['remainingSeconds']);
        }
        self::assertSame('a', $this->engine->getAttempt($this->actor, $this->org, $id)['answers']['typedText']);
        $this->db->createCommand("UPDATE activity.attempts SET typing_started_at = now() - typing_pause_duration - interval '13 seconds'
            WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        $result = $this->engine->submitAttempt($this->actor, $this->org, $id, [
            'revision' => $resume['revision'], 'submission' => ['typedText' => 'a', 'elapsedSeconds' => 1],
        ]);
        self::assertSame(13.0, (float) $result['evaluation']['metrics']['elapsedSeconds']);
        $regraded = $this->engine->regradeAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertSame(13.0, (float) $regraded['evaluation']['metrics']['elapsedSeconds']);
    }

    public function testEmptyWorkAndIdleTimeWhileRunningDoNotResetTheDeadline(): void
    {
        $start = $this->start();
        $id = $start['id'];
        $first = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $start['revision'], 'answers' => ['typedText' => 'a'],
        ]);
        $empty = $this->engine->saveDraft($this->actor, $this->org, $id, [
            'revision' => $first['revision'], 'answers' => ['typedText' => ''],
        ]);
        self::assertSame('running', $empty['typingClock']['state']);
        self::assertSame($first['expiresAt'], $empty['expiresAt']);
        $this->db->createCommand("UPDATE activity.attempts SET typing_started_at=now()-interval '61 seconds',
            expires_at=now()-interval '1 second' WHERE id=CAST(:id AS uuid)", [':id' => $id])->execute();
        self::assertTrue($this->container->get(ActivityAttemptRows::class)->expireAttemptIfOverdue($this->org, $id));
        $expired = $this->engine->getAttempt($this->teacherIdentity(), $this->org, $id);
        self::assertSame('EXPIRED', $expired['state']);
        self::assertSame(60.0, (float) $expired['evaluation']['metrics']['elapsedSeconds']);
    }
}
