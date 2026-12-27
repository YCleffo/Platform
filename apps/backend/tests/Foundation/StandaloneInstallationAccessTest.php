<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\BootstrapSuperadminCommand;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Environment;
use App\PlatformRuntime\InstallationAccess;
use App\PlatformRuntime\PlanLimitExceeded;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class StandaloneInstallationAccessTest extends TestCase
{
    /** An environment file prepared from .env.example leaves the identity and the Control Plane address empty. */
    private const array TEMPLATE = [
        'PLATFORM_INSTALLATION_ID' => '',
        'PLATFORM_DEPLOYMENT_MODE' => '',
        'CONTROL_PLANE_URL' => '',
        'CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF' => '',
        'CONTROL_PLANE_DEPLOYMENT_CREDENTIAL' => '',
    ];

    /** @return iterable<string, array{array<string, string>}> */
    public static function standalone(): iterable
    {
        yield 'current template' => [[]];
        yield 'template with a reference to an empty secret' => [[
            'CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF' => 'env:CONTROL_PLANE_DEPLOYMENT_CREDENTIAL',
        ]];
        yield 'address without a credential' => [['CONTROL_PLANE_URL' => 'https://control.example.test']];
    }

    /** @return iterable<string, array{array<string, string>}> */
    public static function managed(): iterable
    {
        yield 'installation id' => [['PLATFORM_INSTALLATION_ID' => '11111111-2222-4333-8444-555555555555']];
        yield 'deployment mode' => [['PLATFORM_DEPLOYMENT_MODE' => 'dedicated']];
        yield 'control plane connection' => [[
            'CONTROL_PLANE_URL' => 'https://control.example.test',
            'CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF' => 'env:CONTROL_PLANE_DEPLOYMENT_CREDENTIAL',
        ]];
    }

    /** @param array<string, string> $environment */
    #[DataProvider('standalone')]
    public function testStandaloneCoreKeepsLocalModulesAndGrowth(array $environment): void
    {
        $this->withEnvironment($environment, static function (InstallationAccess $access, ModuleRepository $modules, OrganizationRepository $organizations): void {
            self::assertTrue($access->allows('module.chat'));
            self::assertSame([], $access->limits());
            $modules->setEnabled('chat', true);
            self::assertTrue($modules->findByCode('chat')?->enabled);
            self::assertSame('standalone-growth', $organizations->create('standalone-growth', 'Standalone')?->code);
        });
    }

    public function testStandaloneBootstrapStillUsesLocalAccess(): void
    {
        $this->withEnvironment(['CORE_BOOTSTRAP_PASSWORD' => bin2hex(random_bytes(24))], static function (
            InstallationAccess $access,
            ModuleRepository $modules,
            OrganizationRepository $organizations,
            ContainerInterface $container,
        ): void {
            $db = $container->get(ConnectionInterface::class);
            $count = static fn(): int => (int) $db->createCommand(
                "SELECT count(*) FROM core.accounts WHERE account_type='human' AND archived_at IS NULL",
            )->queryScalar();
            $before = $count();
            $command = new CommandTester($container->get(BootstrapSuperadminCommand::class));
            self::assertSame(Command::SUCCESS, $command->execute([
                '--email' => 'standalone@example.test', '--given-name' => 'Bootstrap', '--family-name' => 'Owner',
            ], ['interactive' => false]));
            self::assertSame($before + 1, $count());
        });
    }

    /** @param array<string, string> $environment */
    #[DataProvider('managed')]
    public function testManagedConfigurationWithoutInstallationRecordStaysClosed(array $environment): void
    {
        $this->withEnvironment($environment, static function (InstallationAccess $access, ModuleRepository $modules, OrganizationRepository $organizations): void {
            self::assertFalse($access->allows('module.chat'));
            $modules->setEnabled('chat', true);
            self::assertFalse($modules->findByCode('chat')?->enabled);
            try {
                $organizations->create('managed-growth', 'Managed');
                self::fail('Managed installation without a document allowed growth.');
            } catch (PlanLimitExceeded $error) {
                self::assertSame('No active entitlement.', $error->getMessage());
            }
        });
    }

    /**
     * @param array<string, string> $environment
     * @param \Closure(InstallationAccess, ModuleRepository, OrganizationRepository, ContainerInterface): void $check
     */
    private function withEnvironment(array $environment, \Closure $check): void
    {
        $previous = [];
        foreach ([...self::TEMPLATE, ...$environment] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        try {
            Environment::prepare();
            $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
            $db = $container->get(ConnectionInterface::class);
            self::assertSame(0, (int) $db->createCommand('SELECT count(*) FROM platform_runtime.installations')->queryScalar());
            $transaction = $db->beginTransaction();
            try {
                $db->createCommand("INSERT INTO core.modules (code, name, version) VALUES ('chat', 'Chat', '1.0.0') ON CONFLICT (code) DO NOTHING")->execute();
                $check(
                    $container->get(InstallationAccess::class),
                    $container->get(ModuleRepository::class),
                    $container->get(OrganizationRepository::class),
                    $container,
                );
            } finally {
                $transaction->rollBack();
            }
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }
}
