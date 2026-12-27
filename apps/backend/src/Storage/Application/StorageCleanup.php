<?php

declare(strict_types=1);

namespace App\Storage\Application;

interface StorageCleanup
{
    /**
     * Record deletion candidates in the same transaction that releases their references.
     * @param list<string> $keys Storage UUIDs, branding icon paths or staging paths.
     */
    public function queue(array $keys, int $delaySeconds = 0): void;

    /** Withdraw the delayed cleanup of a newly written binary inside its publication transaction. */
    public function claimPendingWrite(string $key): bool;

    /**
     * Try only these queued keys after commit. Any outstanding work remains with storage:cleanup.
     * @param list<string> $keys Storage UUIDs, branding icon paths or staging paths.
     * @return list<string> Keys actually removed.
     */
    public function deleteQueued(array $keys): array;
}
