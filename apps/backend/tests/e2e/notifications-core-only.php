<?php

declare(strict_types=1);

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Environment;
use App\Notifications\Application\NotificationsService;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require dirname(__DIR__) . '/bootstrap.php';

$databaseName = getenv('DB_NAME');
if (getenv('APP_ENV') !== 'test' || getenv('TEST_ISOLATED_RUNTIME') !== '1'
    || getenv('EDUCATION_ENABLED') !== '0' || getenv('DB_HOST') !== 'postgres-test'
    || getenv('REDIS_HOST') !== 'redis-test' || !in_array($databaseName, ['platform_test', 'platform20_notifications_core_test'], true)
    || strlen((string) getenv('E2E_ISOLATION_PROOF')) < 32) {
    throw new RuntimeException('Notifications smoke requires its disposable Core-only runtime.');
}

$container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
$db = $container->get(ConnectionInterface::class);
$isolated = $db->createCommand("SELECT current_database() = :database AND to_regnamespace('education') IS NULL", [':database' => $databaseName])->queryScalar();
if ($isolated !== true) {
    throw new RuntimeException('Expected the disposable database without an Education schema.');
}

$tx = $db->beginTransaction();
try {
    $person = (string) $db->createCommand("INSERT INTO core.persons(given_name, family_name) VALUES ('Core', 'Fixture') RETURNING id::text")->queryScalar();
    $account = (string) $db->createCommand("INSERT INTO core.accounts(person_id, account_type, status, label)
        VALUES (CAST(:person AS uuid), 'human', 'active', 'Core-only test') RETURNING id::text", [':person' => $person])->queryScalar();
    $org = (string) $db->createCommand('INSERT INTO core.organizations(code, name) VALUES (:code, :name) RETURNING id::text', [
        ':code' => 'core.notification.' . bin2hex(random_bytes(4)), ':name' => 'Core-only test',
    ])->queryScalar();
    $db->createCommand(
        'INSERT INTO core.organization_memberships(organization_id,person_id) VALUES(CAST(:org AS uuid),CAST(:person AS uuid))',
        [':org' => $org, ':person' => $person],
    )->execute();
    $db->createCommand(
        "INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:account AS uuid),id FROM core.roles WHERE code='core.admin'",
        [':account' => $account],
    )->execute();

    $identity = new AuthenticatedIdentity($account, $person, '', ['core.admin'], [], 'en-US', 'UTC');
    $service = $container->get(NotificationsService::class);
    $notice = $service->notify($org, $person, 'system', 'fixture', 'Core only', eventKey: 'core-only-fixture');
    if (!is_array($notice) || $service->unreadCount($org, $person) !== 1) {
        throw new RuntimeException('Canonical notice was not created as unread.');
    }
    $id = (string) $notice['id'];
    if ($service->markRead($identity, $org, $id) !== ['read' => true, 'unreadCount' => 0]) {
        throw new RuntimeException('Reading a Core notice did not update the unread count.');
    }
    $items = $service->listNotifications($identity, $org)['items'];
    if (count($items) !== 1 || $items[0]['id'] !== $id || $items[0]['readAt'] === null) {
        throw new RuntimeException('Reading a Core notice did not persist the read state.');
    }
    echo "PASS: Core-only notification create, list and mark-read with no Education schema.\n";
} finally {
    $tx->rollBack();
}
