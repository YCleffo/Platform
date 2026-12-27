<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\DbCheckCommand;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Injector\Injector;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class DbCheckCommandTest extends TestCase
{
    public function testOnlyEnabledBuiltInProvidersRequireConfigurationInCodeOrder(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $tx = $db->beginTransaction();
        try {
            $db->createCommand("UPDATE core.auth_providers SET enabled=false WHERE code IN ('google','telegram')")->execute();
            $db->createCommand("INSERT INTO core.auth_providers(code,protocol,display_name,enabled)
                VALUES ('another_provider','oidc','Private provider label',true)")->execute();
            $credentials = [
                'clientId' => 'synthetic-client',
                'clientSecret' => 'synthetic-secret',
                'redirectUri' => 'https://private.example.test/callback',
            ];
            $injector = $container->get(Injector::class);
            $check = static function (array $configuration, ?string $missing = null) use ($injector, $credentials): void {
                $tester = new CommandTester($injector->make(DbCheckCommand::class, [
                    'externalProviderConfiguration' => $configuration,
                ]));
                self::assertSame($missing === null ? Command::SUCCESS : Command::FAILURE, $tester->execute([]));
                $output = $tester->getDisplay(true);
                foreach ([...array_values($credentials), 'another_provider', 'Private provider label'] as $private) {
                    self::assertStringNotContainsString($private, $output);
                }
                self::assertStringContainsString("International/security columns: 16\n", $output);
                self::assertStringContainsString("Authentication runtime columns: 1\n", $output);
                self::assertStringContainsString("External identity/MFA columns: 4\n", $output);
                if ($missing === null) {
                    self::assertStringEndsWith("PostgreSQL connection and Core schema are OK.\n", $output);
                    self::assertStringNotContainsString('Enabled provider', $output);
                    return;
                }
                self::assertSame(1, substr_count($output, 'Enabled provider'));
                self::assertStringEndsWith("Enabled provider \"$missing\" has incomplete environment configuration.\n", $output);
                self::assertStringNotContainsString('schema are OK.', $output);
            };

            $check([]);
            $db->createCommand("UPDATE core.auth_providers SET enabled=true,allow_login=false WHERE code='telegram'")->execute();
            $check([], 'telegram');
            $check(['telegram' => $credentials]);
            $db->createCommand("UPDATE core.auth_providers SET enabled=true WHERE code='google'")->execute();
            $check([], 'google');
            $check(['google' => $credentials], 'telegram');
            foreach (array_keys($credentials) as $field) {
                $check(['google' => [...$credentials, $field => null], 'telegram' => $credentials], 'google');
            }
            $check(['google' => $credentials, 'telegram' => $credentials]);
            $db->createCommand("UPDATE core.auth_providers SET enabled=false WHERE code='telegram'")->execute();
            $check(['google' => $credentials]);
        } finally {
            $tx->rollBack();
        }
    }
}
