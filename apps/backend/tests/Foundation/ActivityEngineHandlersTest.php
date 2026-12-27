<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Infrastructure\Plugins\LogicActivityPlugin;
use App\Activity\Infrastructure\Plugins\TypingActivityPlugin;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class ActivityEngineHandlersTest extends TestCase
{
    public static function typingRates(): iterable
    {
        yield 'upper limit included' => [70, 2.0, true];
        yield 'over upper limit' => [71, 2.0, false];
        yield 'shorter than a second' => [18, 0.5, false];
        yield 'no measurable time' => [2, 0.0, false];
        yield 'short beginner exercise' => [2, 59.999, true];
        yield 'minute boundary' => [10, 60.0, false];
        yield 'just above minimum' => [11, 60.0, true];
        yield 'second minute threshold' => [20, 120.0, false];
        yield 'above second minute threshold' => [21, 120.0, true];
    }

    #[DataProvider('typingRates')]
    public function testTypingRateUsesGraphemesAndUnroundedServerTime(int $characters, float $seconds, bool $eligible): void
    {
        $text = str_repeat("e\u{0301}", $characters);
        $result = (new TypingActivityPlugin())->evaluate(
            ['targetWpm' => 1],
            ['promptText' => $text, 'submode' => 'words', '_activeSeconds' => $seconds, '_speedMeasured' => true],
            ['typedText' => $text, 'elapsedSeconds' => 8, 'speedMeasured' => true],
            ['elapsedSeconds' => 8, 'wpmSamples' => [20]],
        );
        $metrics = $result['metrics'];
        self::assertSame($characters, $metrics['totalTypedChars']);
        self::assertSame(100.0, $metrics['accuracy']);
        self::assertSame($eligible, $metrics['speedMeasured']);
        if ($eligible) {
            self::assertGreaterThan(0, $metrics['wpm']);
        } else {
            self::assertFalse($result['passed']);
            self::assertSame(0.0, $result['rawScore']);
            self::assertNull($metrics['wpm']);
            self::assertNull($metrics['rawWpm']);
            self::assertNull($metrics['cpm']);
            self::assertNull($metrics['estimatedWpm']);
            self::assertSame([], $metrics['wpmSamples']);
        }
    }

    public function testTypingRateCountsMistakesAgainstTheUpperLimit(): void
    {
        $result = (new TypingActivityPlugin())->evaluate(
            ['targetWpm' => 1, 'minAccuracy' => 80],
            ['promptText' => str_repeat('a', 36), 'submode' => 'words', '_activeSeconds' => 1, '_speedMeasured' => true],
            ['typedText' => str_repeat('a', 35) . 'x'],
        );
        self::assertEquals(35, $result['metrics']['correctChars']);
        self::assertEquals(97.22, $result['percentage']);
        self::assertFalse($result['metrics']['speedMeasured']);
        self::assertFalse($result['passed']);
    }

    public function testCanonicalTypingPluginEvaluatesMetricsFromServerExercise(): void
    {
        $plugin = new TypingActivityPlugin();
        $exercise = $plugin->generateExercise(['timeLimitSeconds' => 15, 'language' => 'en', 'mode' => 'words', 'difficulty' => 1], 101);
        $prompt = (string) ($exercise['promptText'] ?? '');
        $this->assertNotSame('', $prompt);

        $typed = mb_substr($prompt, 0, 20, 'UTF-8');
        $eval = $plugin->evaluate(
            ['timeLimitSeconds' => 15, 'minAccuracy' => 80],
            $exercise,
            ['typedText' => $typed, 'elapsedSeconds' => 15],
        );

        $this->assertTrue($eval['passed']);
        $this->assertSame(20, $eval['metrics']['correctChars']);
        $this->assertSame(100.0, $eval['metrics']['accuracy']);
        $this->assertGreaterThan(0.0, $eval['metrics']['wpm']);
    }

    public function testCanonicalLogicPluginGeneratesLocalizedExerciseAndEvaluatesAnswers(): void
    {
        $plugin = new LogicActivityPlugin();
        $exercise = $plugin->generateExercise(['rounds' => 5, 'difficulty' => 2, 'language' => 'ru'], 42);
        $this->assertCount(5, $exercise['rounds']);
        $this->assertCount(5, $exercise['_answerKey']);
        $this->assertCount(5, $exercise['_explanations']);

        $eval = $plugin->evaluate(['rounds' => 5, 'minAccuracy' => 60], $exercise, ['answers' => $exercise['_answerKey']]);
        $this->assertTrue($eval['passed']);
        $this->assertSame(100.0, $eval['percentage']);
        $this->assertSame(5, $eval['metrics']['correctAnswers']);
        $this->assertSame(5, $eval['metrics']['totalRounds']);
    }
}
