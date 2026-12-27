<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Console;

use ControlPlane\Payment\Application\ReconcilePayments;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Uid\Uuid;

#[AsCommand(name: 'control:payments:reconcile-yookassa', description: 'Reconcile a bounded batch of pending payment attempts')]
final class ReconcilePaymentsCommand extends Command
{
    public function __construct(private readonly ReconcilePayments $reconciliation)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption('limit', null, InputOption::VALUE_REQUIRED, 'Maximum attempts to reconcile', '100');
        $this->addOption('attempt-id', null, InputOption::VALUE_REQUIRED, 'Recover one pending local attempt');
        $this->addOption('provider-payment-id', null, InputOption::VALUE_REQUIRED, 'Payment reference in the original merchant account');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $rawLimit = $input->getOption('limit');
        if (!is_string($rawLimit) || preg_match('/\A[1-9][0-9]*\z/D', $rawLimit) !== 1 || (int) $rawLimit > 1000) {
            throw new \InvalidArgumentException('Limit must be an integer between 1 and 1000.');
        }
        $attemptId = $input->getOption('attempt-id');
        $providerPaymentId = $input->getOption('provider-payment-id');
        if (($attemptId !== null || $providerPaymentId !== null)
            && (!is_string($attemptId) || !is_string($providerPaymentId))) {
            $output->writeln('Supply both --attempt-id and --provider-payment-id.');
            return Command::INVALID;
        }
        $result = $this->reconciliation->reconcile((int) $rawLimit, Uuid::v7()->toRfc4122(), $attemptId, $providerPaymentId);
        $output->writeln(sprintf(
            'Selected: %d; completed: %d; pending: %d; failed: %d',
            $result['selected'],
            $result['completed'],
            $result['pending'],
            $result['failed'],
        ));

        return $result['failed'] === 0 && ($attemptId === null || $result['selected'] === 1) ? Command::SUCCESS : Command::FAILURE;
    }
}
