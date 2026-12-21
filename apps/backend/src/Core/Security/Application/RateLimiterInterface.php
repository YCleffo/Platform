<?php

declare(strict_types=1);

namespace App\Core\Security\Application;

interface RateLimiterInterface
{
    /**
     * Atomically consumes one attempt. Returns false when the limit is exceeded.
     * Implementations must throw when the backing protection is unavailable.
     */
    public function consume(string $scope, string $subjectDigest, int $limit, int $windowSeconds): bool;

    /**
     * Count an in-flight attempt. A verified success may release just its own
     * slot once. Abandoned and rejected attempts count for the entire window.
     * Returns null at the limit. Unavailable protection must throw.
     *
     * @return (\Closure(): void)|null
     */
    public function reserve(string $scope, string $subjectDigest, int $limit, int $windowSeconds): ?\Closure;
}
