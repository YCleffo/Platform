<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityPluginInterface;
use App\Activity\Application\ActivityPluginRegistry;
use App\Education\Application\ActivityCode;
use App\Education\Application\EducationError;
use App\Shared\Application\HttpError;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

/** Tests canonical Universal Activity Engine plugins & Education config adapter validation. */
final class ActivityPluginTest extends TestCase
{
    private ActivityPluginRegistry $registry;

    protected function setUp(): void
    {
        $this->registry = new ActivityPluginRegistry();
    }

    public function testCanonicalPluginsAreRegistered(): void
    {
        $codes = array_column($this->registry->describeAll(), 'code');
        foreach (['platform-typing', 'platform-cps', 'platform-logic', 'platform-math-sprint', 'platform-memory', 'platform-assessment'] as $code) {
            $this->assertTrue($this->registry->has($code));
            $this->assertInstanceOf(ActivityPluginInterface::class, $this->registry->get($code));
            $this->assertContains($code, $codes);
        }
    }

    public function testEducationDocumentsTheCurrentPluginConfigAndStartFields(): void
    {
        $contract = json_decode(
            (string) file_get_contents(dirname(__DIR__, 4) . '/contracts/openapi/education-activities.yaml'),
            true,
            flags: JSON_THROW_ON_ERROR,
        );
        $schemas = $contract['components']['schemas'];
        foreach (['Typing', 'Logic', 'Memory', 'MathSprint', 'Assessment'] as $name) {
            $code = 'platform-' . strtolower((string) preg_replace('/(?<!^)[A-Z]/', '-$0', $name));
            $plugin = $this->registry->get($code);
            $fields = $schemas[$name . 'Config']['properties'];
            $start = $schemas[$name . 'Start']['properties'];
            $extras = match ($name) {
                'Assessment' => ['assessmentId', 'maxAttempts'],
                'MathSprint' => ['targetScore', 'language', 'maxAttempts'],
                default => ['maxAttempts'],
            };
            self::assertEqualsCanonicalizing([...array_keys($plugin->configSchema()), ...$extras], array_keys($fields));
            self::assertEqualsCanonicalizing([...array_keys($fields), 'source', 'assignmentId'], array_keys($start));
            foreach ($plugin->configSchema() as $key => $rule) {
                $field = $fields[$key];
                self::assertSame('#/components/schemas/' . $name . 'Config/properties/' . $key, $start[$key]['$ref']);
                self::assertSame($plugin->defaultConfig()[$key], $field['default'] ?? null, $code . '.' . $key);
                self::assertSame(match ($rule['type']) {
                    'enum' => 'string',
                    'multi_enum' => 'array',
                    default => $rule['type'],
                }, $field['type']);
                self::assertSame($rule['values'] ?? null, $field['enum'] ?? $field['items']['enum'] ?? null);
                self::assertSame($rule['min'] ?? null, $field['minimum'] ?? null);
                self::assertSame($rule['max'] ?? null, $field['maximum'] ?? null);
                self::assertSame($rule['maxLength'] ?? null, $field['maxLength'] ?? null);
            }
        }
    }

    public function testConfigValidationAcceptsOnlyCanonicalPluginSchemas(): void
    {
        $typing = ActivityCode::toCanonicalConfig($this->registry, 'platform-typing', [
            'timeLimitSeconds' => 30,
            'language' => 'ru',
            'mode' => 'sentences',
            'difficulty' => 2,
        ]);
        $this->assertSame(30, $typing['timeLimitSeconds']);
        $this->assertSame('sentences', $typing['mode']);
        $this->assertSame('ru', $typing['language']);

        $logic = ActivityCode::toCanonicalConfig($this->registry, 'platform-logic', [
            'rounds' => 10,
            'difficulty' => 3,
            'language' => 'ru',
        ]);
        $this->assertSame(10, $logic['rounds']);
        $this->assertSame(3, $logic['difficulty']);
        $this->assertSame('ru', $logic['language']);

        foreach ([
            ['durationSeconds' => 30],
            ['mode' => 'phrases'],
            ['roundCount' => 10],
        ] as $legacy) {
            try {
                ActivityCode::toCanonicalConfig(
                    $this->registry,
                    array_key_exists('roundCount', $legacy) ? 'platform-logic' : 'platform-typing',
                    $legacy,
                );
                $this->fail('Legacy config key must be rejected.');
            } catch (EducationError $error) {
                $this->assertSame(422, $error->status);
            }
        }

        $this->expectException(EducationError::class);
        ActivityCode::toCanonicalConfig($this->registry, 'platform-math-sprint', ['timeLimitSeconds' => 5]);
    }

    public function testMathSprintPluginDeterminismAndEvaluation(): void
    {
        $plugin = $this->registry->get('platform-math-sprint');
        $ex1 = $plugin->generateExercise(['questionCount' => 6, 'difficulty' => 2, 'operations' => ['add', 'mul']], 555);
        $ex2 = $plugin->generateExercise(['questionCount' => 6, 'difficulty' => 2, 'operations' => ['add', 'mul']], 555);

        $this->assertSame($ex1['items'], $ex2['items']);
        $this->assertCount(6, $ex1['items']);

        $answers = $ex1['_answerKey'];
        $eval = $plugin->evaluate(['questionCount' => 6], $ex1, ['answers' => $answers]);
        $this->assertTrue($eval['passed']);
        $this->assertSame(100.0, $eval['percentage']);
        $this->assertSame(6.0, (float) $eval['rawScore']);
    }

    public function testAdditionalTypingLessonsUseServerPromptsAndExistingRewardPolicy(): void
    {
        $plugin = $this->registry->get('platform-typing');
        foreach (['keys', 'python', 'js'] as $mode) {
            $config = ActivityCode::toCanonicalConfig($this->registry, 'platform-typing', [
                'mode' => $mode, 'submode' => 'words', 'language' => 'ru', 'difficulty' => 2,
            ], true);
            $exercise = $plugin->generateExercise($config, 215);
            $this->assertSame($exercise, $plugin->generateExercise($config, 215));
            $this->assertSame($mode === 'keys' ? 'ru' : 'en', $exercise['language']);
            $this->assertNotSame('', $exercise['promptText']);
            $result = $plugin->evaluate($config, $exercise, ['typedText' => $exercise['promptText'], 'elapsedSeconds' => 15]);
            $this->assertSame(100.0, $result['percentage']);
            $this->assertSame($mode, $result['metrics']['mode']);
            $this->assertSame(0, \App\Activity\Application\TypingIncentive::award(1, $result));
        }
    }

    public function testCpsUsesServerGoalsAndScoresOnlyTheSubmittedMeasurement(): void
    {
        $plugin = $this->registry->get('platform-cps');
        self::assertSame(['mode' => 'time', 'target' => 5], $plugin->defaultConfig());
        $exercise = $plugin->generateExercise([], 1);
        self::assertSame($exercise, $plugin->generateExercise([], 2));
        $time = $plugin->evaluate([], $exercise, [
            'answers' => ['clicks' => 36, 'elapsedMs' => 5000],
        ], ['cps' => 100, 'telemetryVerified' => true, 'clicks' => 1000]);
        self::assertFalse($time['telemetryVerified']);
        self::assertSame(7.2, $time['metrics']['cps']);
        self::assertSame(72.0, $time['percentage']);
        self::assertTrue($time['passed']);
        $clicks = $plugin->generateExercise(['mode' => 'clicks', 'target' => 25], 2);
        $fast = $plugin->evaluate([], $clicks, ['answers' => ['clicks' => 25, 'elapsedMs' => 1800]]);
        self::assertSame(13.89, $fast['metrics']['cps']);
        self::assertSame(10.0, $fast['rawScore']);
        self::assertSame(100.0, $fast['percentage']);
        $slow = $plugin->evaluate([], $clicks, ['answers' => ['clicks' => 25, 'elapsedMs' => 5000]]);
        self::assertSame(5.0, $slow['metrics']['cps']);
        self::assertFalse($slow['passed']);
    }

    public static function invalidCpsGoals(): iterable
    {
        yield 'time count' => [['mode' => 'time', 'target' => 200]];
        yield 'clicks seconds' => [['mode' => 'clicks', 'target' => 5]];
        yield 'unknown mode' => [['mode' => 'custom', 'target' => 10]];
        yield 'fractional seconds' => [['mode' => 'time', 'target' => 1.5]];
        yield 'numeric string' => [['mode' => 'time', 'target' => '5']];
    }

    #[DataProvider('invalidCpsGoals')]
    public function testCpsRejectsInvalidGoals(array $config): void
    {
        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('invalid_input');
        $this->registry->get('platform-cps')->generateExercise($config, 1);
    }

    public static function invalidCpsAnswers(): iterable
    {
        yield 'empty' => ['time', []];
        yield 'wrong elapsed time' => ['time', ['clicks' => 17, 'elapsedMs' => 4999]];
        yield 'too many clicks' => ['time', ['clicks' => 501, 'elapsedMs' => 5000]];
        yield 'zero clicks' => ['time', ['clicks' => 0, 'elapsedMs' => 5000]];
        yield 'wrong click count' => ['clicks', ['clicks' => 11, 'elapsedMs' => 1500]];
        yield 'too fast' => ['clicks', ['clicks' => 10, 'elapsedMs' => 99]];
        yield 'zero duration' => ['clicks', ['clicks' => 10, 'elapsedMs' => 0]];
        yield 'too slow' => ['clicks', ['clicks' => 10, 'elapsedMs' => 86400001]];
        yield 'invalid count' => ['clicks', ['clicks' => '10', 'elapsedMs' => 1500]];
        yield 'injected score' => ['clicks', ['clicks' => 10, 'elapsedMs' => 1500, 'cps' => 999]];
    }

    #[DataProvider('invalidCpsAnswers')]
    public function testCpsRejectsUnusableMeasurements(string $mode, array $answers): void
    {
        $plugin = $this->registry->get('platform-cps');
        $exercise = $plugin->generateExercise(['mode' => $mode, 'target' => $mode === 'time' ? 5 : 10], 1);
        $this->expectException(HttpError::class);
        $this->expectExceptionMessage('invalid_input');
        $plugin->evaluate([], $exercise, ['answers' => $answers]);
    }

    public function testMemoryPluginGenerationAndEvaluation(): void
    {
        $plugin = $this->registry->get('platform-memory');
        $ex = $plugin->generateExercise(['rounds' => 4, 'gridSize' => 4, 'difficulty' => 1], 999);
        $this->assertArrayHasKey('rounds', $ex);
        $this->assertArrayHasKey('_answerKey', $ex);

        $eval = $plugin->evaluate(['rounds' => 4], $ex, ['answers' => $ex['_answerKey']]);
        $this->assertTrue($eval['passed']);
        $this->assertSame(100.0, $eval['percentage']);
    }

    public function testMemoryRoundSequenceComesFromTheSessionSnapshotEvenAfterStorageReordersKeys(): void
    {
        $plugin = $this->registry->get('platform-memory');
        $config = ['mode' => 'sequence', 'rounds' => 12, 'sequence' => 150];
        $exercise = $plugin->generateExercise($config, 999);
        $this->assertSame(range(1, 12), array_column($exercise['rounds'], 'sequence'));
        ksort($exercise['_answerKey'], SORT_STRING);
        $result = $plugin->evaluate($config, $exercise, ['answers' => array_map(array_reverse(...), $exercise['_answerKey'])]);
        $this->assertSame(range(1, 12), array_column($result['breakdown'], 'sequence'));
        $this->assertSame('mem12', $result['breakdown'][11]['itemId']);
        $this->assertSame(100.0, $result['percentage']);

        $grid = $plugin->generateExercise(['mode' => 'grid'], 999);
        $this->assertArrayNotHasKey('sequence', $grid['rounds'][0]);
        $grid['mode'] = 'sequence';
        $prior = $plugin->evaluate($config, $grid, ['answers' => $grid['_answerKey']]);
        $this->assertArrayNotHasKey('sequence', $prior['breakdown'][0]);
        $this->assertSame(100.0, $prior['percentage']);
    }

    public function testAssessmentPluginQuestionEvaluation(): void
    {
        $plugin = $this->registry->get('platform-assessment');
        $content = [
            'questions' => [
                [
                    'id' => 'q1',
                    'questionType' => 'single_choice',
                    'content' => ['prompt' => '2 + 2 = ?', 'options' => [['id' => 'a', 'label' => '3'], ['id' => 'b', 'label' => '4']]],
                    'answerKey' => 'b',
                    'explanation' => '4',
                    'defaultPoints' => 5,
                ],
                [
                    'id' => 'q2',
                    'questionType' => 'true_false',
                    'content' => ['prompt' => 'Sky is blue'],
                    'answerKey' => true,
                    'defaultPoints' => 5,
                ],
            ],
        ];
        $ex = $plugin->generateExercise(['shuffleQuestions' => false, 'shuffleOptions' => false, 'passingScorePercent' => 60], 1, $content);
        $this->assertCount(2, $ex['questions']);

        $eval = $plugin->evaluate(['passingScorePercent' => 60], $ex, ['answers' => ['q1' => 'b', 'q2' => true]], [], $content);
        $this->assertTrue($eval['passed']);
        $this->assertSame(10.0, (float) $eval['rawScore']);
        $this->assertSame(100.0, (float) $eval['percentage']);
    }
}
