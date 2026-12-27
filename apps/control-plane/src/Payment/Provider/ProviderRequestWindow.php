<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

/** Never replay an uncertain CREATE once the provider may have forgotten its key. */
final class ProviderRequestWindow
{
    private const SECONDS = 86400;

    public static function deadline(string $createdAt): int
    {
        return (new \DateTimeImmutable($createdAt))->getTimestamp() + self::SECONDS;
    }

    public static function expired(string $createdAt, ?\DateTimeImmutable $schedulerTime = null): bool
    {
        $now = max(time(), $schedulerTime?->getTimestamp() ?? 0);

        return self::deadline($createdAt) <= $now;
    }
}
