<?php

declare(strict_types=1);

namespace App\Media\Console;

use App\Console\GracefulShutdown;
use App\Media\Application\MediaProcessingQueue;
use App\Media\Application\MediaProcessor;
use App\Media\Infrastructure\Ffmpeg;
use App\Media\Infrastructure\Ffprobe;
use App\Media\Infrastructure\MediaRuntimeConfig;
use App\PlatformRuntime\Scheduler\BackgroundJobStatusRecorder;
use App\PlatformRuntime\Scheduler\SchedulerConfig;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'media:process-jobs', description: 'Run the bounded Media processing worker')]
final class ProcessMediaJobsCommand extends Command
{
    use GracefulShutdown;

    private const STATUS_CODE = 'backend_media_worker';

    public function __construct(
        private readonly MediaProcessingQueue $queue,
        private readonly MediaProcessor $processor,
        private readonly Ffmpeg $ffmpeg,
        private readonly Ffprobe $ffprobe,
        private readonly MediaRuntimeConfig $config,
        private readonly BackgroundJobStatusRecorder $status,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this
            ->addOption('once', null, InputOption::VALUE_NONE, 'Process at most one batch and exit')
            ->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum jobs in this batch')
            ->addOption('enqueue-missing', null, InputOption::VALUE_NONE, 'Queue existing assets that have no job')
            ->addOption('asset', null, InputOption::VALUE_REQUIRED, 'Queue one asset UUID before processing')
            ->addOption('worker', null, InputOption::VALUE_REQUIRED, 'Stable worker identifier');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $once = (bool) $input->getOption('once');
        if (!SchedulerConfig::enabled('MEDIA_WORKER_ENABLED', true)) {
            $this->status->skipped(self::STATUS_CODE, 'disabled');
            // A supervised process must remain idle until shutdown, without claiming jobs.
            while (!$once && !$this->stopRequested) {
                sleep($this->config->workerPollSeconds);
            }
            return Command::SUCCESS;
        }
        try {
            $this->ffmpeg->version();
            $this->ffprobe->version();
            $required = ['libx264', 'aac', 'libwebp'];
            $available = $this->ffmpeg->encoders();
            $missing = array_values(array_diff($required, $available));
            if ($missing !== []) {
                $output->writeln('Media runtime is missing required encoders.');
                return Command::FAILURE;
            }
        } catch (Throwable) {
            $output->writeln('Media runtime is unavailable.');
            return Command::FAILURE;
        }

        $limit = $input->getOption('limit');
        $batch = $limit === null ? $this->config->workerLimit : max(1, min(100, (int) $limit));
        $workerId = (string) ($input->getOption('worker') ?: self::defaultWorkerId());
        if (strlen($workerId) > 128) {
            $workerId = substr($workerId, 0, 128);
        }
        try {
            if ((bool) $input->getOption('enqueue-missing')) {
                $output->writeln('queued=' . $this->queue->enqueueMissing($batch));
            }
            $assetId = $input->getOption('asset');
            if (is_string($assetId) && $assetId !== '') {
                if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $assetId) !== 1) {
                    $output->writeln('Invalid asset identifier.');
                    return Command::FAILURE;
                }
                $output->writeln('queued=' . ($this->queue->enqueue($assetId, true) ? '1' : '0'));
            }
            $this->status->heartbeat(self::STATUS_CODE);
            do {
                $processed = 0;
                while ($processed < $batch && !$this->stopRequested) {
                    $job = $this->queue->claim($workerId, $this->config->jobLeaseSeconds);
                    if ($job === null) {
                        break;
                    }
                    $this->status->started(self::STATUS_CODE);
                    $started = microtime(true);
                    $result = $this->processor->process(
                        $job,
                        $workerId,
                        fn() => $this->status->heartbeat(self::STATUS_CODE),
                    );
                    $elapsed = (int) ((microtime(true) - $started) * 1000);
                    if ($result === 'failed') {
                        $this->status->failed(self::STATUS_CODE, 'media_job_failed');
                    } else {
                        $this->status->succeeded(self::STATUS_CODE, max(0, $elapsed), 1);
                    }
                    ++$processed;
                    $output->writeln(sprintf('job=%s result=%s', (string) $job['id'], $result));
                }
                $this->status->heartbeat(self::STATUS_CODE);
                if ($once) {
                    break;
                }
                if (!$this->stopRequested && $processed === 0) {
                    sleep($this->config->workerPollSeconds);
                }
            } while (!$this->stopRequested);
            return Command::SUCCESS;
        } catch (Throwable) {
            $output->writeln('Media worker failed.');
            return Command::FAILURE;
        }
    }

    private static function defaultWorkerId(): string
    {
        $host = gethostname();
        $pid = getmypid();
        return substr(($host === false ? 'media' : $host) . '-' . ($pid === false ? '0' : (string) $pid) . '-' . bin2hex(random_bytes(3)), 0, 128);
    }
}
