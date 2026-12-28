<?php

declare(strict_types=1);

use App\Chat\Application\ChatService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Environment;
use App\Shared\Application\HttpError;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

$orgId = (string) ($argv[1] ?? '');
$startAt = (int) ($argv[2] ?? 0);
$actorPersonId = (string) ($argv[3] ?? '');
$actorAccountId = (string) ($argv[4] ?? '');
$peerPersonId = (string) ($argv[5] ?? '');

Environment::prepare();
$container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
    ->getContainer();
$chat = $container->get(ChatService::class);

$wait = $startAt - (int) (microtime(true) * 1_000_000);
if ($wait > 0) {
    usleep($wait);
}

$identity = new AuthenticatedIdentity(
    $actorAccountId,
    $actorPersonId,
    '018f2892-cccc-7ccc-8ccc-ffffffffffff',
    [],
    [],
    'en-US',
    'UTC',
);

try {
    if (isset($argv[6])) {
        try {
            $result = $peerPersonId === ''
                ? $chat->deleteRoom($identity, $orgId, $argv[6], true)
                : $chat->transferOwnership($identity, $orgId, $argv[6], $peerPersonId, $argv[7] ?? null);
            echo json_encode(['id' => $result['ownerPersonId'] ?? $result['roomId']], JSON_THROW_ON_ERROR);
        } catch (HttpError $e) {
            if ($e->status !== 409) {
                throw $e;
            }
            echo json_encode(['error' => $e->reason], JSON_THROW_ON_ERROR);
        }
        exit;
    }
    $room = $chat->createRoom($identity, $orgId, [
        'roomType' => 'direct',
        'memberPersonIds' => [$peerPersonId],
    ]);
    echo json_encode(['id' => (string) ($room['id'] ?? '')], JSON_THROW_ON_ERROR);
} catch (Throwable $error) {
    fwrite(STDERR, $error::class . ': ' . $error->getMessage() . PHP_EOL);
    echo json_encode(['error' => $error->getMessage()], JSON_THROW_ON_ERROR);
    exit(1);
}
