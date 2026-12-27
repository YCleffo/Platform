<?php

declare(strict_types=1);

namespace App\Storage\Application;

use Yiisoft\Db\Query\QueryInterface;

interface StorageUsageContributor
{
    /**
     * Public projection of live originals and reservations: object_key (UUID), bytes.
     * The owner supplies a fresh query to aggregate shared keys in one database snapshot.
     * Only a module absent from the installation can return null.
     */
    public function storageObjects(): ?QueryInterface;
}
