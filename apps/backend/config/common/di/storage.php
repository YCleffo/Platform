<?php

declare(strict_types=1);

use App\DeviceManagement\Application\DeviceSyncAccess;
use App\Education\Application\StudentStorageAccess;
use App\Education\Infrastructure\EducationStorageReferences;
use App\Media\Infrastructure\MediaStorageReferences;
use App\Storage\Application\StorageBudget;
use App\Storage\Application\StorageCleanup;
use App\Storage\Infrastructure\BinaryCleanup;
use App\Storage\Infrastructure\LegacyObjectMigration;
use App\Storage\Infrastructure\StorageCapacity;
use Yiisoft\Definitions\Reference;
use App\Storage\Application\Mutation;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\StorageStore;
use App\Storage\Application\StorageService;
use App\Storage\Application\WorkspaceStorageTrash;
use App\Storage\Infrastructure\S3StorageFileAdapter;
use App\Storage\Infrastructure\S3Config;
use App\Storage\Infrastructure\PostgresStorageStore;
use App\Storage\Infrastructure\StorageMutation;

if (!class_exists(PostgresStorageStore::class)) {
    return [];
}
return [
    StorageBudget::class => Reference::to(StorageCapacity::class),
    StorageCapacity::class => ['__construct()' => ['contributors' => [
        Reference::to(MediaStorageReferences::class),
        ...(class_exists(EducationStorageReferences::class) ? [Reference::to(EducationStorageReferences::class)] : []),
    ]]],
    StorageStore::class => [
        'class' => PostgresStorageStore::class,
        '__construct()' => [
            'capacity' => Reference::to(StorageCapacity::class),
            'deviceSync' => interface_exists(DeviceSyncAccess::class) ? \Yiisoft\Definitions\Reference::to(DeviceSyncAccess::class) : null,
            'students' => interface_exists(StudentStorageAccess::class) ? Reference::to(StudentStorageAccess::class) : null,
            'privacy' => \Yiisoft\Definitions\Reference::to(\App\Core\Privacy\Application\PrivacyResourceUsePolicy::class),
            'realtime' => \Yiisoft\Definitions\Reference::to(\App\Realtime\Application\RealtimeService::class),
            'notifications' => \Yiisoft\Definitions\Reference::to(\App\Notifications\Application\NotificationsService::class),
            'trash' => \Yiisoft\Definitions\Reference::to(WorkspaceStorageTrash::class),
        ],
    ],
    Mutation::class => ['class' => StorageMutation::class],
    StorageFileAdapter::class => ['class' => S3StorageFileAdapter::class],
    StorageService::class => ['__construct()' => [
        'maxFileSize' => \Yiisoft\Definitions\DynamicReference::to(static fn(S3Config $config): int => $config->uploadMaxBytes),
        'trash' => \Yiisoft\Definitions\Reference::to(WorkspaceStorageTrash::class),
    ]],
    LegacyObjectMigration::class => ['__construct()' => [
        'education' => class_exists(EducationStorageReferences::class) ? Reference::to(EducationStorageReferences::class) : null,
    ]],
    StorageCleanup::class => Reference::to(BinaryCleanup::class),
    BinaryCleanup::class => ['__construct()' => [
        'media' => Reference::to(MediaStorageReferences::class),
        // Deactivation does not release references retained by the installed module.
        'education' => class_exists(EducationStorageReferences::class) ? Reference::to(EducationStorageReferences::class) : null,
        'objects' => \Yiisoft\Definitions\Reference::to(\App\Storage\Infrastructure\S3Objects::class),
        'config' => \Yiisoft\Definitions\Reference::to(S3Config::class),
        'clients' => \Yiisoft\Definitions\Reference::to(\App\Storage\Infrastructure\S3ClientFactory::class),
    ]],
];
