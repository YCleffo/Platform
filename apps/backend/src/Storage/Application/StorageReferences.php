<?php

declare(strict_types=1);

namespace App\Storage\Application;

/** Owners must fail on an unavailable reference check. An empty list authorizes release. */
interface StorageReferences
{
    /**
     * @param list<string> $storageKeys UUIDs of final binaries.
     * @param list<string> $objectKeys Exact object paths, including staging paths.
     * @return list<string> Still referenced UUIDs or object paths.
     */
    public function referencedKeys(array $storageKeys, array $objectKeys): array;
}
