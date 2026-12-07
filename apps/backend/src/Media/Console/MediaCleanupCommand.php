<?php

declare(strict_types=1);

namespace App\Media\Console;

use App\Media\Application\MediaCleanupService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'media:cleanup', description: 'Expire abandoned uploads and close exhausted processing jobs')]
final class MediaCleanupCommand extends Command
{
    public function __construct(private readonly MediaCleanupService $cleanup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum rows per category', '100');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $limit = max(1, min(500, (int) $input->getOption('limit')));
            $output->writeln('cleaned=' . $this->cleanup->cleanup($limit));
            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('Media cleanup failed.');
            return Command::FAILURE;
        }
    }
}
