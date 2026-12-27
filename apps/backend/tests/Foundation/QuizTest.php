<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Shared\Application\HttpError;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class QuizTest extends ActivityEngineFixture
{
    private function startBoard(): array
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $author = $this->teacherIdentity();
        $player = $this->learner['identity'];
        $question = [
            'id' => 'first', 'topic' => 'Numbers', 'points' => 100, 'questionType' => 'single_choice',
            'content' => ['prompt' => 'One plus one', 'options' => [['id' => 'a', 'label' => 'Two'], ['id' => 'b', 'label' => 'Three']]],
            'answerKey' => 'a', 'explanation' => 'One plus one equals two.',
        ];
        $final = [...$question, 'id' => 'last', 'points' => 1000, 'final' => true];
        $quiz = $engine->createActivity($author, $org, [
            'pluginCode' => 'platform-quiz', 'title' => 'Round', 'content' => ['questions' => [$question, $final]],
        ]);
        $this->reject('invalid_quiz_board', fn() => $engine->updateActivity($author, $org, $quiz['id'], [
            'publish' => true, 'content' => ['questions' => [$final]],
        ]));
        $engine->updateActivity($author, $org, $quiz['id'], ['publish' => true]);
        $this->reject('quiz_requires_questions', fn() => $engine->bootstrapPluginActivity($player, $org, 'platform-quiz'));
        $item = $engine->getActivity($player, $org, $quiz['id']);
        self::assertArrayNotHasKey('answerKey', $item['content']['questions'][0]);
        return $engine->startAttempt($player, $org, $quiz['id']);
    }

    public function testExpiredQuizRegradeUsesTheSameCommittedChoicesEveryTime(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $id = $this->startBoard()['id'];
        $draft = ['teams' => ['North', 'South'], 'choices' => []];
        $engine->saveDraft($player, $org, $id, ['revision' => 1, 'answers' => $draft]);
        $draft['choices']['first'] = ['team' => 0, 'optionId' => 'a'];
        $engine->saveDraft($player, $org, $id, ['revision' => 2, 'answers' => $draft]);
        $this->db->createCommand(
            "UPDATE activity.attempts SET expires_at = now() - interval '1 minute' WHERE id = CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        self::assertSame('EXPIRED', $engine->getAttempt($player, $org, $id)['state']);
        self::assertSame(100.0, (float) $this->savedAttempt($id)['raw_score']);
        foreach ([5, 6] as $revision) {
            $regraded = $engine->regradeAttempt($this->teacherIdentity(), $org, $id);
            self::assertSame(100.0, (float) $regraded['rawScore']);
            self::assertSame($revision, $regraded['revision']);
        }
    }

    public function testBoardUsesAuthoringAndLocksEachScoredChoiceAcrossRefresh(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $player = $this->learner['identity'];
        $attempt = $this->startBoard();
        $id = $attempt['id'];
        self::assertArrayNotHasKey('_answerKeys', $attempt['exercise']);
        self::assertTrue($attempt['exercise']['board']['last']['final']);
        self::assertFalse($attempt['quiz']['started']);
        $draft = ['teams' => ['North', 'South'], 'choices' => []];
        $start = $engine->saveDraft($player, $org, $id, ['revision' => 1, 'answers' => $draft]);
        self::assertSame([0, 0], $start['quiz']['scores']);
        $lastChoice = ['team' => 1, 'optionId' => 'a'];
        $this->reject('quiz_final_locked', fn() => $engine->saveDraft($player, $org, $id, [
            'revision' => 2, 'answers' => [...$draft, 'choices' => ['last' => $lastChoice]],
        ]));
        $draft['choices']['first'] = ['team' => 0, 'optionId' => 'b'];
        $response = $engine->saveDraft($player, $org, $id, ['revision' => 2, 'answers' => $draft]);
        self::assertFalse($response['quiz']['played'][0]['correct']);
        self::assertSame($response['quiz'], $engine->getAttempt($player, $org, $id)['quiz']);
        $this->reject('quiz_incomplete', fn() => $engine->submitAttempt($player, $org, $id, [
            'revision' => 3, 'submission' => ['answers' => $draft],
        ]));
        $replay = $draft;
        $replay['choices']['first']['optionId'] = 'a';
        $this->reject('quiz_answer_locked', fn() => $engine->saveDraft($player, $org, $id, [
            'revision' => 3, 'answers' => $replay,
        ]));
        $draft['choices']['last'] = $lastChoice;
        $response = $engine->saveDraft($player, $org, $id, ['revision' => 3, 'answers' => $draft]);
        self::assertSame([0, 1000], $response['quiz']['scores']);
        $submit = ['revision' => 4, 'submission' => ['answers' => $draft], 'idempotencyKey' => $this->id()];
        $finished = $engine->submitAttempt($player, $org, $id, $submit);
        self::assertSame('EVALUATED', $finished['state']);
        self::assertSame(1000.0, (float) $finished['rawScore']);
        self::assertSame(1100.0, (float) $finished['maxScore']);
        self::assertSame($response['quiz'], $finished['quiz']);
        self::assertSame($finished['revision'], $engine->submitAttempt($player, $org, $id, $submit)['revision']);
    }

    private function reject(string $expected, callable $action): void
    {
        try {
            $action();
            self::fail('Expected ' . $expected);
        } catch (HttpError $error) {
            self::assertSame($expected, $error->reason);
        }
    }
}
