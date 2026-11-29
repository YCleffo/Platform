<?php

declare(strict_types=1);

use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Application\Mutation;
use App\DeviceManagement\Infrastructure\DeviceMutation;
use App\DeviceManagement\Infrastructure\PostgresDeviceStore;

if (!class_exists(PostgresDeviceStore::class)) {
    return [];
}
return [
    DeviceStore::class => ['class' => PostgresDeviceStore::class],
    Mutation::class => ['class' => DeviceMutation::class],
];
