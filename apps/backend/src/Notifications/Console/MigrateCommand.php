<?php

declare(strict_types=1);

namespace App\Notifications\Console;

use App\PlatformRuntime\RuntimeMigrationArtifact;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'notifications:migrate', description: 'Apply Universal Notifications schema migrations')]
final class MigrateCommand extends Command
{
    public function __construct(private readonly RuntimeMigrationArtifact $migrations)
    {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $this->migrations->apply(getenv('EDUCATION_ENABLED') === '1');
        $output->writeln('Notifications migrations applied.');
        return Command::SUCCESS;
    }
}
