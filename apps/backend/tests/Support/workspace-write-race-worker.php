<?php

declare(strict_types=1);

use App\Activity\Application\ActivityEngineService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Environment;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Shared\Application\HttpError;
use App\Workspace\Application\WorkspaceOperationService;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

[, $orgId, $accountId, $personId, $sessionId, $target, $updatedAt, $operation] = $argv;
Environment::prepare();
$container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
    ->getContainer();
$db = $container->get(ConnectionInterface::class);
$permissions = $container->get(PermissionService::class);
$identity = new AuthenticatedIdentity(
    $accountId,
    $personId,
    $sessionId,
    array_column($permissions->getRoles($accountId), 'code'),
    array_column($permissions->getPermissions($accountId), 'code'),
    'ru-RU',
    'UTC',
);
$db->createCommand("SET statement_timeout = '15s'")->execute();
echo $db->createCommand('SELECT pg_backend_pid()')->queryScalar() . PHP_EOL;
fflush(STDOUT);
try {
    if (in_array($operation, ['media-upload', 'media-confirm'], true)) {
        $media = $container->get(MediaService::class);
        $scope = new MediaScope($orgId, $identity);
        if ($operation === 'media-upload') {
            $stream = (new \HttpSoft\Message\ServerRequest())->getBody();
            $stream->write(base64_decode($updatedAt, true));
            echo $media->upload($scope, $target, $stream)['status'];
        } else {
            echo $media->confirmUpload($scope, $target)['status'];
        }
        exit(0);
    }
    if ($operation === 'preference') {
        $result = $container->get(WorkspaceOperationService::class)->execute($identity, $orgId, [
            'actionKey' => 'workspace.preference.set', 'mode' => 'reversible',
            'payload' => ['key' => $target, 'value' => 'second'],
        ]);
        echo $result['result']['previousExisted'] ? $result['result']['previousValue'] : 'absent';
        exit(0);
    }
    if ($operation === 'empty-trash') {
        $result = $container->get(WorkspaceOperationService::class)->execute($identity, $orgId, [
            'actionKey' => 'trash.empty', 'mode' => 'confirmed', 'confirmDangerous' => true,
        ]);
        echo $result['status'] . ' ' . $result['result']['purgedCount'];
        exit(0);
    }
    if ($operation === 'upload-history') {
        $batch = json_decode($target, true, flags: JSON_THROW_ON_ERROR);
        $result = $container->get(WorkspaceOperationService::class)->trackOperation($identity, $orgId, $batch);
        echo $result['entityId'];
        exit(0);
    }
    $engine = $container->get(ActivityEngineService::class);
    if ($operation === 'revoke') {
        echo $engine->revokeAssignment($identity, $orgId, $target)['status'];
        exit(0);
    }
    if ($operation === 'import') {
        $batch = json_decode($target, true, flags: JSON_THROW_ON_ERROR);
        $result = $engine->importQuestionBank($identity, $orgId, $batch);
        echo $result['importedCount'] . ' imported, ' . $result['skippedCount'] . ' skipped';
        exit(0);
    }
    $engine->updateActivity($identity, $orgId, $target, [
        'title' => 'Stale edit',
        'publish' => $operation === 'publish',
        'expectedUpdatedAt' => $updatedAt,
    ]);
    echo 'updated';
} catch (HttpError|MediaError $error) {
    echo $error->status . ' ' . $error->reason;
}
