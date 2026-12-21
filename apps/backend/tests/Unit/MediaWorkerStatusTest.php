<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Media\Application\MediaProcessingQueue;
use App\Media\Application\MediaProcessor;
use App\Media\Console\ProcessMediaJobsCommand;
use App\Media\Infrastructure\Ffmpeg;
use App\Media\Infrastructure\Ffprobe;
use App\Media\Infrastructure\MediaRuntimeConfig;
use App\Media\Infrastructure\ProcessRunner;
use App\PlatformRuntime\Scheduler\BackgroundJobStatusRecorder;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\StorageFileAdapter;
use PHPUnit\Framework\Attributes\RequiresPhpExtension;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final class MediaWorkerStatusTest extends TestCase
{
    protected function setUp(): void
    {
        putenv('MEDIA_WORKER_ENABLED=false');
        putenv('MEDIA_FFMPEG_BINARY=disabled-worker-must-not-start-ffmpeg');
    }

    protected function tearDown(): void
    {
        putenv('MEDIA_WORKER_ENABLED');
        putenv('MEDIA_FFMPEG_BINARY');
    }

    public function testDisabledOneOffReturnsWithoutTouchingTheQueue(): void
    {
        $tester = new CommandTester($this->disabledCommand());
        self::assertSame(Command::SUCCESS, $tester->execute(['--once' => true, '--enqueue-missing' => true]));
        self::assertSame('', $tester->getDisplay());
    }

    #[RequiresPhpExtension('pcntl')]
    public function testDisabledSupervisorWaitsForShutdownWithoutReportingSuccess(): void
    {
        $command = $this->disabledCommand();
        $interrupted = false;
        $previousHandler = pcntl_signal_get_handler(SIGALRM);
        $async = pcntl_async_signals(true);
        try {
            pcntl_signal(SIGALRM, static function () use ($command, &$interrupted): void {
                $interrupted = true;
                $command->handleSignal(SIGTERM);
            });
            pcntl_alarm(1);
            self::assertSame(Command::SUCCESS, (new CommandTester($command))->execute([]));
            self::assertTrue($interrupted);
        } finally {
            pcntl_alarm(0);
            pcntl_signal(SIGALRM, $previousHandler);
            pcntl_async_signals($async);
        }
    }

    private function disabledCommand(): ProcessMediaJobsCommand
    {
        $write = $this->createMock(CommandInterface::class);
        $write->expects(self::once())->method('execute')->willReturn(1);
        $db = $this->createMock(ConnectionInterface::class);
        $db->expects(self::once())->method('createCommand')
            ->with(self::stringContains('platform_runtime.background_job_status'), [
                ':code' => 'backend_media_worker',
                ':result' => 'disabled',
            ])->willReturn($write);
        $config = new MediaRuntimeConfig();
        $runner = new ProcessRunner();
        $ffmpeg = new Ffmpeg($runner, $config);
        $ffprobe = new Ffprobe($runner, $config);
        $queue = new MediaProcessingQueue($db, $config);
        $processor = new MediaProcessor(
            $db,
            $this->createStub(StorageFileAdapter::class),
            $this->createStub(StorageCleanup::class),
            $queue,
            $ffprobe,
            $ffmpeg,
            $config,
        );
        return new ProcessMediaJobsCommand(
            $queue,
            $processor,
            $ffmpeg,
            $ffprobe,
            $config,
            new BackgroundJobStatusRecorder($db),
        );
    }
}
