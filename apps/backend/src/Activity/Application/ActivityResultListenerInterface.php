<?php

declare(strict_types=1);

namespace App\Activity\Application;

/**
 * Projects the locked, persisted result revision in the Activity transaction.
 * Implementations must use the same database connection and must propagate required failures.
 */
interface ActivityResultListenerInterface
{
    /**
     * @param array<string, mixed> $attemptData
     */
    public function onResultChanged(string $organizationId, string $attemptId, array $attemptData): void;
}
