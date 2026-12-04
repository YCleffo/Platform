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
    DeviceStore::class => [
        'class' => PostgresDeviceStore::class,
        '__construct()' => [
            'realtime' => \Yiisoft\Definitions\Reference::to(\App\Realtime\Application\RealtimeService::class),
            'notifications' => \Yiisoft\Definitions\Reference::to(\App\Notifications\Application\NotificationsService::class),
        ],
    ],
    Mutation::class => ['class' => DeviceMutation::class],
];
