<?php

declare(strict_types=1);

use App\Core\Account\Application\AccountRepository;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Infrastructure\PostgresDeviceStore;
use App\Education\Application\StudentStorageAccess;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Storage\Application\StorageStore;
use Yiisoft\Db\Connection\ConnectionInterface;

$proof = getenv('E2E_ISOLATION_PROOF');
if (!is_string($proof) || strlen($proof) < 32) {
    return [];
}

return [DeviceStore::class => static function (
    ConnectionInterface $db,
    RealtimeService $realtime,
    NotificationsService $notifications,
    StorageStore $storage,
    AccountRepository $accounts,
    \App\PlatformRuntime\InstallationAccess $installation,
    ?StudentStorageAccess $students = null,
): DeviceStore {
    TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
    return new PostgresDeviceStore(
        $db,
        allowTestAdapter: true,
        realtime: $realtime,
        notifications: $notifications,
        storage: $storage,
        accounts: $accounts,
        installation: $installation,
        students: $students,
    );
}];
