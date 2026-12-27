<?php

declare(strict_types=1);

namespace App\Console;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\ErasureRestoreJournal;
use App\Core\Privacy\Application\PendingErasureProcessor;
use App\PlatformRuntime\InstallationRepository;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Input\StreamableInputInterface;
use Symfony\Component\Console\Output\OutputInterface;

#[AsCommand(name: 'privacy/erasure/journal', description: 'Export, verify or replay a sealed destruction journal during isolated recovery.')]
final class ErasureJournalCommand extends Command
{
    public function __construct(
        private readonly ErasureRestoreJournal $journal,
        private readonly InstallationRepository $installation,
        private readonly PendingErasureProcessor $automation,
    ) {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('operation', InputArgument::REQUIRED, 'export, verify or replay');
        $this->addOption('executor-account', null, InputOption::VALUE_REQUIRED, 'Active system account for accountability');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $operation = $input->getArgument('operation');
        $account = $input->getOption('executor-account') ?? getenv('PRIVACY_AUTOMATION_ACCOUNT_ID');
        if (!in_array($operation, ['export', 'verify', 'replay'], true) || !is_string($account) || $account === '') {
            return Command::INVALID;
        }
        try {
            $this->automation->assertActor($account);
            $installation = $this->installation->localId();
            if ($operation === 'export') {
                $output->writeln($this->journal->export($installation), OutputInterface::OUTPUT_RAW);
                return Command::SUCCESS;
            }
            $stream = $input instanceof StreamableInputInterface ? $input->getStream() : null;
            $sealed = stream_get_contents($stream ?? STDIN);
            if (!is_string($sealed) || trim($sealed) === '') {
                return Command::INVALID;
            }
            if ($operation === 'verify') {
                $this->journal->verify($installation, trim($sealed));
                return Command::SUCCESS;
            }
            $actor = new AuthenticatedIdentity($account, null, '', [], [], null, null);
            $result = $this->journal->replay($installation, $actor, trim($sealed));
            $output->writeln('Replayed erasures: ' . $result->replayed);
            if ($result->absent > 0) {
                $output->writeln('Not in the restored snapshot: ' . $result->absent);
            }
            foreach ($result->unresolved as $item) {
                $output->writeln('Unresolved: ' . implode(' ', $item));
            }
            if ($result->unresolved === []) {
                return Command::SUCCESS;
            }
            $output->writeln('Resolve the listed cases and replay the journal again. Keep the restored instance isolated.');
            return Command::FAILURE;
        } catch (\Throwable) {
            $output->writeln('Destruction journal unavailable or incomplete. Keep the restored instance isolated.');
            return Command::FAILURE;
        }
    }
}
