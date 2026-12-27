<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

final readonly class ErasureReplayResult
{
    /** @param list<array{case: string, resource: string, reason: string}> $unresolved */
    public function __construct(public int $replayed, public int $absent, public array $unresolved) {}
}
