<?php

declare(strict_types=1);

namespace App\Console;

use App\Api\Shared\Uuid;
use App\Core\Privacy\Application\CorePrivacyContributorCoverage;
use App\Core\Privacy\Application\PrivacyRequestExecutionCapabilityRegistry;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'privacy/erasure/residuals', description: 'List completed cases with resources that need review. Read only.')]
final class ErasureResidualsCommand extends Command
{
    public function __construct(
        private readonly CorePrivacyContributorCoverage $coverage,
        private readonly PrivacyRequestExecutionCapabilityRegistry $capabilities,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Cases per page (1 to 1000)', '100');
        $this->addOption('after', null, InputOption::VALUE_REQUIRED, 'Case UUID from the preceding page');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $after = $input->getOption('after');
        $limit = $input->getOption('limit');
        if (($after !== null && (!is_string($after) || !Uuid::isValid($after)))
            || !is_string($limit) || !ctype_digit($limit) || (int) $limit < 1 || (int) $limit > 1000) {
            return Command::INVALID;
        }
        try {
            $page = $this->coverage->completedCaseResiduals(
                $after,
                (int) $limit,
                fn(string $subject): bool => $this->capabilities->availableForSubject('erasure', $subject),
            );
        } catch (\Throwable) {
            $output->writeln('Erasure inventory unavailable. Review incomplete.');
            return Command::FAILURE;
        }
        foreach ($page['findings'] as $case => $finding) {
            $output->writeln('case=' . $case . ' resources=' . implode(',', $finding['resources'])
                . ' subjectCoverage=' . ($finding['covered'] ? 'complete' : 'incomplete'));
        }
        $output->writeln('checked=' . $page['checked'] . ' review=' . count($page['findings']));
        if ($page['next'] !== null) {
            $output->writeln('next=' . $page['next']);
        }
        return Command::SUCCESS;
    }
}
