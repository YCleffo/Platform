<?php

declare(strict_types=1);

namespace App\Storage\Application;

/** Owners enumerate retained binaries, including files that are no longer visible in normal lists. */
interface ObjectMigrationSource
{
    /** @return iterable<array{key:mixed, size:mixed, sha256:mixed}> */
    public function migrationObjects(): iterable;
}
