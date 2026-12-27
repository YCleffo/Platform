<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Settings\Application\FeatureFlagCodes;
use App\Core\Settings\Application\FeatureFlagRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\ConsoleOutputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'runtime:feature-flags:preflight', description: 'List saved feature flag codes recognized by this release')]
final class RuntimeFeatureFlagsPreflightCommand extends Command
{
    public function __construct(
        private readonly FeatureFlagCodes $catalog,
        private readonly FeatureFlagRepository $flags,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $stored = $this->flags->codes();
            // Only emit catalog entries. External codes may themselves contain private data.
            $review = array_values(array_intersect($this->catalog->all(), $stored));
        } catch (Throwable) {
            $errors = $output instanceof ConsoleOutputInterface ? $output->getErrorOutput() : $output;
            $errors->writeln('Feature flag preflight: read_failed');
            return Command::FAILURE;
        }

        $output->writeln('Review saved flags: ' . count($review));
        $output->writeln($review, OutputInterface::OUTPUT_RAW);
        $output->writeln('Unrecognized codes: ' . (count($stored) - count($review)));
        return Command::SUCCESS;
    }
}
