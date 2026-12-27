<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Education\Application\Scope;
use App\Shared\Application\HttpError;

require_once __DIR__ . '/HomeworkFixture.php';
require_once __DIR__ . '/ObservedTyping.php';

/** Independent QA fixtures exercise the production service and real guarded PostgreSQL. */
abstract class ActivityEngineFixture extends HomeworkFixture
{
    use ObservedTyping;

    protected function grantModuleManagement(): string
    {
        return (string) $this->db->createCommand(
            "WITH extra AS (
                INSERT INTO core.roles(code,name) VALUES(:code,'Organization manager') RETURNING id
             ), grants AS (
                INSERT INTO core.role_permissions(role_id,permission_id) SELECT extra.id,p.id FROM extra CROSS JOIN core.permissions p
                WHERE p.code='core.organizations.manage'
             )
             INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:account AS uuid),id FROM extra RETURNING role_id::text",
            [':code' => 'test.activity.manager.' . bin2hex(random_bytes(6)), ':account' => $this->teacher->accountId],
        )->queryScalar();
    }

    protected function teacherIdentity(?Scope $scope = null): AuthenticatedIdentity
    {
        $scope ??= $this->teacher;
        return new AuthenticatedIdentity($scope->accountId, $scope->personId, $this->id(), [], [], 'en-US', 'UTC');
    }

    protected function assertActivityError(int $status, string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected rejection: ' . $reason);
        } catch (HttpError $error) {
            self::assertSame($reason, $error->reason);
            self::assertSame($status, $error->status);
        }
    }

    protected function startActivity(string $code = 'platform-typing', array $config = [], ?Scope $scope = null): array
    {
        $defaults = $code === 'platform-typing'
            ? ['language' => 'en', 'timeLimitSeconds' => 15]
            : ['language' => 'en', 'difficulty' => 1, 'rounds' => 5];

        return $this->education->write('student_start_attempt', $scope ?? $this->learner['scope'], array_replace($defaults, $config), $code);
    }

    protected function finishTyping(int $characters = 25, array $config = [], ?Scope $scope = null): array
    {
        $scope ??= $this->learner['scope'];
        $started = $this->startActivity(config: $config, scope: $scope);
        $text = (string) ($started['exercise']['text'] ?? $started['exercise']['promptText'] ?? '');
        $duration = (int) ($started['exercise']['timeLimitSeconds'] ?? 15);
        $this->observeTypingStart($this->education, $scope, $started['attempt']['id'], $text, $duration);

        return $this->education->write('student_finish_attempt', $scope, [
            'typed' => mb_substr($text, 0, $characters, 'UTF-8'),
            'elapsedSeconds' => $duration,
        ], $started['attempt']['id']);
    }

    protected function savedAttempt(string $id): array
    {
        $row = $this->db->createCommand('SELECT * FROM activity.attempts WHERE id=CAST(:id AS uuid)', [':id' => $id])->queryOne();
        self::assertIsArray($row);

        return $row;
    }

    /** Read the private server snapshot only in test code, never from a public DTO. */
    protected function correctLogicAnswers(string $id): array
    {
        $payload = json_decode((string) $this->savedAttempt($id)['draft_state'], true, flags: JSON_THROW_ON_ERROR);
        $answers = [];
        foreach (($payload['_answerKey'] ?? []) as $roundId => $expected) {
            $answers[(string) $roundId] = (string) $expected;
        }

        return $answers;
    }

    protected function finishLogic(?Scope $scope = null): array
    {
        $scope ??= $this->learner['scope'];
        $started = $this->startActivity('platform-logic', scope: $scope);

        return $this->education->write(
            'student_finish_attempt',
            $scope,
            ['answers' => $this->correctLogicAnswers($started['attempt']['id'])],
            $started['attempt']['id'],
        );
    }

    protected function assertNoSolutions(array $dto): void
    {
        array_walk_recursive($dto, static function (mixed $value, string|int $key): void {
            self::assertNotContains(
                $key,
                ['correctOptionId', 'explanation', 'exercise_private', 'correctAnswer', 'solution', '_answerKey', '_explanations'],
                'Public unfinished attempt leaks a solution.',
            );
        });
    }
}
