<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\RuntimeFeatureFlagsPreflightCommand;
use App\Core\Settings\Application\FeatureFlagCodes;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class FeatureFlagsPreflightTest extends TestCase
{
    public function testPreflightListsOnlyRecognizedSavedCodesIncludingDisabledFlagsWithoutChangingRows(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $db->createCommand("INSERT INTO core.modules(code,name,version,enabled)
                VALUES ('preflight-fixture','Fixture','1',false)")->execute();
            $account = (string) $db->createCommand("INSERT INTO core.accounts(account_type,status,label)
                VALUES ('system','active','Private fixture') RETURNING id::text")->queryScalar();
            $db->createCommand(
                "INSERT INTO core.feature_flags(code,enabled,rollout_percent,config,description,updated_by_account_id)
                 SELECT code,enabled,rollout,CAST(:config AS jsonb),'Sensitive fixture',:account FROM (VALUES
                    ('module.preflight-fixture',false,100),
                    ('activity.platform-typing',true,0),
                    ('chat.calls.audio',true,25),
                    ('module.core',true,100),
                    ('private.external-code',true,100)
                 ) AS fixture(code,enabled,rollout)",
                [':config' => json_encode(['users' => [$account => true], 'note' => 'private@example.test'], JSON_THROW_ON_ERROR),
                    ':account' => $account],
            )->execute();
            $known = $container->get(FeatureFlagCodes::class)->all();
            foreach (['module.preflight-fixture', 'activity.platform-typing', 'chat.calls.audio'] as $code) {
                self::assertContains($code, $known);
            }
            self::assertNotContains('module.core', $known);
            self::assertNotContains('private.external-code', $known);

            $snapshot = static fn(): string => hash('sha256', json_encode(
                $db->createCommand('SELECT * FROM core.feature_flags ORDER BY code')->queryAll(),
                JSON_THROW_ON_ERROR,
            ));
            $before = $snapshot();
            $tester = new CommandTester($container->get(RuntimeFeatureFlagsPreflightCommand::class));
            for ($i = 0; $i < 2; ++$i) {
                self::assertSame(Command::SUCCESS, $tester->execute([]));
                self::assertSame(
                    "Review saved flags: 3\nactivity.platform-typing\nchat.calls.audio\nmodule.preflight-fixture\nUnrecognized codes: 2\n",
                    $tester->getDisplay(true),
                );
                self::assertSame($before, $snapshot());
            }
        } finally {
            $tx->rollBack();
        }
    }
}
