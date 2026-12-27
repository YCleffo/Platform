<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Plugins;

use App\Activity\Application\ActivityPayload;
use App\Activity\Application\ActivityPluginInterface;
use App\Shared\Application\HttpError;

/** A themed board uses the Assessment question model and its server-side scoring. */
final readonly class QuizActivityPlugin implements ActivityPluginInterface
{
    public const CODE = 'platform-quiz';

    public function __construct(private AssessmentActivityPlugin $assessment) {}

    public function code(): string
    {
        return self::CODE;
    }

    public function version(): int
    {
        return 1;
    }

    public function title(): string
    {
        return 'Quiz';
    }

    public function category(): string
    {
        return 'quiz';
    }

    public function capabilities(): array
    {
        return ['supportsDrafts', 'supportsPractice', 'supportsTimer'];
    }

    public function configSchema(): array
    {
        return [
            'shuffleOptions' => ['type' => 'boolean', 'default' => true],
            'timeLimitSeconds' => $this->assessment->configSchema()['timeLimitSeconds'],
            'passingScorePercent' => $this->assessment->configSchema()['passingScorePercent'],
        ];
    }

    public function defaultConfig(): array
    {
        return ['shuffleOptions' => true, 'revealAnswersPolicy' => 'immediate', 'openPractice' => true];
    }

    public function safeParticipantConfigKeys(): array
    {
        return [];
    }

    /** @param array<array-key, mixed> $questions */
    public static function validateQuestions(array $questions): void
    {
        if (!array_is_list($questions) || count($questions) > 100) {
            throw new HttpError(422, 'invalid_quiz_board');
        }
        $topics = [];
        $final = false;
        foreach ($questions as $question) {
            $q = ActivityPayload::assoc($question);
            $content = ActivityPayload::assoc($q['content'] ?? null);
            $id = $q['id'] ?? null;
            $topic = $q['topic'] ?? '';
            $isFinal = $q['final'] ?? false;
            $points = $q['points'] ?? null;
            $options = $content['options'] ?? null;
            if (($q['questionType'] ?? null) !== 'single_choice'
                || !is_string($id) || !preg_match('/\A[a-zA-Z][a-zA-Z0-9_-]{0,95}\z/', $id)
                || !is_string($topic) || mb_strlen($topic) > 60 || !is_bool($isFinal)
                || !is_int($points) || $points < 1 || $points > 1000
                || !is_array($options) || !array_is_list($options) || count($options) < 2 || count($options) > 8
                || !is_string($content['prompt'] ?? null)
                || !is_string($q['answerKey'] ?? null)
                || !is_string($q['explanation'] ?? '')
                || ($isFinal && ($final || count($questions) === 1))) {
                throw new HttpError(422, 'invalid_quiz_board');
            }
            if ($isFinal) {
                $final = true;
            } else {
                $topics[trim($topic)] = true;
            }
            $labels = [];
            foreach ($options as $option) {
                $opt = ActivityPayload::assoc($option);
                $optionId = $opt['id'] ?? null;
                $label = $opt['label'] ?? null;
                if (!is_string($optionId) || trim($optionId) !== $optionId
                    || !is_string($label) || mb_strlen($label) > 300
                    || isset($labels[mb_strtolower(trim($label))])) {
                    throw new HttpError(422, 'invalid_quiz_options');
                }
                $labels[mb_strtolower(trim($label))] = true;
            }
        }
        if (count($topics) > 12) {
            throw new HttpError(422, 'invalid_quiz_board');
        }
        AssessmentActivityPlugin::validateQuestions($questions, 1000);
    }

    public function generateExercise(array $config, int $seed, ?array $content = null): array
    {
        $questions = $content['questions'] ?? null;
        if (!is_array($questions)) {
            throw new HttpError(422, 'empty_assessment_questions');
        }
        self::validateQuestions($questions);
        $board = [];
        $source = [];
        foreach ($questions as $raw) {
            $q = ActivityPayload::assoc($raw);
            $id = (string) $q['id'];
            $details = ActivityPayload::assoc($q['content']);
            $media = ActivityPayload::assoc($details['media'] ?? null);
            $board[$id] = ['topic' => trim((string) ($q['topic'] ?? '')), 'final' => $q['final'] ?? false];
            // Only project explicitly public fields from the author's data.
            $source[] = [
                'id' => $id,
                'questionType' => 'single_choice',
                'points' => $q['points'],
                'content' => [
                    'prompt' => $details['prompt'],
                    ...($media === [] ? [] : ['media' => ['kind' => $media['kind'], 'url' => $media['url']]]),
                    'options' => array_map(static function (mixed $option): array {
                        $opt = ActivityPayload::assoc($option);
                        return ['id' => $opt['id'], 'label' => $opt['label']];
                    }, is_array($details['options']) ? $details['options'] : []),
                ],
                'answerKey' => $q['answerKey'] ?? null,
                'explanation' => $q['explanation'] ?? '',
            ];
        }
        $exercise = $this->assessment->generateExercise(
            ['shuffleOptions' => $config['shuffleOptions'] ?? true, 'timeLimitSeconds' => $config['timeLimitSeconds'] ?? null],
            $seed,
            ['questions' => $source],
        );
        $exercise['board'] = $board;
        return $exercise;
    }

    /**
     * The team list is fixed on the first checkpoint. Subsequent checkpoints append one answer.
     * An already scored choice cannot be changed or removed, even by sending the whole draft again.
     * @param array<string,mixed> $exercise
     * @param array<string,mixed> $saved
     * @param array<array-key,mixed> $answers
     * @return array<string,mixed>
     */
    public function checkpoint(array $exercise, array $saved, array $answers): array
    {
        $teams = $answers['teams'] ?? null;
        $choices = $answers['choices'] ?? null;
        if (count($answers) !== 2 || !is_array($teams) || !array_is_list($teams) || count($teams) > 8
            || count($teams) === 1 || !is_array($choices)) {
            throw new HttpError(422, 'invalid_quiz_answer');
        }
        $names = [];
        foreach ($teams as $team) {
            if (!is_string($team) || $team === '' || $team !== trim($team) || mb_strlen($team) > 40
                || isset($names[mb_strtolower($team)])) {
                throw new HttpError(422, 'invalid_quiz_teams');
            }
            $names[mb_strtolower($team)] = true;
        }
        $old = ActivityPayload::assoc($saved['choices'] ?? null);
        if ($saved !== [] && ($saved['teams'] ?? null) !== $teams) {
            throw new HttpError(409, 'quiz_answer_locked');
        }
        foreach ($old as $id => $answer) {
            $previous = ActivityPayload::assoc($answer);
            $choice = ActivityPayload::assoc($choices[$id] ?? null);
            if (!isset($choices[$id]) || ($choice['team'] ?? null) !== ($previous['team'] ?? null)
                || ($choice['optionId'] ?? null) !== ($previous['optionId'] ?? null)) {
                throw new HttpError(409, 'quiz_answer_locked');
            }
        }
        $new = array_diff_key($choices, $old);
        if (count($new) !== 1 && !($saved === [] && $new === [])) {
            throw new HttpError(422, 'invalid_quiz_answer');
        }
        $board = ActivityPayload::assoc($exercise['board'] ?? null);
        $options = [];
        foreach (ActivityPayload::assoc($exercise['questions'] ?? null) as $raw) {
            $q = ActivityPayload::assoc($raw);
            $details = ActivityPayload::assoc($q['content'] ?? null);
            $options[(string) $q['id']] = array_column(ActivityPayload::assoc($details['options'] ?? null), 'id');
        }
        foreach ($choices as $id => $raw) {
            $choice = ActivityPayload::assoc($raw);
            $team = $choice['team'] ?? null;
            $optionId = $choice['optionId'] ?? null;
            if (!is_string($id) || !isset($options[$id]) || count($choice) !== 2
                || !array_key_exists('team', $choice) || !array_key_exists('optionId', $choice)
                || ($teams === [] ? $team !== null : !is_int($team) || !isset($teams[$team]))
                || ($optionId !== null && !in_array($optionId, $options[$id], true))) {
                throw new HttpError(422, 'invalid_quiz_answer');
            }
            if (isset($new[$id]) && (ActivityPayload::assoc($board[$id] ?? null)['final'] ?? false)
                && count($choices) !== count($board)) {
                throw new HttpError(409, 'quiz_final_locked');
            }
        }
        return $this->progress($exercise, ['teams' => $teams, 'choices' => $choices]);
    }

    /**
     * @param array<string,mixed> $exercise
     * @param array<string,mixed> $answers
     * @return array<string,mixed>
     */
    public function progress(array $exercise, array $answers): array
    {
        $choices = ActivityPayload::assoc($answers['choices'] ?? null);
        $teams = ActivityPayload::stringList($answers['teams'] ?? null);
        $result = $this->evaluate([], $exercise, ['answers' => $answers]);
        $scores = array_fill(0, max(1, count($teams)), 0);
        $played = [];
        foreach ($result['breakdown'] as $entry) {
            $id = (string) $entry['questionId'];
            if (!isset($choices[$id])) {
                continue;
            }
            $choice = ActivityPayload::assoc($choices[$id]);
            $team = (int) ($choice['team'] ?? 0);
            $points = (int) $entry['pointsEarned'];
            $scores[$team] += $points;
            $played[] = ['questionId' => $id, 'team' => $choice['team'], 'optionId' => $choice['optionId'],
                'correct' => $entry['correct'], 'points' => $points];
        }
        return ['teams' => $teams, 'scores' => $scores, 'played' => $played, 'started' => $answers !== []];
    }

    public function evaluate(
        array $config,
        array $exercise,
        array $submission,
        array $telemetry = [],
        ?array $content = null,
    ): array {
        $answers = ActivityPayload::assoc($submission['answers'] ?? null);
        $choices = ActivityPayload::assoc($answers['choices'] ?? null);
        $selected = [];
        foreach ($choices as $id => $choice) {
            $selected[$id] = ActivityPayload::assoc($choice)['optionId'] ?? null;
        }
        $result = $this->assessment->evaluate($config, $exercise, ['answers' => $selected]);
        $result['feedback'] = sprintf('%s / %s', $result['rawScore'], $result['maxScore']);
        return $result;
    }
}
