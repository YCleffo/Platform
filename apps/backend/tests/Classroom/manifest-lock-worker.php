<?php

declare(strict_types=1);

use App\DeviceManagement\Infrastructure\PostgresDeviceSyncAccess;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageScope;
use App\Storage\Infrastructure\PostgresStorageStore;

require dirname(__DIR__) . '/bootstrap.php';
$db = require __DIR__ . '/isolated-connection.php';
[, $operation, $device, $organization, $student] = $argv;
$store = new PostgresStorageStore(
    $db,
    deviceSync: new PostgresDeviceSyncAccess($db),
    students: new \App\Education\Infrastructure\PostgresStudentStorageAccess($db),
);
$scope = new StorageScope($organization, '', '', 'en-US', 'UTC', $student);
$db->createCommand("SET lock_timeout = '15s'")->execute();
fwrite(STDOUT, $db->createCommand('SELECT pg_backend_pid()')->queryScalar() . PHP_EOL);
try {
    match ($operation) {
        'rebase' => $store->rebaseManifest($scope, 1, $device),
        'confirm' => $store->confirmManifest($scope, 0, [], $device),
    };
    throw new RuntimeException('A rolled back device assignment cannot authorize a manifest.');
} catch (StorageError $error) {
    fwrite(STDOUT, $error->reason);
}
