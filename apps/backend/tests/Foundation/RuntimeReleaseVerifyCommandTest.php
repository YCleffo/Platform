<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Console\RuntimeReleaseApplyCommand;
use App\Console\RuntimeReleaseVerifyCommand;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use App\PlatformRuntime\Scheduler\OperationalStatus;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class RuntimeReleaseVerifyCommandTest extends TestCase
{
    public function testVerifyRequiresAppliedMetadataReadinessAndBothCoreHeartbeatsSinceStart(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        self::assertSame('PONG', (string) $container->get(ClientInterface::class)->ping());
        $tx = $db->beginTransaction();
        $previous = [];
        try {
            $release = [
                'PLATFORM_RELEASE_ID' => 'test-release',
                'APPLICATION_VERSION' => '1.2.3',
                'PLATFORM_RELEASE_CHANNEL' => 'beta',
            ];
            foreach ([
                ...$release,
                'CORE_SCHEDULER_ENABLED' => 'true',
                'CORE_EMAIL_WORKER_ENABLED' => 'true',
                'CORE_SCHEDULER_HEALTH_TIMEOUT_SECONDS' => '120',
                'CORE_EMAIL_WORKER_HEALTH_TIMEOUT_SECONDS' => '120',
                'MEDIA_WORKER_ENABLED' => 'true',
                'MEDIA_WORKER_REQUIRED' => 'false',
                'MEDIA_WORKER_HEALTH_TIMEOUT_SECONDS' => '120',
            ] as $key => $value) {
                $previous[$key] = getenv($key);
                putenv($key . '=' . $value);
            }
            $db->createCommand("INSERT INTO platform_runtime.installations
                (deployment_mode,environment,application_version,release_id,release_channel)
                VALUES ('shared','test','1.0.0','previous-release','stable')")->execute();
            $db->createCommand("DELETE FROM platform_runtime.background_job_status
                WHERE job_code IN ('__scheduler__','backend_email_worker','backend_media_worker')")->execute();
            $started = new DateTimeImmutable((string) $db->createCommand(
                "SELECT date_trunc('second',clock_timestamp()) - interval '20 seconds'",
            )->queryScalar());
            $heartbeat = static function (string $code, DateTimeImmutable $at) use ($db): void {
                $db->createCommand(
                    'INSERT INTO platform_runtime.background_job_status(job_code,heartbeat_at)
                    VALUES (:code,:at) ON CONFLICT (job_code) DO UPDATE SET heartbeat_at=EXCLUDED.heartbeat_at',
                    [':code' => $code, ':at' => $at->format(DATE_ATOM)],
                )->execute();
            };
            $heartbeat('__scheduler__', $started);
            $heartbeat('backend_email_worker', $started->modify('+1 second'));
            $status = $container->get(OperationalStatus::class);
            self::assertTrue($status->ready());
            $command = new CommandTester($container->get(RuntimeReleaseVerifyCommand::class));
            $verify = static fn(string $time): int => $command->execute(['--started-at' => $time]);
            $time = $started->setTimezone(new DateTimeZone('+03:00'))->format(DATE_ATOM);
            self::assertSame(Command::FAILURE, $verify($time));
            self::assertSame(Command::SUCCESS, (new CommandTester($container->get(RuntimeReleaseApplyCommand::class)))->execute([]));
            self::assertSame(Command::SUCCESS, $verify($time));
            self::assertSame(Command::SUCCESS, $verify('1970-01-01T00:00:00+00:00'));
            self::assertSame(Command::FAILURE, $verify('not-a-timestamp'));
            self::assertSame(Command::FAILURE, $verify($started->modify('+1 hour')->format(DATE_ATOM)));
            foreach ($release as $key => $value) {
                putenv($key . '=' . ($key === 'PLATFORM_RELEASE_CHANNEL' ? 'canary' : 'stale'));
                self::assertSame(Command::FAILURE, $verify($time), $key);
                self::assertSame('', $command->getDisplay());
                putenv($key . '=' . $value);
            }

            foreach (['__scheduler__', 'backend_email_worker'] as $code) {
                $heartbeat($code, $started->modify('-1 second'));
                self::assertTrue($status->ready());
                self::assertSame(Command::FAILURE, $verify($time));
                $heartbeat($code, $started->modify('-1 hour'));
                self::assertFalse($status->ready());
                self::assertSame(Command::FAILURE, $verify('1970-01-01T00:00:00+00:00'));
                $heartbeat($code, $started->modify('+1 hour'));
                self::assertFalse($status->ready());
                self::assertSame(Command::FAILURE, $verify($time));
                $db->createCommand('DELETE FROM platform_runtime.background_job_status WHERE job_code=:code', [':code' => $code])->execute();
                self::assertSame(Command::FAILURE, $verify($time));
                $heartbeat($code, $started);
                self::assertSame(Command::SUCCESS, $verify($time));
            }
            putenv('MEDIA_WORKER_REQUIRED=true');
            self::assertSame(Command::FAILURE, $verify($time));
            $heartbeat('backend_media_worker', $started->modify('-1 second'));
            self::assertSame(Command::SUCCESS, $verify($time));
            putenv('CORE_EMAIL_WORKER_ENABLED=false');
            $db->createCommand("DELETE FROM platform_runtime.background_job_status WHERE job_code='backend_email_worker'")->execute();
            self::assertTrue($status->ready());
            self::assertSame(Command::FAILURE, $verify($time));
        } finally {
            foreach ($previous as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
            $tx->rollBack();
        }
    }
}
