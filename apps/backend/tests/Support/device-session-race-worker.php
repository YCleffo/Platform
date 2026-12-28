<?php

declare(strict_types=1);

use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\DeviceManagement\Application\DeviceError;
use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Application\Scope;
use App\Environment;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

[, $org, $account, $teacher, $device, $student, $person] = $argv;
Environment::prepare();
$container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
$db = $container->get(ConnectionInterface::class);
TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
$tx = $db->beginTransaction();
try {
    $db->createCommand("SET LOCAL statement_timeout = '15s'")->execute();
    echo $db->createCommand('SELECT pg_backend_pid()')->queryScalar() . PHP_EOL;
    fflush(STDOUT);
    $container->get(DeviceStore::class)->startSession(
        new Scope($org, $account, $teacher, 'en-US', 'UTC'),
        $device,
        $student,
        ['personId' => $person, 'name' => 'Learner'],
    );
    echo 'started';
} catch (DeviceError $error) {
    echo $error->reason;
} finally {
    $tx->rollBack();
}
