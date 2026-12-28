<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityOverview;
use App\Education\Application\AchievementService;
use App\Education\Application\EducationStore;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class AchievementTest extends ActivityEngineFixture
{
    private AchievementService $achievements;

    protected function setUp(): void
    {
        parent::setUp();
        $this->achievements = $this->container->get(AchievementService::class);
    }

    public function testLogicHistoryCountsMissedRoundsRatherThanShowingAnEmptyErrorCount(): void
    {
        $started = $this->startActivity('platform-logic');
        $id = $started['attempt']['id'];
        $answers = array_slice($this->correctLogicAnswers($id), 0, 3, true);
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $id);
        $progress = $this->achievements->progressForStudent($this->teacher->organizationId, $this->learner['id']);
        $rounds = $progress['logic']['history'][0];
        self::assertSame(3, $rounds['correctAnswers']);
        self::assertSame(5, $rounds['totalRounds']);
        self::assertSame(2, $rounds['errors']);
    }

    public function testOnlyPublishedAndEvaluatedExpiredAttemptsReachStudentAndParentTotals(): void
    {
        $result = $this->finishTyping(25);
        $id = $result['attemptId'];
        $org = $this->teacher->organizationId;
        $person = $this->learner['personId'];
        $overview = $this->container->get(ActivityOverview::class);
        $totals = fn(): array => $this->achievements->progressForStudent($org, $this->learner['id'])['typing'];
        $published = fn(): array => array_column([...$overview->publishedResults($org, $person)], 'id');
        $expected = $totals();
        self::assertSame(1, $expected['attempts']);
        self::assertSame([$id], $published());
        $this->db->createCommand(
            "UPDATE activity.attempts SET state='EXPIRED' WHERE id=:id",
            [':id' => $id],
        )->execute();
        self::assertSame($expected, $totals());
        self::assertSame([$id], $published());
        self::assertSame([], [...$overview->publishedResults($this->outsider->organizationId, $person)]);
        $this->db->createCommand('UPDATE activity.attempts SET evaluated_at=NULL WHERE id=:id', [':id' => $id])->execute();
        self::assertSame(0, $totals()['attempts']);
        self::assertSame([], $published());
        $this->db->createCommand(
            'UPDATE activity.attempts SET evaluated_at=now(), results_published_at=NULL WHERE id=:id',
            [':id' => $id],
        )->execute();
        self::assertSame(0, $totals()['attempts']);
        self::assertSame([], $published());
    }

    public function testIncompleteLogicMetricsDoNotHideOtherChartsOrInventMissedRounds(): void
    {
        $typed = $this->finishTyping(25);
        $started = $this->startActivity('platform-logic', ['language' => 'ru']);
        $id = $started['attempt']['id'];
        $answers = array_slice($this->correctLogicAnswers($id), 0, 3, true);
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $id);
        $org = $this->teacher->organizationId;
        $progress = fn() => $this->achievements->progressForStudent($org, $this->learner['id']);

        // An imported result can retain the original round score, language and accuracy but no per-round metrics.
        $this->db->createCommand(
            "UPDATE activity.attempts SET evaluation=jsonb_build_object('metrics','{}'::jsonb),
                    source_legacy_type='education_activity_attempt', source_legacy_id=id WHERE id=CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        $complete = $progress();
        $entry = $complete['logic']['history'][0];
        self::assertSame('ru', $entry['language']);
        self::assertSame(3, $entry['correctAnswers']);
        self::assertSame(5, $entry['totalRounds']);
        self::assertSame(2, $entry['errors']);
        self::assertSame(60.0, $entry['accuracy']);
        self::assertFalse($complete['logicHistoryIncomplete']);
        $store = $this->container->get(EducationStore::class);
        $groupHistory = fn() => $store->groupActivityResults($this->teacher, $this->group['id'], 'platform-logic', 0);
        $matching = fn(array $rows) => array_column($rows, null, 'id')[$id];
        $learnerHistory = fn() => $store->studentAttempts($this->learner['scope'], 0, publishedOnly: true);
        foreach ([$groupHistory(), $learnerHistory()] as $rows) {
            self::assertSame(3, $matching($rows)['correctAnswers']);
            self::assertSame(5, $matching($rows)['totalRounds']);
        }

        $this->db->createCommand(
            'UPDATE activity.attempts SET reviewer_person_id=CAST(:reviewer AS uuid), raw_score=5, percentage=100
              WHERE id=CAST(:id AS uuid)',
            [':id' => $id, ':reviewer' => $this->teacher->personId],
        )->execute();
        $incomplete = $progress();
        self::assertSame(1, $incomplete['logic']['attempts']);
        self::assertSame(5, $incomplete['logic']['bestScore']);
        self::assertSame([], $incomplete['logic']['history']);
        self::assertTrue($incomplete['logicHistoryIncomplete']);
        foreach ([$groupHistory(), $learnerHistory()] as $rows) {
            self::assertNull($matching($rows)['correctAnswers']);
            self::assertNull($matching($rows)['totalRounds']);
        }
        self::assertSame($typed['attemptId'], $incomplete['typing']['history'][0]['attemptId']);
        $hidden = $this->achievements->progressForStudent($org, $this->learner['id'], allowed: fn($type, $key) => $key !== $id);
        self::assertFalse($hidden['logicHistoryIncomplete']);
        self::assertSame(0, $hidden['logic']['attempts']);
    }

    public function testProgressFiltersAllAttemptsBeforeLimitingHistory(): void
    {
        $first = $this->finishTyping(25);
        $this->db->createCommand(
            "INSERT INTO activity.attempts(organization_id,activity_id,version_id,participant_person_id,participant_account_id,
                                          state,started_at,submitted_at,evaluated_at,results_published_at,evaluation)
             SELECT organization_id,activity_id,version_id,participant_person_id,participant_account_id,
                    'EVALUATED',now(),now(),now() + n * interval '1 second',now(),
                    jsonb_build_object('metrics',jsonb_build_object('wpm',1,'accuracy',50))
             FROM activity.attempts CROSS JOIN generate_series(1,502) n WHERE id=CAST(:id AS uuid)",
            [':id' => $first['attemptId']],
        )->execute();
        $progress = fn(?callable $allowed) => $this->achievements->progressForStudent(
            $this->teacher->organizationId,
            $this->learner['id'],
            allowed: $allowed,
        );
        $all = $progress(null);
        self::assertSame(503, $all['typing']['attempts']);
        self::assertCount(500, $all['typing']['history']);
        self::assertTrue($all['historyTruncated']);
        self::assertSame(50.1, $all['typing']['averageAccuracy']);
        self::assertGreaterThan(1, $all['typing']['bestWpm']);
        $onlyFirst = $progress(fn(string $type, string $id): bool => $id === $first['attemptId']);
        self::assertSame(1, $onlyFirst['typing']['attempts']);
        self::assertFalse($onlyFirst['historyTruncated']);
        self::assertSame($first['attemptId'], $onlyFirst['typing']['history'][0]['attemptId']);
    }

    public function testSixRulesAreServerConfirmedReplaySafeAndReadScoped(): void
    {
        self::assertSame([], $this->activeCodes());
        $first = $this->finishTyping(25);
        self::assertContains('first-training', $this->activeCodes());
        self::assertContains('typing-accuracy', $this->activeCodes());
        self::assertNotContains('personal-best', $this->activeCodes(), 'A first result is a baseline, not an improvement.');
        $this->finishTyping(50);
        self::assertContains('personal-best', $this->activeCodes());
        $this->finishLogic();
        self::assertContains('first-logic', $this->activeCodes());
        self::assertContains('successful-streak', $this->activeCodes());

        $assignment = $this->publish();
        $this->answer($assignment['id']);
        $answer = $this->submit($assignment['id']);
        $submission = $answer['submission'];
        $this->homework->write('review', $this->teacher, ['version' => $submission['version'],
            'idempotencyKey' => $this->id(), 'decision' => 'accepted', 'resultStatus' => 'mastered'], $submission['id']);
        self::assertContains('first-homework', $this->activeCodes());
        self::assertCount(6, $this->activeCodes());
        $before = $this->unlockRows();
        $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        $this->achievements->recordHomework($this->teacher, $submission['id']);
        self::assertSame($before, $this->unlockRows());
        self::assertSame(1, $this->rowCount('achievement_events', 'source_id', $first['attemptId']));
        $mine = $this->education->read('student_achievements', $this->learner['scope'], []);
        $awards = array_column($mine['items'], null, 'code');
        self::assertArrayHasKey('first-training', $awards);
        $training = $awards['first-training'];
        self::assertNotEmpty($training['id']);
        self::assertMatchesRegularExpression('/^\d{4}-\d{2}-\d{2}T/', $training['unlockedAt']);
        self::assertSame('attempt', $training['sourceType']);
        self::assertSame($first['attemptId'], $training['sourceId']);
        self::assertSame([], $this->activeCodes($this->peer['id']));
        $peer = $this->education->read('student_achievements', $this->peer['scope'], []);
        self::assertNotSame($mine, $peer, 'Another student must not receive the current learner unlocks.');
    }

    public function testUnfinishedAndForeignAttemptCannotCreateEvidenceOrAwards(): void
    {
        $started = $this->startActivity('platform-logic');
        $this->rejection(409, fn() => $this->achievements->recordAttempt($this->learner['scope'], $started['attempt']['id']));
        self::assertSame(0, $this->rowCount('achievement_events', 'source_id', $started['attempt']['id']));
        self::assertSame([], $this->activeCodes());
        $foreign = $this->finishTyping(scope: $this->peer['scope']);
        $this->rejection([403,404], fn() => $this->achievements->recordAttempt($this->learner['scope'], $foreign['attemptId']));
        self::assertSame([], $this->activeCodes());
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.achievement_events WHERE student_id=CAST(:student AS uuid) AND source_id=CAST(:source AS uuid)',
            [':student' => $this->learner['id'], ':source' => $foreign['attemptId']],
        )->queryScalar());
    }

    public function testRuleVersionDoesNotRewritePreviousAwardAndNewVersionHasItsOwnIdentity(): void
    {
        $first = $this->finishTyping();
        $old = $this->unlockRows();
        $definition = $this->db->createCommand("INSERT INTO education.achievement_definitions(code,rule_version,name,description,rule,enabled) SELECT code,rule_version+100,name,description,rule,enabled FROM education.achievement_definitions WHERE code='first-training' AND rule_version=1 RETURNING id::text")->queryScalar();
        self::assertIsString($definition);
        self::assertSame($old, $this->unlockRows(), 'Changing a rule is not an implicit historical backfill.');
        $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        $rows = $this->unlockRows();
        foreach ($old as $row) {
            self::assertContains($row, $rows, 'A new rule version silently rewrote an old unlock.');
        }
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.achievement_unlocks WHERE student_id=CAST(:student AS uuid) AND definition_id=CAST(:definition AS uuid)',
            [':student' => $this->learner['id'], ':definition' => $definition],
        )->queryScalar());
        $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        self::assertSame($rows, $this->unlockRows());
    }

    public function testRevokedSourceRetractsDependentAwardsButPreservesAuditAndRemainingEvidence(): void
    {
        $first = $this->finishTyping(25);
        self::assertContains('first-training', $this->activeCodes());
        $this->education->write('revoke_activity_attempt', $this->teacher, [], $first['attemptId']);
        self::assertSame([], $this->activeCodes());
        self::assertNotEmpty($this->unlockRows(), 'Revoked unlocks must retain the audit record.');
        foreach ($this->unlockRows() as $row) {
            self::assertNotNull($row['revoked_at']);
        }
        $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        self::assertSame([], $this->activeCodes(), 'Replaying a revoked result restored an invalid award.');
        $this->finishTyping(30);
        self::assertContains('first-training', $this->activeCodes());
        self::assertContains('typing-accuracy', $this->activeCodes());
        self::assertNotContains('personal-best', $this->activeCodes(), 'A revoked baseline cannot be used for a new personal record.');
    }

    public function testConfirmedHomeworkCorrectionRetractsItsAwardAndReplayedOldDecisionCannotRestoreIt(): void
    {
        $assignment = $this->publish();
        $this->answer($assignment['id']);
        $submission = $this->submit($assignment['id'])['submission'];
        $accepted = $this->homework->write('review', $this->teacher, ['version' => $submission['version'],
            'idempotencyKey' => $this->id(), 'decision' => 'accepted', 'resultStatus' => 'mastered'], $submission['id']);
        self::assertContains('first-homework', $this->activeCodes());
        // Homework's immutable one-review-per-version policy is preserved. A later module-authorized
        // source withdrawal must nevertheless retract awards, and cannot be undone by replaying an event.
        $this->rejection(409, fn() => $this->homework->write('review', $this->teacher, ['version' => $accepted['submission']['version'],
            'idempotencyKey' => $this->id(), 'decision' => 'returned', 'comment' => 'Corrected after review.'], $submission['id']));
        $this->db->createCommand(
            "UPDATE education.homework_submissions SET state='RETURNED' WHERE id=CAST(:id AS uuid)",
            [':id' => $submission['id']],
        )->execute();
        $this->achievements->recordHomework($this->teacher, $submission['id']);
        self::assertNotContains('first-homework', $this->activeCodes());
        $this->achievements->recordHomework($this->teacher, $submission['id']);
        self::assertNotContains('first-homework', $this->activeCodes());
    }

    public function testProgressRecalculatesFromConfirmedEvidenceAndPersonalBestIsComparable(): void
    {
        $this->finishTyping(25);
        $this->finishTyping(30, ['language' => 'ru']);
        self::assertNotContains('personal-best', $this->activeCodes(), 'Different languages are separate record categories.');
        $this->finishTyping(40, ['mode' => 'numbers']);
        self::assertNotContains('personal-best', $this->activeCodes(), 'Different exercise modes are separate record categories.');
        $this->finishTyping(25);
        self::assertNotContains('personal-best', $this->activeCodes(), 'Equal scores cannot improve a record.');
        $this->finishTyping(40);
        self::assertContains('personal-best', $this->activeCodes());
        $before = $this->education->read('student_activity_progress', $this->learner['scope'], []);
        $unfinished = $this->startActivity();
        $this->rejection(409, fn() => $this->achievements->recordAttempt($this->learner['scope'], $unfinished['attempt']['id']));
        self::assertSame($before, $this->education->read('student_activity_progress', $this->learner['scope'], []));
    }

    public function testDatabaseEnforcesSingleUnlockAndSingleSourceIdentity(): void
    {
        $first = $this->finishTyping();
        $constraints = $this->db->createCommand("SELECT tablename,indexdef FROM pg_indexes WHERE schemaname='education' AND tablename IN ('achievement_unlocks','achievement_events')")->queryAll();
        $unique = array_filter($constraints, static fn(array $row): bool => str_contains($row['indexdef'], 'UNIQUE'));
        self::assertNotEmpty(array_filter($unique, static fn(array $row): bool => $row['tablename'] === 'achievement_unlocks' && str_contains($row['indexdef'], '(organization_id, student_id, definition_id)')));
        self::assertNotEmpty(array_filter($unique, static fn(array $row): bool => $row['tablename'] === 'achievement_events' && str_contains($row['indexdef'], '(organization_id, student_id, source_type, source_id)')));
        for ($i = 0; $i < 5; $i++) {
            $this->achievements->recordAttempt($this->learner['scope'], $first['attemptId']);
        }
        self::assertSame(1, $this->rowCount('achievement_events', 'source_id', $first['attemptId']));
        self::assertCount(count(array_unique($this->activeCodes())), $this->activeCodes());
        // The HTTP smoke sends actual simultaneous finishes; these DB constraints are its race backstop.
    }

    private function activeCodes(?string $student = null): array
    {
        return $this->db->createCommand(
            'SELECT d.code FROM education.achievement_unlocks u JOIN education.achievement_definitions d ON d.id=u.definition_id WHERE u.organization_id=CAST(:org AS uuid) AND u.student_id=CAST(:student AS uuid) AND u.revoked_at IS NULL ORDER BY d.code',
            [':org' => $this->teacher->organizationId, ':student' => $student ?? $this->learner['id']],
        )->queryColumn();
    }

    private function unlockRows(): array
    {
        return $this->db->createCommand('SELECT id::text,definition_id::text,source_event_id::text,unlocked_at,revoked_at FROM education.achievement_unlocks WHERE student_id=CAST(:id AS uuid) ORDER BY id', [':id' => $this->learner['id']])->queryAll();
    }
}
