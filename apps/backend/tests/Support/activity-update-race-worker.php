<?php

declare(strict_types=1);

use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Environment;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

[, $orgId, $accountId, $personId, $sessionId, $activityId, $updatedAt, $operation] = $argv;
Environment::prepare();
$container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
    ->getContainer();
$db = $container->get(ConnectionInterface::class);
$permissions = $container->get(PermissionService::class);
$identity = new AuthenticatedIdentity(
    $accountId,
    $personId,
    $sessionId,
    $permissions->getRoles($accountId),
    $permissions->getPermissions($accountId),
    'ru-RU',
    'UTC',
);
$engine = $container->get(ActivityEngineService::class);
$db->createCommand("SET statement_timeout = '15s'")->execute();
echo $db->createCommand('SELECT pg_backend_pid()')->queryScalar() . PHP_EOL;
fflush(STDOUT);
try {
    $engine->updateActivity($identity, $orgId, $activityId, [
        'title' => 'Stale edit',
        'publish' => $operation === 'publish',
        'expectedUpdatedAt' => $updatedAt,
    ]);
    echo 'updated';
} catch (HttpError $error) {
    echo $error->status . ' ' . $error->reason;
}
