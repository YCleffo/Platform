<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Shared\Application\IsolatedBatch;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class ReconcilePayments
{
    private IsolatedBatch $batch;

    public function __construct(
        private Connection $connection,
        private PaymentProviderGateway $gateway,
        private ProcessAuthoritativeProviderPayment $processor,
        ?IsolatedBatch $batch = null,
    ) {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    /** @return array{selected: int, completed: int, pending: int, failed: int} */
    public function reconcile(int $limit, string $correlationId): array
    {
        if ($limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid reconciliation request.');
        }
        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
SELECT pa.id AS attempt_id, pa.provider_payment_id, ppa.id, ppa.provider_code, ppa.external_account_id, ppa.secret_ref, ppa.test_mode
FROM commercial.payment_attempts pa
JOIN commercial.payment_provider_accounts ppa ON ppa.id = pa.provider_account_id
WHERE pa.status = 'pending' AND pa.provider_payment_id IS NOT NULL AND ppa.provider_code IN (?)
ORDER BY pa.created_at, pa.id
LIMIT ?
SQL, [$this->gateway->codes(), $limit], [\Doctrine\DBAL\ArrayParameterType::STRING, \Doctrine\DBAL\ParameterType::INTEGER]);
        $result = ['selected' => count($rows), 'completed' => 0, 'pending' => 0, 'failed' => 0];
        $attempts = array_column($rows, null, 'attempt_id');
        $result['failed'] = $this->batch->run('payment.reconcile', $correlationId, array_keys($attempts), function (string $attemptId) use ($attempts, $correlationId, &$result): void {
            $row = $attempts[$attemptId];
            if (!is_string($row['provider_payment_id'] ?? null)) {
                throw new \LogicException('Provider payment reference is unavailable.');
            }
            $account = ProviderAccountLocator::fromRow($row);
            $payment = $this->gateway->getPayment($account, $row['provider_payment_id']);
            $processed = $this->processor->process($account, $payment, $correlationId);
            ++$result[$processed['changed'] ? 'completed' : 'pending'];
        });

        return $result;
    }
}
