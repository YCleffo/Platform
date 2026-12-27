<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Identity\Domain\EmailPolicy;
use ControlPlane\Payment\Application\BeginPaymentAttempt;
use ControlPlane\Payment\Application\CompletePaymentAttempt;
use ControlPlane\Payment\Application\ProcessAuthoritativeProviderPayment;
use ControlPlane\Payment\Application\PaymentCreator;
use ControlPlane\Payment\Application\PaymentReconciliation;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Shared\Application\BatchIncomplete;
use ControlPlane\Shared\Application\IsolatedBatch;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

/** Settles free renewals locally and starts provider collection for paid ones. */
final readonly class CollectRenewalInvoice
{
    private IsolatedBatch $batch;

    public function __construct(
        private Connection $connection,
        private BeginPaymentAttempt $attempts,
        private CompletePaymentAttempt $completer,
        private ProcessAuthoritativeProviderPayment $processor,
        private PaymentProviderGateway $gateway,
        private PaymentCreator $paymentCreator,
        private RenewalCollectionLifecycle $lifecycle,
        ?IsolatedBatch $batch = null,
    ) {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    /** @return array{state:string,invoice_id:string,payment_id?:string,attempt_id?:string} */
    public function collect(string $invoiceId, string $correlationId, ?\DateTimeImmutable $instant = null): array
    {
        if (!Uuid::isValid($invoiceId) || !Uuid::isValid($correlationId)) throw new \InvalidArgumentException('Invalid renewal collection identifier.');
        $instant ??= new \DateTimeImmutable('now');
        $prepared = $this->prepare($invoiceId, $correlationId, $instant);
        if ($prepared['state'] !== 'ready') return $prepared;
        if (!isset($prepared['payment_id'], $prepared['subscription_id'], $prepared['amount_minor'], $prepared['currency'], $prepared['provider_method_reference'], $prepared['saved_method_id'], $prepared['method_type'], $prepared['account'])) {
            throw new \LogicException('Renewal collection preparation is incomplete.');
        }

        // The request key is generated once when the attempt is persisted.  Reusing a
        // pending attempt therefore reuses its key, while a terminal attempt creates a
        // different durable key for the next charge.
        try {
            $attempt = $this->attempts->beginOrReuse($prepared['payment_id'], $prepared['account']->id, $prepared['method_type'], $correlationId, false, $prepared['saved_method_id']);
        } catch (\DomainException) {
            return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
        }
        // Session scoped per subscription: the provider call has no open DB transaction, while
        // authoritative completion waits until a CREATE that started first has returned.
        RenewalExecutionLock::acquire($this->connection, $prepared['subscription_id']);
        try {
            $current = $this->revalidateExecution($invoiceId, $prepared['payment_id'], $attempt['attempt_id'], $prepared['saved_method_id'], $prepared['provider_method_reference'], $prepared['account']->id);
            if ($current === false) return ['state' => 'ineligible', 'invoice_id' => $invoiceId, 'payment_id' => $prepared['payment_id'], 'attempt_id' => $attempt['attempt_id']];
            if ($current['provider_payment_id'] === null && ($current['reconciliation_status'] === 'manual_review' || ProviderRequestWindow::expired($current['created_at'], $instant))) {
                PaymentReconciliation::uncertain($this->connection, $attempt['attempt_id']);
                $this->lifecycle->defer($invoiceId, $instant, 'reconciliation_required');
                return ['state' => 'reconciliation_required', 'invoice_id' => $invoiceId, 'payment_id' => $prepared['payment_id'], 'attempt_id' => $attempt['attempt_id']];
            }
            $request = new ProviderPaymentRequest($prepared['amount_minor'], $prepared['currency'], $attempt['provider_request_key'],
                'Renewal invoice ' . $invoiceId, $prepared['payment_id'], $attempt['attempt_id'], $invoiceId, $prepared['method_type'], false, $prepared['provider_method_reference']);
            $providerPayment = is_string($current['provider_payment_id'])
                ? $this->gateway->getPayment($prepared['account'], $current['provider_payment_id'])
                : $this->gateway->createPayment($prepared['account'], $request);
        } catch (PaymentProviderException $exception) {
            if (!$exception->retryable && PaymentReconciliation::rejectionIsFinal($this->connection, $this->gateway, $prepared['account'], $attempt['attempt_id'])) {
                $this->completer->complete(
                    $attempt['attempt_id'], 'failed', $exception->errorCode, $instant, $correlationId,
                    new ProviderPaymentFailure($exception->failureClass, $exception->errorCode), onlyUnbound: true,
                );
            } else {
                PaymentReconciliation::uncertain($this->connection, $attempt['attempt_id']);
                $this->lifecycle->defer($invoiceId, $instant, $exception->errorCode);
            }
            return ['state' => $exception->retryable ? 'retryable_failure' : 'non_retryable_failure', 'invoice_id' => $invoiceId, 'payment_id' => $prepared['payment_id'], 'attempt_id' => $attempt['attempt_id']];
        } finally {
            RenewalExecutionLock::release($this->connection, $prepared['subscription_id']);
        }
        if (($providerPayment->metadata['attempt_id'] ?? null) !== $attempt['attempt_id']) {
            throw new \DomainException('Provider payment does not match the renewal attempt.');
        }
        $this->processor->process($prepared['account'], $providerPayment, $correlationId, $instant);

        $state = match ($providerPayment->status) {
            'succeeded' => 'succeeded',
            'canceled' => 'non_retryable_failure',
            default => 'pending',
        };
        return ['state' => $state, 'invoice_id' => $invoiceId, 'payment_id' => $prepared['payment_id'], 'attempt_id' => $attempt['attempt_id']];
    }

    /**
     * Collects the invoices one by one. An unexpected failure leaves its invoice for a later run.
     *
     * @param list<string> $invoiceIds
     * @param null|callable(array{state:string,invoice_id:string,payment_id?:string,attempt_id?:string}): void $onResult
     * @return int number of failed invoices
     */
    public function collectEach(array $invoiceIds, string $correlationId, \DateTimeImmutable $instant, ?callable $onResult = null): int
    {
        return $this->batch->run('renewal.collect', $correlationId, $invoiceIds, function (string $invoiceId) use ($correlationId, $instant, $onResult): void {
            $result = $this->collect($invoiceId, $correlationId, $instant);
            if ($onResult !== null) $onResult($result);
        }, fn (string $invoiceId) => $this->lifecycle->defer($invoiceId, $instant, 'collection_interrupted'));
    }

    /** Select a bounded, locked batch. Network calls deliberately happen after locks are released. */
    public function collectDue(\DateTimeImmutable $instant, int $limit, string $correlationId): int
    {
        if ($limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) throw new \InvalidArgumentException('Invalid renewal collection batch.');
        $until = $instant->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
        $ids = $this->connection->transactional(function (Connection $db) use ($until, $limit): array {
            return $db->fetchFirstColumn(<<<'SQL'
SELECT i.id
FROM commercial.invoices i
JOIN commercial.subscriptions s ON s.id = i.subscription_id AND s.commercial_account_id = i.commercial_account_id
LEFT JOIN commercial.renewal_collection_states r ON r.invoice_id = i.id
WHERE i.billing_reason = 'subscription_renewal' AND i.status = 'issued'
  AND i.service_period_start <= ?::timestamptz AND s.status = 'active' AND s.auto_renew_enabled
  AND (r.id IS NULL OR (r.state IN ('ready','collecting') AND (r.next_attempt_at IS NULL OR r.next_attempt_at <= ?::timestamptz)))
ORDER BY COALESCE(r.next_attempt_at, i.service_period_start), i.id
LIMIT ? FOR UPDATE OF i SKIP LOCKED
SQL, [$until, $until, $limit], [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER]);
        });
        $failed = $this->collectEach(array_values(array_filter($ids, 'is_string')), $correlationId, $instant);
        if ($failed > 0) throw new BatchIncomplete('renewal.collect', $failed);
        return count($ids);
    }

    /** @return array{state:string,invoice_id:string,payment_id?:string,subscription_id?:string,amount_minor?:int,currency?:string,provider_method_reference?:string,saved_method_id?:string,method_type?:string,account?:ProviderAccount} */
    private function prepare(string $invoiceId, string $correlationId, \DateTimeImmutable $instant): array
    {
        return $this->connection->transactional(function (Connection $db) use ($invoiceId, $correlationId, $instant): array {
            $identity = $db->fetchAssociative('SELECT subscription_id FROM commercial.invoices WHERE id=?', [$invoiceId]);
            if ($identity === false) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            $subscription = $db->fetchAssociative('SELECT status, auto_renew_enabled FROM commercial.subscriptions WHERE id=? FOR UPDATE', [$identity['subscription_id']]);
            $invoice = $db->fetchAssociative('SELECT id, commercial_account_id, subscription_id, status, billing_reason, total_minor, currency, bill_to_contact_email FROM commercial.invoices WHERE id=? FOR UPDATE', [$invoiceId]);
            if ($subscription === false || $invoice === false) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            $invoice['subscription_status'] = $subscription['status'];
            $invoice['collection_state'] = $db->fetchOne('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=?', [$invoiceId]);
            if ($invoice['billing_reason'] !== 'subscription_renewal' || $invoice['status'] === 'paid') return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            if ($invoice['status'] !== 'issued' || $invoice['subscription_status'] !== 'active' || !in_array($subscription['auto_renew_enabled'], [true, 't', '1', 1], true)) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            if (in_array($invoice['collection_state'], ['succeeded','exhausted'], true)) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            $amount = Money::nonNegativeBigInt($invoice['total_minor']);
            if (!is_string($invoice['commercial_account_id']) || !is_string($invoice['subscription_id'])) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            $this->lifecycle->claimInTransaction($db, $invoice, $instant);
            if ($amount === 0) {
                $this->markCollecting($db, $invoiceId);
                $payment = $this->paymentCreator->createInTransaction($db, $invoice, $correlationId, 'system');
                if (($payment['status'] ?? null) !== 'succeeded' || !is_string($payment['id'] ?? null)) {
                    throw new \LogicException('Free renewal was not settled.');
                }
                return ['state' => 'succeeded', 'invoice_id' => $invoiceId, 'payment_id' => $payment['id']];
            }
            $method = $db->fetchAssociative(<<<'SQL'
SELECT m.id, m.provider_method_reference, m.method_type, pa.id AS provider_account_id, pa.provider_code, pa.external_account_id, pa.secret_ref, pa.receipt_mode, pa.receipt_vat_code, pa.receipt_payment_subject, pa.receipt_payment_mode, pa.enabled_methods, pa.tax_system_code, pa.test_mode
FROM commercial.saved_payment_methods m JOIN commercial.payment_provider_accounts pa ON pa.id=m.provider_account_id
WHERE m.commercial_account_id=? AND m.status='active' AND m.is_default AND pa.status='active'
  AND (pa.legal_publication_id IS NULL OR EXISTS (
    SELECT 1 FROM commercial.checkout_acceptances c WHERE c.payment_attempt_id=m.created_from_payment_attempt_id
      AND c.publication_id=pa.legal_publication_id AND c.recurring_accepted_at IS NOT NULL
  ))
ORDER BY m.id LIMIT 1 FOR UPDATE OF m,pa
SQL, [$invoice['commercial_account_id']]);
            $account = $method === false ? null : ProviderAccountLocator::fromRow($method);
            // An unsupported method stays unusable until the customer or the shop changes it, like a missing one.
            if ($method === false || $account === null || !($this->gateway->checkoutMethods($account, $invoice['currency'])[$method['method_type']] ?? false)) {
                $this->lifecycle->methodRequiredInTransaction($db, $invoice, $instant, $correlationId);
                return ['state' => 'no_payment_method', 'invoice_id' => $invoiceId];
            }
            if (!is_string($invoice['bill_to_contact_email'])) return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            EmailPolicy::normalize($invoice['bill_to_contact_email']);
            $restored = $db->executeStatement("UPDATE commercial.renewal_collection_states SET state='ready', updated_at=now() WHERE invoice_id=? AND state='payment_method_required'", [$invoiceId]);
            if ($restored > 0) {
                $db->executeStatement("INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('system', ?, 'renewal.payment_method_restored', 'invoice', ?, ?, 'success')", [$invoice['commercial_account_id'], $invoiceId, $correlationId]);
                $db->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('subscription.payment_method_restored', 'invoice', ?, jsonb_build_object('invoice_id', ?::text, 'commercial_account_id', ?::text))", [$invoiceId, $invoiceId, $invoice['commercial_account_id']]);
            }
            $payment = $this->paymentCreator->createInTransaction($db, $invoice, $correlationId, 'system');
            if (!is_string($payment['id'] ?? null) || ($payment['status'] ?? null) !== 'pending') return ['state' => 'ineligible', 'invoice_id' => $invoiceId];
            if ($this->markCollecting($db, $invoiceId)) {
                $db->executeStatement("INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('system', ?, 'renewal.collection.started', 'payment', ?, ?, 'success')", [$invoice['commercial_account_id'], $payment['id'], $correlationId]);
                $db->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('subscription.renewal_collection_started', 'subscription', ?, jsonb_build_object('subscription_id', ?::text, 'invoice_id', ?::text, 'payment_id', ?::text, 'commercial_account_id', ?::text))", [$invoice['subscription_id'], $invoice['subscription_id'], $invoiceId, $payment['id'], $invoice['commercial_account_id']]);
            }
            return ['state' => 'ready', 'invoice_id' => $invoiceId, 'payment_id' => $payment['id'], 'subscription_id' => $invoice['subscription_id'], 'amount_minor' => $amount, 'currency' => $invoice['currency'], 'provider_method_reference' => $method['provider_method_reference'], 'saved_method_id' => $method['id'], 'method_type' => $method['method_type'], 'account' => $account];
        });
    }

    private function markCollecting(Connection $db, string $invoiceId): bool
    {
        return $db->executeStatement("UPDATE commercial.renewal_collection_states SET state='collecting', updated_at=now() WHERE invoice_id=? AND state IN ('ready','retry_wait')", [$invoiceId]) > 0;
    }

    /** @return array<string,mixed>|false */
    private function revalidateExecution(string $invoiceId, string $paymentId, string $attemptId, string $methodId, string $methodReference, string $providerAccountId): array|false
    {
        return $this->connection->transactional(function (Connection $db) use ($invoiceId, $paymentId, $attemptId, $methodId, $methodReference, $providerAccountId): array|false {
            $identity = $db->fetchAssociative('SELECT subscription_id, commercial_account_id FROM commercial.invoices WHERE id=?', [$invoiceId]);
            if ($identity === false) return false;
            $subscription = $db->fetchAssociative('SELECT status, auto_renew_enabled FROM commercial.subscriptions WHERE id=? FOR UPDATE', [$identity['subscription_id']]);
            $invoice = $db->fetchAssociative('SELECT status FROM commercial.invoices WHERE id=? FOR UPDATE', [$invoiceId]);
            $payment = $db->fetchAssociative('SELECT status FROM commercial.payments WHERE id=? AND invoice_id=? FOR UPDATE', [$paymentId, $invoiceId]);
            $collection = $db->fetchAssociative('SELECT state FROM commercial.renewal_collection_states WHERE invoice_id=? FOR UPDATE', [$invoiceId]);
            $attempt = $db->fetchAssociative('SELECT status, COALESCE(provider_payment_id, observed_provider_payment_id) AS provider_payment_id, provider_account_id, reconciliation_status, created_at FROM commercial.payment_attempts WHERE id=? AND payment_id=? FOR UPDATE', [$attemptId, $paymentId]);
            if ($subscription === false || $subscription['status'] !== 'active' || !in_array($subscription['auto_renew_enabled'], [true, 't', '1', 1], true) || $invoice === false || $invoice['status'] !== 'issued'
                || $payment === false || $payment['status'] !== 'pending' || $collection === false || $collection['state'] !== 'collecting'
                || $attempt === false || $attempt['status'] !== 'pending' || $attempt['provider_account_id'] !== $providerAccountId) return false;
            // A known provider payment is reconciled with GET; saved-card validity gates only a new CREATE.
            if (is_string($attempt['provider_payment_id'])) return $attempt;
            $method = $db->fetchAssociative('SELECT status, is_default, provider_method_reference, commercial_account_id, provider_account_id FROM commercial.saved_payment_methods WHERE id=? FOR UPDATE', [$methodId]);
            $provider = $db->fetchAssociative('SELECT status FROM commercial.payment_provider_accounts WHERE id=? FOR UPDATE', [$providerAccountId]);
            if ($method === false || $method['status'] !== 'active' || !$method['is_default']
                || $method['commercial_account_id'] !== $identity['commercial_account_id']
                || $method['provider_account_id'] !== $providerAccountId || $method['provider_method_reference'] !== $methodReference
                || $provider === false || $provider['status'] !== 'active') return false;
            return $attempt;
        });
    }

}
