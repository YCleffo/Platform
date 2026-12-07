<?php

declare(strict_types=1);

use App\Chat\Application\ChatService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Environment;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

$orgId = (string) ($argv[1] ?? '');
$actorPersonId = (string) ($argv[2] ?? '');
$actorAccountId = (string) ($argv[3] ?? '');
$peerPersonId = (string) ($argv[4] ?? '');
$startAt = (int) ($argv[5] ?? 0);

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
