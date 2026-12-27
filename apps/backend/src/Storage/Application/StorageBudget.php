<?php

declare(strict_types=1);

namespace App\Storage\Application;

use Yiisoft\Db\Query\QueryInterface;

interface StorageBudget
{
    /** Reserve new bytes inside the resource write transaction. */
    public function assertGrowth(int $bytes): void;

    /** Publish or restore an original, crediting an existing reservation or shared object. */
    public function assertPublication(string $storageKey, int $bytes): void;

    /** Check a whole collection in one operation, using the StorageUsageContributor projection. */
    public function assertRestoration(QueryInterface $objects): void;
}
