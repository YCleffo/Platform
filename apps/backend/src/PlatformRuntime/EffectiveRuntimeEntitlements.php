<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

interface EffectiveRuntimeEntitlements
{
    /** @return array<string, mixed>|null Null when no plan is in force: no current signed document or no subscription behind it. */
    public function forInstallation(string $installationId): ?array;
}
