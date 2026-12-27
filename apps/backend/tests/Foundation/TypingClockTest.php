<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use PHPUnit\Framework\Attributes\DataProvider;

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
