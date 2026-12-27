<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Shared\Application\IsolatedBatch;
use ControlPlane\Shared\Domain\IdentifierPolicy;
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
    public function reconcile(int $limit, string $correlationId, ?string $attemptId = null, ?string $providerPaymentId = null): array
    {
        if ($limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid reconciliation request.');
        }
        $targeted = $attemptId !== null || $providerPaymentId !== null;
        $parameters = [$this->gateway->codes()];
        $types = [\Doctrine\DBAL\ArrayParameterType::STRING];
        $condition = "(pa.provider_payment_id IS NOT NULL OR pa.reconciliation_status='pending_reconciliation'
            OR (pa.reconciliation_status IS NULL AND pa.created_at<=now()-interval '24 hours'))";
        if ($targeted) {
            if ($attemptId === null || !Uuid::isValid($attemptId) || $providerPaymentId === null) {
                throw new \InvalidArgumentException('Both payment references are required.');
            }
            $condition = 'pa.id = ? AND (pa.provider_payment_id IS NULL OR pa.provider_payment_id = ?)';
            $parameters[] = $attemptId;
            $parameters[] = IdentifierPolicy::opaqueKey($providerPaymentId);
            $types[] = \Doctrine\DBAL\ParameterType::STRING;
            $types[] = \Doctrine\DBAL\ParameterType::STRING;
        }
        $parameters[] = $limit;
        $types[] = \Doctrine\DBAL\ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT pa.id AS attempt_id, pa.provider_payment_id, pa.created_at, pa.lookup_cursor, pa.lookup_match,
       ppa.id, ppa.provider_code, ppa.external_account_id, ppa.secret_ref, ppa.test_mode
FROM commercial.payment_attempts pa
JOIN commercial.payment_provider_accounts ppa ON ppa.id = pa.provider_account_id
WHERE pa.status = 'pending' AND ppa.provider_code IN (?) AND $condition
ORDER BY COALESCE(pa.last_attempted_at, pa.created_at), pa.id
LIMIT ?
SQL, $parameters, $types);
        $result = ['selected' => count($rows), 'completed' => 0, 'pending' => 0, 'failed' => 0];
        $attempts = array_column($rows, null, 'attempt_id');
        $result['failed'] = $this->batch->run('payment.reconcile', $correlationId, array_keys($attempts), function (string $attemptId) use ($attempts, $providerPaymentId, $correlationId, &$result): void {
            $row = $attempts[$attemptId];
            $reference = $row['provider_payment_id'] ?? $providerPaymentId;
            // Mark the check before network I/O, including checks that time out.
            $this->connection->transactional(static function (Connection $db) use ($attemptId): void {
                $db->executeQuery('SELECT id FROM commercial.payments WHERE id=(SELECT payment_id FROM commercial.payment_attempts WHERE id=?) FOR UPDATE', [$attemptId]);
                $db->executeStatement("UPDATE commercial.payment_attempts SET last_attempted_at=clock_timestamp() WHERE id=? AND status='pending'", [$attemptId]);
            });
            $account = ProviderAccountLocator::fromRow($row);
            if ($reference === null) {
                $reference = PaymentReconciliation::discover($this->connection, $this->gateway, $account, $row);
                if ($reference === null) {
                    ++$result['pending'];
                    return;
                }
            }
            $payment = $this->gateway->getPayment($account, $reference);
            try {
                if ($payment->id !== $reference || ($payment->metadata['attempt_id'] ?? null) !== $attemptId) {
                    throw new \DomainException('Provider payment does not match the requested attempt.');
                }
                $processed = $this->processor->process($account, $payment, $correlationId);
            } catch (\DomainException $error) {
                if ($providerPaymentId === null) {
                    PaymentReconciliation::review($this->connection, $attemptId);
                }
                throw $error;
            }
            ++$result[$processed['changed'] ? 'completed' : 'pending'];
        });

        return $result;
    }
}
