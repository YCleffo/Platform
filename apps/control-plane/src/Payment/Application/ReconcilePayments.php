<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Shared\Application\IsolatedBatch;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class ReconcilePayments
{
    private const MISSING_SEARCH_PAGES = 100;
    private const MISSING_CODE = 'provider_payment_not_found';

    private IsolatedBatch $batch;

    public function __construct(
        private Connection $connection,
        private PaymentProviderGateway $gateway,
        private ProcessAuthoritativeProviderPayment $processor,
        private CompletePaymentAttempt $completer,
        ?IsolatedBatch $batch = null,
    ) {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    /** @return array{selected: int, completed: int, pending: int, failed: int} */
    public function review(string $actorId, string $attemptId, string $reference, string $correlationId): array
    {
        if (!Uuid::isValid($attemptId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid payment review identifier.');
        }
        $reference = IdentifierPolicy::opaqueKey($reference);
        $this->authorize($actorId, $attemptId, 'payment.review_requested', $correlationId);
        $result = $this->reconcile(1, $correlationId, $attemptId, $reference);
        if ($result['selected'] !== 1 || $result['failed'] !== 0) {
            throw new \DomainException('Payment reference could not be verified.');
        }
        return $result;
    }

    /**
     * Closes an attempt the provider has never received, so that the invoice can be paid again.
     * The operator only asks for the check: a complete search of the original merchant decides.
     *
     * @return array{selected: int, completed: int, pending: int, failed: int}
     */
    public function closeMissing(string $actorId, string $attemptId, string $correlationId): array
    {
        if (!Uuid::isValid($attemptId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid payment review identifier.');
        }
        $this->authorize($actorId, $attemptId, 'payment.absence_check_requested', $correlationId);
        $attempt = $this->connection->fetchAssociative(<<<'SQL'
SELECT pa.created_at, ppa.id, ppa.provider_code, ppa.external_account_id, ppa.secret_ref, ppa.test_mode
FROM commercial.payment_attempts pa
JOIN commercial.payment_provider_accounts ppa ON ppa.id = pa.provider_account_id
WHERE pa.id = ? AND pa.status = 'pending' AND pa.provider_payment_id IS NULL AND pa.observed_provider_payment_id IS NULL
SQL, [$attemptId]);
        if ($attempt === false) {
            throw new \DomainException('Payment attempt is not awaiting reconciliation.');
        }
        // While the request may still be repeated with its key, an empty search is not final.
        if (!ProviderRequestWindow::expired((string) $attempt['created_at'])) {
            throw new \DomainException('The payment request can still be repeated.');
        }
        $found = PaymentReconciliation::search(
            $this->gateway, ProviderAccountLocator::fromRow($attempt), $attemptId, (string) $attempt['created_at'], self::MISSING_SEARCH_PAGES,
        );
        if ($found !== null) {
            return $this->reconcile(1, $correlationId, $attemptId, $found);
        }
        $this->completer->complete(
            $attemptId, 'failed', self::MISSING_CODE, new \DateTimeImmutable('now'), $correlationId,
            new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, self::MISSING_CODE), onlyUnbound: true,
        );
        return ['selected' => 1, 'completed' => 1, 'pending' => 0, 'failed' => 0];
    }

    /** Records the authorization before the provider read. Never hold the grant lock during HTTP. */
    private function authorize(string $actorId, string $attemptId, string $action, string $correlationId): void
    {
        $this->connection->transactional(static function (Connection $db) use ($actorId, $attemptId, $action, $correlationId): void {
            if (!FinancialOperator::isAuthorized($db, $actorId, lock: true)) {
                throw new AccessDeniedException('Active financial operator authorization required.');
            }
            $account = $db->fetchOne('SELECT p.commercial_account_id FROM commercial.payment_attempts a
                JOIN commercial.payments p ON p.id=a.payment_id WHERE a.id=? AND a.reconciliation_status IS NOT NULL', [$attemptId]);
            if ($account === false) {
                throw new \DomainException('Payment attempt is not awaiting reconciliation.');
            }
            $db->executeStatement("INSERT INTO commercial.audit_events (actor_type,actor_id,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
                VALUES ('control_user',?,?,?,'payment_attempt',?,?,'success')", [$actorId, $account, $action, $attemptId, $correlationId]);
        });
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
        // A worker can stop after sending CREATE but before recording either its ID or its failure.
        // A read-only lookup is safe even while the original request is still in flight.
        $condition = "pa.reconciliation_status IS DISTINCT FROM 'manual_review'";
        if ($targeted) {
            if ($attemptId === null || !Uuid::isValid($attemptId) || $providerPaymentId === null) {
                throw new \InvalidArgumentException('Both payment references are required.');
            }
            $condition = 'pa.id = ? AND (COALESCE(pa.provider_payment_id, pa.observed_provider_payment_id) IS NULL OR COALESCE(pa.provider_payment_id, pa.observed_provider_payment_id) = ?)';
            $parameters[] = $attemptId;
            $parameters[] = IdentifierPolicy::opaqueKey($providerPaymentId);
            $types[] = \Doctrine\DBAL\ParameterType::STRING;
            $types[] = \Doctrine\DBAL\ParameterType::STRING;
        }
        $parameters[] = $limit;
        $types[] = \Doctrine\DBAL\ParameterType::INTEGER;
        $rows = $this->connection->fetchAllAssociative(<<<SQL
SELECT pa.id AS attempt_id, pa.provider_payment_id, pa.observed_provider_payment_id, pa.created_at, pa.lookup_cursor, pa.lookup_match,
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
            $reference = $row['provider_payment_id'] ?? $row['observed_provider_payment_id'] ?? $providerPaymentId;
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
            try {
                $payment = $this->gateway->getPayment($account, $reference);
                if ($payment->id !== $reference || ($payment->metadata['attempt_id'] ?? null) !== $attemptId) {
                    throw new \DomainException('Provider payment does not match the requested attempt.');
                }
                $processed = $this->processor->process($account, $payment, $correlationId);
            } catch (PaymentProviderException|\DomainException $error) {
                if ($providerPaymentId === null && $row['provider_payment_id'] === null) {
                    PaymentReconciliation::lookupFailed($this->connection, $attemptId, $error, $row['created_at'], $row['observed_provider_payment_id']);
                }
                throw $error;
            }
            ++$result[$processed['changed'] ? 'completed' : 'pending'];
        });

        return $result;
    }
}
