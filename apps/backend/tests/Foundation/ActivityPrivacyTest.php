<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityPrivacyService;
use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Education\Infrastructure\PersonalDataContributor;
use App\Education\Infrastructure\WorkspaceErasureHandler;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

require_once __DIR__ . '/ActivityPrivacyFixture.php';
require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityPrivacyTest extends ActivityEngineFixture
{
    public function testImportedParticipantDataMergesOnceAndNeverBelongsToTheOperatorAccount(): void
    {
        $id = $this->importedTypingAttempt();
        $peer = $this->startActivity(scope: $this->peer['scope'])['attempt']['id'];
        $before = $this->attemptSnapshot($peer);
        $operator = $this->privacyRecords($this->teacher->personId, $this->teacher->accountId);
        self::assertNotContains($id, array_column($operator, 'id'));
        self::assertNotContains($id, array_column($operator, 'attemptId'));

        $this->applyPrivacyHistory();
        $first = $this->attemptSnapshot($id);
        $this->applyPrivacyHistory();
        self::assertSame($first, $this->attemptSnapshot($id));
        self::assertNull($first['participant_account_id']);
        self::assertSame(45, $first['evaluation']['metrics']['wpm'], 'Keep an updated canonical value');
        self::assertSame('en', $first['evaluation']['metrics']['language']);
        self::assertSame(18, $first['evaluation']['metrics']['correctChars']);
        self::assertTrue($first['passed']);
        self::assertSame(1, $this->rowCount('typing_results', 'attempt_id', $id));

        $person = $this->learner['personId'];
        $records = $this->privacyRecords($person, $this->learner['accountId']);
        self::assertSame([$id], array_column(array_filter($records, static fn(array $r): bool => $r['type'] === 'activity_attempt'), 'id'));
        self::assertSame([$id], array_column(array_filter($records, static fn(array $r): bool => $r['type'] === 'activity_result'), 'attemptId'));
        $json = json_encode($records, JSON_THROW_ON_ERROR);
        self::assertStringContainsString('student-input', $json);
        self::assertStringNotContainsString('private-key', $json);
        self::assertStringNotContainsString($peer, $json);

        $eraser = $this->container->get(WorkspaceErasureHandler::class);
        $item = $this->id();
        self::assertSame('deleted', $eraser->execute($person, $person, 'delete', $item));
        self::assertSame('deleted', $eraser->reconcile($item));
        ActivityPrivacyFixture::eraseAttempts($this->container, $person, $this->teacher->accountId);
        self::assertSame(0, $this->rowCount('activity_attempts', 'id', $id));
        self::assertSame(0, $this->rowCount('typing_results', 'attempt_id', $id));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.attempt_events WHERE attempt_id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar());
        self::assertSame($before, $this->attemptSnapshot($peer));
        $this->applyPrivacyHistory();
        self::assertSame([], $this->privacyRecords($person, $this->learner['accountId']));
    }

    public function testRevokedLogicHistoryKeepsConfirmedMetricsAndExactRevocation(): void
    {
        $id = $this->startActivity('platform-logic')['attempt']['id'];
        $this->db->createCommand(<<<'SQL'
            WITH legacy AS (
                INSERT INTO education.activity_attempts
                    (id, organization_id, student_id, account_id, activity_id, status, finished_at, revoked_at)
                SELECT CAST(:id AS uuid), CAST(:org AS uuid), CAST(:student AS uuid), CAST(:account AS uuid),
                       id, 'finished', now(), now() + interval '1 hour'
                FROM education.activity_definitions WHERE code = 'platform-logic'
                RETURNING id, organization_id, student_id
            ), result AS (
                INSERT INTO education.activity_results
                    (attempt_id, organization_id, student_id, type, version, request_hash, metrics, passed)
                SELECT id, organization_id, student_id, 'logic', 1, repeat('a', 64), '{"elapsedSeconds":55}', true FROM legacy
                RETURNING attempt_id, organization_id, student_id
            )
            INSERT INTO education.logic_results
                (attempt_id, organization_id, student_id, correct_answers, total_rounds, score, accuracy)
            SELECT attempt_id, organization_id, student_id, 4, 5, 800, 80 FROM result
            SQL, [
            ':id' => $id,
            ':org' => $this->teacher->organizationId,
            ':student' => $this->learner['id'],
            ':account' => $this->learner['accountId'],
        ])->execute();
        $this->db->createCommand(<<<'SQL'
            UPDATE activity.attempts SET state = 'INVALIDATED', source_legacy_id = id,
                source_legacy_type = 'education_activity_attempt', updated_at = now()
            WHERE id = CAST(:id AS uuid)
            SQL, [':id' => $id])->execute();
        $this->applyPrivacyHistory();
        $snapshot = $this->attemptSnapshot($id);
        self::assertSame(800, $snapshot['evaluation']['metrics']['score']);
        self::assertSame(55, $snapshot['evaluation']['metrics']['elapsedSeconds']);
        self::assertSame($this->learner['accountId'], $snapshot['participant_account_id']);
        $person = $this->learner['personId'];
        $records = $this->privacyRecords($person, $this->learner['accountId']);
        self::assertSame([], array_column($records, 'attemptId'));
        self::assertSame(
            [$this->db->createCommand(
                'SELECT revoked_at::text FROM education.activity_attempts WHERE id = CAST(:id AS uuid)',
                [':id' => $id],
            )->queryScalar()],
            array_column(array_filter($records, static fn(array $r): bool => $r['type'] === 'activity_attempt'), 'revokedAt'),
        );
        $this->container->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $this->id());
        ActivityPrivacyFixture::eraseAttempts($this->container, $person, $this->teacher->accountId);
        self::assertSame(0, $this->rowCount('logic_results', 'attempt_id', $id));
        self::assertSame(0, $this->rowCount('activity_results', 'attempt_id', $id));
    }

    public function testPairedAssessmentSourcesExportAndEraseExactlyOneCanonicalAttempt(): void
    {
        $org = $this->teacher->organizationId;
        $person = $this->learner['personId'];
        $account = $this->learner['accountId'];
        $author = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], 'en-US', 'UTC');
        $engine = $this->container->get(ActivityEngineService::class);
        $assessment = $engine->createActivity($author, $org, [
            'title' => 'Imported assessment',
            'pluginCode' => 'platform-assessment',
            'publish' => true,
            'content' => ['questions' => [['id' => 'q', 'type' => 'true_false', 'prompt' => 'True?', 'answerKey' => true, 'points' => 1]]],
        ]);
        $id = $this->id();
        $this->db->createCommand(<<<'SQL'
            WITH original AS (
                INSERT INTO education.assessments (id, organization_id, author_person_id, title, status)
                SELECT id, organization_id, author_person_id, title, status FROM activity.items WHERE id = CAST(:item AS uuid)
                RETURNING id, organization_id
            ), version AS (
                INSERT INTO education.assessment_versions (id, assessment_id, title, version_number)
                SELECT v.id, v.activity_id, v.title, v.version_number FROM activity.versions v JOIN original o ON v.activity_id = o.id
                RETURNING id, assessment_id
            ), assessment AS (
                INSERT INTO education.assessment_attempts
                    (id, organization_id, student_id, version_id, state, submitted_at, answers)
                SELECT CAST(:attempt AS uuid), o.organization_id, CAST(:student AS uuid), v.id, 'EVALUATED', now(), '{"q":false}'
                FROM version v JOIN original o ON o.id = v.assessment_id
                RETURNING *
            ), companion AS (
                INSERT INTO education.activity_attempts
                    (id, organization_id, student_id, account_id, activity_id, status, started_at, finished_at)
                SELECT a.id, a.organization_id, a.student_id, CAST(:account AS uuid), d.id, 'finished', a.started_at, a.submitted_at
                FROM assessment a JOIN education.activity_definitions d ON d.code = 'platform-assessment'
                RETURNING id
            )
            INSERT INTO activity.attempts
                (id, activity_id, version_id, organization_id, participant_person_id, participant_account_id, state,
                 started_at, submitted_at, evaluated_at, results_published_at, answers, source_legacy_type, source_legacy_id)
            SELECT a.id, CAST(:item AS uuid), a.version_id, a.organization_id, CAST(:person AS uuid), CAST(:account AS uuid),
                   a.state, a.started_at, a.submitted_at, a.submitted_at, a.submitted_at, a.answers, 'education_assessment_attempt', a.id
            FROM assessment a JOIN companion c ON c.id = a.id
            SQL, [
            ':item' => $assessment['id'],
            ':attempt' => $id,
            ':student' => $this->learner['id'],
            ':account' => $account,
            ':person' => $person,
        ])->execute();
        $before = $this->attemptSnapshot($id);
        $this->applyPrivacyHistory();
        self::assertSame($before, $this->attemptSnapshot($id));
        $records = $this->privacyRecords($person, $account);
        self::assertSame([$id], array_column($records, 'attemptId'));
        self::assertSame([$id], array_column(array_filter($records, static fn(array $r): bool => $r['type'] === 'activity_attempt'), 'id'));
        self::assertStringNotContainsString('answerKey', json_encode($records, JSON_THROW_ON_ERROR));

        $this->container->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $this->id());
        ActivityPrivacyFixture::eraseAttempts($this->container, $person, $this->teacher->accountId);
        self::assertSame(0, $this->rowCount('activity_attempts', 'id', $id));
        self::assertSame(0, $this->rowCount('assessment_attempts', 'id', $id));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.attempts WHERE id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar());
    }

    public function testPrivacyHistoryRejectsCrossStudentResultsBeforeTouchingAttempts(): void
    {
        $id = $this->importedTypingAttempt();
        $before = $this->attemptSnapshot($id);
        $this->db->createCommand(
            'UPDATE education.typing_results SET student_id = CAST(:other AS uuid) WHERE attempt_id = CAST(:id AS uuid)',
            [':other' => $this->peer['id'], ':id' => $id],
        )->execute();
        $savepoint = $this->db->beginTransaction();
        try {
            $this->applyPrivacyHistory();
            self::fail('A mismatched student must stop the import');
        } catch (\PDOException $error) {
            self::assertStringContainsString('reconcile Activity result ownership', $error->getMessage());
        } finally {
            $savepoint->rollBack();
        }
        self::assertSame($before, $this->attemptSnapshot($id));
    }

    private function importedTypingAttempt(): string
    {
        $id = $this->startActivity()['attempt']['id'];
        $this->db->createCommand(<<<'SQL'
            INSERT INTO education.activity_attempts
                (id, organization_id, student_id, account_id, activity_id, status, finished_at, client_state, exercise_payload)
            SELECT CAST(:id AS uuid), CAST(:org AS uuid), CAST(:student AS uuid), CAST(:account AS uuid), id,
                   'finished', now(), '{"typed":"student-input"}', '{"answerKey":"private-key"}'
            FROM education.activity_definitions WHERE code = 'platform-typing'
            SQL, [
            ':id' => $id,
            ':org' => $this->teacher->organizationId,
            ':student' => $this->learner['id'],
            ':account' => $this->teacher->accountId,
        ])->execute();
        $this->db->createCommand(<<<'SQL'
            INSERT INTO education.typing_results
                (attempt_id, organization_id, student_id, duration_seconds, language, keystrokes, correct_chars, errors, wpm, accuracy)
            SELECT id, organization_id, student_id, 15, 'en', 20, 18, 2, 42, 90
            FROM education.activity_attempts WHERE id = CAST(:id AS uuid)
            SQL, [':id' => $id])->execute();
        $this->db->createCommand(<<<'SQL'
            UPDATE activity.attempts a SET state = 'EVALUATED', source_legacy_id = a.id,
                source_legacy_type = 'education_activity_attempt', participant_account_id = e.account_id,
                answers = e.client_state, draft_state = e.exercise_payload, evaluation = '{"metrics":{"wpm":45}}'
            FROM education.activity_attempts e WHERE a.id = e.id AND e.id = CAST(:id AS uuid)
            SQL, [':id' => $id])->execute();
        return $id;
    }

    private function applyPrivacyHistory(): void
    {
        self::assertInstanceOf(PdoConnectionInterface::class, $this->db);
        $sql = file_get_contents(dirname(__DIR__, 2) . '/migrations/education/034_activity_privacy_history.sql');
        self::assertIsString($sql);
        $this->db->getActivePdo()->exec($sql);
    }

    private function attemptSnapshot(string $id): array
    {
        $json = $this->db->createCommand(
            'SELECT to_jsonb(a)::text FROM activity.attempts a WHERE a.id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar();
        self::assertIsString($json);
        return json_decode($json, true, flags: JSON_THROW_ON_ERROR);
    }

    private function privacyRecords(string $person, string $account): array
    {
        $context = new PersonalDataExportContext($person, $this->id(), $person, $account, null, $this->clock->now());
        return [
            ...$this->container->get(PersonalDataContributor::class)->collect($context)->records,
            ...$this->container->get(ActivityPrivacyService::class)->collect($context)->records,
        ];
    }
}
