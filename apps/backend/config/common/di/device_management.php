<?php

declare(strict_types=1);

use App\Core\Account\Application\AccountRepository;
use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Application\DeviceSyncAccess;
use App\DeviceManagement\Application\Mutation;
use App\DeviceManagement\Infrastructure\DeviceMutation;
use App\DeviceManagement\Infrastructure\PostgresDeviceStore;
use App\DeviceManagement\Infrastructure\PostgresDeviceSyncAccess;
use App\Education\Application\StudentStorageAccess;
use App\Storage\Application\StorageStore;
use Yiisoft\Definitions\Reference;

if (!class_exists(PostgresDeviceStore::class)) {
    return [];
}
return [
    \App\DeviceManagement\Infrastructure\DevicePrivacyReferences::class => [
        '__construct()' => [
            'students' => class_exists(\App\Education\Application\StudentPrivacyDirectory::class)
                ? Reference::to(\App\Education\Application\StudentPrivacyDirectory::class) : null,
        ],
    ],
    DeviceSyncAccess::class => ['class' => PostgresDeviceSyncAccess::class],
    DeviceStore::class => [
        'class' => PostgresDeviceStore::class,
        '__construct()' => [
            'installation' => Reference::to(\App\PlatformRuntime\InstallationAccess::class),
            'accounts' => Reference::to(AccountRepository::class),
            'realtime' => \Yiisoft\Definitions\Reference::to(\App\Realtime\Application\RealtimeService::class),
            'notifications' => \Yiisoft\Definitions\Reference::to(\App\Notifications\Application\NotificationsService::class),
            'storage' => interface_exists(StorageStore::class) ? Reference::to(StorageStore::class) : null,
            'students' => interface_exists(StudentStorageAccess::class) ? Reference::to(StudentStorageAccess::class) : null,
        ],
    ],
    Mutation::class => ['class' => DeviceMutation::class],
];
