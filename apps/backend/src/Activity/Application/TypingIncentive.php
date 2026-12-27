<?php

declare(strict_types=1);

namespace App\Activity\Application;

/** Non-transferable practice points, persisted once with the canonical result. */
final class TypingIncentive
{
    public const SETTING = 'typing.incentive';
    public const DEFAULT_AMOUNT = 1;
    public const MAX_AMOUNT = 100;

    /** @param array<string,mixed> $evaluation */
    public static function award(mixed $setting, array $evaluation): int
    {
        $amount = $setting ?? self::DEFAULT_AMOUNT;
        if (!is_int($amount) || $amount < 1 || $amount > self::MAX_AMOUNT) {
            return 0;
        }
        $metrics = ActivityPayload::assoc($evaluation['metrics'] ?? null);
        $matched = $metrics['correctChars'] ?? null;
        return ($evaluation['passed'] ?? false) === true
            && ($metrics['speedMeasured'] ?? true) === true
            && in_array($metrics['mode'] ?? null, ['words', 'quote'], true)
            && in_array($metrics['submode'] ?? null, ['time', 'words', 'quote'], true)
            && is_int($matched) && $matched >= 20
            ? $amount
            : 0;
    }

    /** @param array<string,mixed> $evaluation */
    public static function fromResult(array $evaluation): int
    {
        $amount = ActivityPayload::assoc($evaluation['metrics'] ?? null)['incentiveCurrency'] ?? 0;
        return is_int($amount) && $amount >= 1 && $amount <= self::MAX_AMOUNT ? $amount : 0;
    }
}
