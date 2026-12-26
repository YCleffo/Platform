<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure\Plugins;

use App\Activity\Application\ActivityPluginInterface;
use App\Shared\Application\HttpError;

final class CpsActivityPlugin implements ActivityPluginInterface
{
    private const array TIME_TARGETS = [1, 5, 10, 15, 20, 30, 45, 60];
    private const array CLICK_TARGETS = [10, 25, 50, 100, 200];
    private const int MAX_CPS = 100;
    private const float TARGET_CPS = 10.0;

    public function code(): string
    {
        return 'platform-cps';
    }

    public function version(): int
    {
        return 1;
    }

    public function title(): string
    {
        return 'CPS';
    }

    public function category(): string
    {
        return 'cps';
    }

    public function capabilities(): array
    {
        return ['supportsTimer', 'supportsPractice'];
    }

    public function configSchema(): array
    {
        return [
            'mode' => ['type' => 'enum', 'values' => ['time', 'clicks'], 'default' => 'time'],
            'target' => ['type' => 'integer', 'min' => 1, 'max' => 200, 'default' => 5],
        ];
    }

    public function defaultConfig(): array
    {
        return ['mode' => 'time', 'target' => 5];
    }

    public function safeParticipantConfigKeys(): array
    {
        return ['mode', 'target'];
    }

    public function generateExercise(array $config, int $seed, ?array $content = null): array
    {
        $settings = $config + $this->defaultConfig();
        $mode = $settings['mode'];
        $target = $settings['target'];
        $allowed = match ($mode) {
            'time' => self::TIME_TARGETS,
            'clicks' => self::CLICK_TARGETS,
            default => throw new HttpError(422, 'invalid_input'),
        };
        if (!in_array($target, $allowed, true)) {
            throw new HttpError(422, 'invalid_input');
        }
        return [
            'mode' => $mode,
            'target' => $target,
            'timeTargets' => self::TIME_TARGETS,
            'clickTargets' => self::CLICK_TARGETS,
        ];
    }

    public function evaluate(
        array $config,
        array $exercise,
        array $submission,
        array $telemetry = [],
        ?array $content = null,
    ): array {
        $answers = $submission['answers'] ?? null;
        if (count($submission) !== 1 || !is_array($answers) || count($answers) !== 2) {
            throw new HttpError(422, 'invalid_input');
        }
        $clicks = $answers['clicks'] ?? null;
        $elapsedMs = $answers['elapsedMs'] ?? null;
        if (!is_int($clicks) || !is_int($elapsedMs)) {
            throw new HttpError(422, 'invalid_input');
        }
        $mode = $exercise['mode'] ?? null;
        $target = $exercise['target'] ?? null;
        $valid = match ($mode) {
            'time' => in_array($target, self::TIME_TARGETS, true) && $elapsedMs === $target * 1000,
            'clicks' => in_array($target, self::CLICK_TARGETS, true) && $clicks === $target,
            default => false,
        };
        if (!$valid || $clicks < 1 || $elapsedMs < 1 || $elapsedMs > 86_400_000
            || $clicks * 1000 > $elapsedMs * self::MAX_CPS) {
            throw new HttpError(422, 'invalid_input');
        }

        $cps = round($clicks * 1000 / $elapsedMs, 2);
        $score = min(self::TARGET_CPS, $cps);
        $percentage = round(100 * $score / self::TARGET_CPS, 2);
        return [
            'rawScore' => $score,
            'maxScore' => self::TARGET_CPS,
            'percentage' => $percentage,
            'passed' => $percentage >= ($config['passingScorePercent'] ?? 65),
            'requiresManualReview' => false,
            'breakdown' => [],
            'metrics' => ['mode' => $mode, 'target' => $target, 'clicks' => $clicks, 'elapsedMs' => $elapsedMs, 'cps' => $cps],
            'telemetryVerified' => false,
            'feedback' => '',
        ];
    }
}
