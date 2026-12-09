<?php

declare(strict_types=1);

namespace App\Console;

use App\PlatformRuntime\RuntimeMigrationArtifact;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'runtime:migrations:validate-history', description: 'Validate applied migrations against this immutable artifact')]
final class RuntimeMigrationsValidateHistoryCommand extends Command
{
    public function __construct(private readonly RuntimeMigrationArtifact $migrations)
    {
        parent::__construct();
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
        $education = getenv('EDUCATION_ENABLED') === '1';
        try {
            $report = $this->migrations->validateHistory($education);
        } catch (\Throwable) {
            // A driver exception may contain connection details; do not print it.
            $errors->writeln('Migration history: read_failed; check PostgreSQL connectivity and ledger SELECT privileges.');
            return Command::FAILURE;
        }

        $output->writeln('EDUCATION_ENABLED=' . ($education ? '1' : '0') . ' (Education and Device Management ' . ($education ? 'included' : 'excluded') . ').');
        $output->writeln('public.platform_migrations: names only (the ledger stores no checksums).');
        $output->writeln('Pending migrations: ' . count($report['pending']));
        $output->writeln($report['pending'], OutputInterface::OUTPUT_RAW);
        $errors->writeln($report['problems'], OutputInterface::OUTPUT_RAW);

        return $report['problems'] === [] ? Command::SUCCESS : Command::FAILURE;
    }
}
