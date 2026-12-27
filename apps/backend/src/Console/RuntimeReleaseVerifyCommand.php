<?php

declare(strict_types=1);

namespace App\Console;

use App\PlatformRuntime\Scheduler\OperationalStatus;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'runtime:release:verify', description: 'Verify applied release metadata and fresh worker heartbeats')]
final class RuntimeReleaseVerifyCommand extends Command
{
    public function __construct(private readonly OperationalStatus $status)
    {
        parent::__construct();
    }
    protected function configure(): void
    {
        $this->addOption('started-at', null, InputOption::VALUE_REQUIRED);
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $started = new \DateTimeImmutable((string) $input->getOption('started-at'));
            $verified = $this->status->releaseReady(
                (string) getenv('PLATFORM_RELEASE_ID'),
                (string) getenv('APPLICATION_VERSION'),
                (string) getenv('PLATFORM_RELEASE_CHANNEL'),
                $started,
            );
            return $verified ? Command::SUCCESS : Command::FAILURE;
        } catch (\Throwable) {
            return Command::FAILURE;
        }
    }
}
