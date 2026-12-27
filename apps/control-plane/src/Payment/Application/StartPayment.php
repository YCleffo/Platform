<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Billing\Domain\Money;
use ControlPlane\Identity\Domain\EmailPolicy;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class StartPayment
{
    public function __construct(
        private Connection $connection,
        private AccountAuthorization $authorization,
        private ProviderAccountLocator $accounts,
        private BeginPaymentAttempt $attempts,
        private CompletePaymentAttempt $completer,
        private ProcessAuthoritativeProviderPayment $processor,
        private PaymentProviderGateway $gateway,
    ) {
    }

    /** @return array<string, mixed> */
    public function start(
        string $controlUserId,
        string $commercialAccountId,
        string $paymentId,
        string $provider,
        string $method,
        bool $savePaymentMethod,
        string $idempotencyKey,
        string $correlationId,
        ?string $offerVersion = null,
        ?string $recurringVersion = null,
    ): array {
        if (!Uuid::isValid($controlUserId) || !Uuid::isValid($commercialAccountId) || !Uuid::isValid($paymentId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $provider = IdentifierPolicy::machineCode($provider, 24);
        $method = IdentifierPolicy::machineCode($method, 32);
        if (($offerVersion !== null && !Uuid::isValid($offerVersion))
            || ($recurringVersion !== null && (!$savePaymentMethod || $recurringVersion !== $offerVersion))) {
            throw new \InvalidArgumentException('Invalid checkout agreement.');
        }
        $idempotencyKey = IdentifierPolicy::opaqueKey($idempotencyKey);
        [$account, $payment, $attempt] = $this->prepare($controlUserId, $commercialAccountId, $paymentId, $idempotencyKey, $correlationId, $provider, $method, $savePaymentMethod, $offerVersion, $recurringVersion);
        return $this->dispatch($account, $payment, $attempt, $method, $savePaymentMethod, $correlationId);
    }

    /** @return array<string, mixed> */
    public function resume(string $userId, string $accountId, string $paymentId, string $attemptId, string $correlationId): array
    {
        foreach ([$userId, $accountId, $paymentId, $attemptId, $correlationId] as $id) {
            if (!Uuid::isValid($id)) {
                throw new \InvalidArgumentException('Invalid public identifier.');
            }
        }

        // A stale click must never fall back to allocating an attempt, even if a
        // webhook or an operator has already closed the one shown to the customer.
        [$account, $payment, $attempt] = $this->connection->transactional(function (Connection $connection) use ($userId, $accountId, $paymentId, $attemptId): array {
            $payment = $this->checkoutPayment($userId, $accountId, $paymentId);
            $attempt = CheckoutAttempts::forPayment($connection, $paymentId, $attemptId)[0] ?? null;
            if ($attempt === null || CheckoutAttempts::resumeUntil($attempt, $payment['status'], $userId) === null) {
                throw new \DomainException('This checkout cannot be resumed.');
            }
            $account = $this->accounts->active($attempt['provider_code']);
            if ($account->id !== $attempt['provider_account_id'] || $account->publicationId !== $attempt['publication_id']) {
                throw new \DomainException('The checkout provider has changed.');
            }
            $this->validateMethod($account, $payment, $attempt['method_type'], (bool) $attempt['save_payment_method']);

            return [$account, $payment, $attempt];
        });

        return $this->dispatch($account, $payment, $attempt, $attempt['method_type'], (bool) $attempt['save_payment_method'], $correlationId);
    }

    /**
     * @param array<string, mixed> $payment
     * @param array<string, mixed> $attempt
     * @return array<string, mixed>
     */
    private function dispatch(ProviderAccount $account, array $payment, array $attempt, string $method, bool $savePaymentMethod, string $correlationId): array
    {
        $paymentId = $attempt['payment_id'];
        $request = new ProviderPaymentRequest(
            Money::nonNegativeBigInt($payment['amount_minor']),
            (string) $payment['currency'],
            (string) $attempt['provider_request_key'],
            'Invoice ' . (string) $payment['invoice_id'],
            $paymentId,
            (string) $attempt['id'],
            (string) $payment['invoice_id'],
            $method,
            $savePaymentMethod,
        );

        if (is_string($attempt['provider_payment_id'])) {
            $providerPayment = $this->gateway->getPayment($account, $attempt['provider_payment_id']);
            $this->validateCheckoutResponse($providerPayment, $request);
        } else {
            if ($attempt['status'] !== 'pending') {
                throw new \DomainException('A terminal checkout attempt has no provider reference.');
            }
            if ($attempt['reconciliation_status'] === 'manual_review' || ProviderRequestWindow::expired((string) $attempt['created_at'])) {
                PaymentReconciliation::uncertain($this->connection, (string) $attempt['id']);
                throw new \DomainException('Payment attempt requires reconciliation.');
            }
            try {
                $providerPayment = $this->gateway->createPayment($account, $request);
            } catch (PaymentProviderException $exception) {
                if (!$exception->retryable && PaymentReconciliation::rejectionIsFinal($this->connection, $this->gateway, $account, (string) $attempt['id'])) {
                    $this->completer->complete((string) $attempt['id'], 'failed', $exception->errorCode, new \DateTimeImmutable('now'), $correlationId, onlyUnbound: true);
                } else {
                    PaymentReconciliation::uncertain($this->connection, (string) $attempt['id']);
                }
                throw $exception;
            }
            $this->validateCheckoutResponse($providerPayment, $request);
        }

        $this->processor->process($account, $providerPayment, $correlationId);

        $status = $providerPayment->status === 'canceled' ? 'cancelled' : $providerPayment->status;
        if ($status === 'pending' || $status === 'waiting_for_capture') {
            // A verified webhook may have settled the same attempt while CREATE or GET was in flight.
            // Read after binding, since a competing settlement can also win the bind lock.
            $current = $this->connection->fetchOne(
                'SELECT status FROM commercial.payment_attempts WHERE id=? AND payment_id=? AND provider_payment_id=?',
                [$attempt['id'], $paymentId, $providerPayment->id],
            );
            if ($current === 'succeeded' || $current === 'cancelled') {
                $status = $current;
            } elseif ($current !== 'pending') {
                throw new \DomainException('Checkout attempt is no longer available.');
            }
        }

        return [
            'payment_id' => $paymentId,
            'attempt_id' => $attempt['id'],
            'provider' => $account->providerCode,
            'method' => $method,
            'status' => $status,
            'confirmation' => $status !== 'pending' || $providerPayment->confirmationUrl === null ? null : [
                'type' => 'redirect',
                'url' => $providerPayment->confirmationUrl,
            ],
        ];
    }

    /** @return array<string, mixed> */
    private function checkoutPayment(string $userId, string $accountId, string $paymentId): array
    {
        $this->authorization->requirePermission($userId, $accountId, 'billing.manage');
        $payment = $this->connection->fetchAssociative('SELECT p.id, p.invoice_id, p.commercial_account_id, p.amount_minor, p.currency, p.status, i.bill_to_contact_email FROM commercial.payments p JOIN commercial.invoices i ON i.id = p.invoice_id WHERE p.id = ? AND p.commercial_account_id = ?', [$paymentId, $accountId]);
        if ($payment === false) {
            throw new \DomainException('Payment was not found.');
        }
        if (Money::nonNegativeBigInt($payment['amount_minor']) <= 0) {
            throw new \DomainException('Checkout requires a positive payment amount.');
        }

        return $payment;
    }

    /**
     * @return array{ProviderAccount, array<string, mixed>, array<string, mixed>}
     */
    private function prepare(string $userId, string $accountId, string $paymentId, string $idempotencyKey, string $correlationId, string $provider, string $method, bool $savePaymentMethod, ?string $offerVersion, ?string $recurringVersion): array
    {
        return $this->connection->transactional(function (Connection $connection) use ($userId, $accountId, $paymentId, $idempotencyKey, $correlationId, $provider, $method, $savePaymentMethod, $offerVersion, $recurringVersion): array {
            $payment = $this->checkoutPayment($userId, $accountId, $paymentId);
            $scope = 'payment.checkout.' . str_replace('-', '', strtolower($paymentId)) . '.' . $provider . '.' . $method;
            $input = ['payment_id' => strtolower($paymentId), 'provider' => $provider, 'method' => $method, 'save_payment_method' => $savePaymentMethod];
            if ($offerVersion !== null) {
                $input['offer_version'] = $offerVersion;
                $input['recurring_version'] = $recurringVersion;
            }
            $hash = hash('sha256', json_encode($input, JSON_THROW_ON_ERROR));
            $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$idempotencyKey]);
            if ($connection->fetchOne('SELECT scope FROM commercial.idempotency_keys WHERE idempotency_key = ? AND scope <> ? LIMIT 1', [$idempotencyKey, $scope]) !== false) {
                throw new \DomainException('Idempotency key was reused for a different request.');
            }
            $connection->executeStatement("INSERT INTO commercial.idempotency_keys (scope, idempotency_key, request_sha256, status, expires_at) VALUES (?, ?, decode(?, 'hex'), 'pending', now() + interval '24 hours') ON CONFLICT (scope, idempotency_key) DO NOTHING", [$scope, $idempotencyKey, $hash]);
            $record = $connection->fetchAssociative("SELECT encode(request_sha256, 'hex') AS request_hash, status, result_reference FROM commercial.idempotency_keys WHERE scope = ? AND idempotency_key = ? FOR UPDATE", [$scope, $idempotencyKey]);
            if ($record === false || !is_string($record['request_hash']) || !hash_equals($record['request_hash'], $hash)) {
                throw new \DomainException('Idempotency key was reused with a different request.');
            }
            $replay = $record['status'] === 'completed' && is_string($record['result_reference']);
            if (!$replay && $payment['status'] !== 'pending') {
                throw new \DomainException('Checkout requires a pending payment.');
            }
            if ($replay) {
                $attemptId = $record['result_reference'];
            } else {
                $existing = $connection->fetchAssociative(<<<'SQL'
SELECT a.id, a.provider_account_id, a.method_type, a.save_payment_method, c.publication_id
FROM commercial.payment_attempts a LEFT JOIN commercial.checkout_acceptances c ON c.payment_attempt_id = a.id
WHERE a.payment_id = ? AND a.status = 'pending' AND COALESCE(a.provider_payment_id, a.observed_provider_payment_id) IS NOT NULL AND a.renewal_method_id IS NULL
SQL, [$paymentId]);
                if ($existing !== false) {
                    if ($existing['method_type'] !== $method || (bool) $existing['save_payment_method'] !== $savePaymentMethod
                        || $existing['publication_id'] !== $offerVersion || ($savePaymentMethod && $recurringVersion !== $offerVersion)) {
                        throw new \DomainException('The pending checkout has different terms.');
                    }
                    $attemptId = $existing['id'];
                } else {
                    $providerAccount = $this->accounts->active($provider);
                    $attemptId = $this->beginCheckout($providerAccount, $payment, $userId, $method, $savePaymentMethod, $correlationId, $offerVersion, $recurringVersion);
                }
                $connection->executeStatement("UPDATE commercial.idempotency_keys SET status = 'completed', result_reference = ? WHERE scope = ? AND idempotency_key = ?", [$attemptId, $scope, $idempotencyKey]);
            }
            $attempt = $connection->fetchAssociative('SELECT id, payment_id, provider_account_id, method_type, provider_request_key, COALESCE(provider_payment_id, observed_provider_payment_id) AS provider_payment_id, status, reconciliation_status, created_at FROM commercial.payment_attempts WHERE id = ?', [$attemptId]);
            if ($attempt === false || $attempt['payment_id'] !== $paymentId
                || $attempt['method_type'] !== $method || (!$replay && $attempt['status'] !== 'pending')) {
                throw new \DomainException('Idempotent checkout result is unavailable.');
            }
            $providerAccount ??= $this->accounts->byId($attempt['provider_account_id']);
            if ($providerAccount->providerCode !== $provider || $attempt['provider_account_id'] !== $providerAccount->id) {
                throw new \DomainException('Idempotent checkout provider is unavailable.');
            }

            return [$providerAccount, $payment, $attempt];
        });
    }

    /** @param array<string, mixed> $payment */
    private function beginCheckout(ProviderAccount $providerAccount, array $payment, string $userId, string $method, bool $savePaymentMethod, string $correlationId, ?string $offerVersion, ?string $recurringVersion): string
    {
        if ($providerAccount->publicationId !== $offerVersion || ($savePaymentMethod && $recurringVersion !== $offerVersion)) {
            throw new \DomainException('The current merchant agreements must be accepted.');
        }
        $this->validateMethod($providerAccount, $payment, $method, $savePaymentMethod);
        $begun = $this->attempts->beginOrReuse($payment['id'], $providerAccount->id, $method, $correlationId, $savePaymentMethod);
        $attemptId = $begun['attempt_id'];
        if ($offerVersion !== null) {
            $this->connection->executeStatement(<<<'SQL'
INSERT INTO commercial.checkout_acceptances (payment_attempt_id, control_user_id, publication_id, recurring_accepted_at)
VALUES (?, ?, ?, CASE WHEN ? THEN now() END) ON CONFLICT (payment_attempt_id) DO NOTHING
SQL, [$attemptId, $userId, $offerVersion, $savePaymentMethod], [3 => \Doctrine\DBAL\ParameterType::BOOLEAN]);
            $stored = $this->connection->fetchAssociative('SELECT control_user_id, publication_id FROM commercial.checkout_acceptances WHERE payment_attempt_id = ?', [$attemptId]);
            if ($stored === false || $stored['control_user_id'] !== $userId || $stored['publication_id'] !== $offerVersion) {
                throw new \DomainException('The checkout has different acceptance evidence.');
            }
        }

        return $attemptId;
    }

    /** @param array<string, mixed> $payment */
    private function validateMethod(ProviderAccount $providerAccount, array $payment, string $method, bool $savePaymentMethod): void
    {
        $methods = $this->gateway->checkoutMethods($providerAccount, $payment['currency']);
        if (!isset($methods[$method])) {
            throw new \DomainException('Checkout method is unavailable for this currency or shop.');
        }
        if ($savePaymentMethod && !$methods[$method]) {
            throw new \InvalidArgumentException('The selected payment method cannot be saved.');
        }
        if (!is_string($payment['bill_to_contact_email'])) {
            throw new \DomainException('Checkout requires invoice customer email.');
        }
        EmailPolicy::normalize($payment['bill_to_contact_email']);
    }

    private function validateCheckoutResponse(ProviderPayment $providerPayment, ProviderPaymentRequest $request): void
    {
        if ($providerPayment->amountMinor !== $request->amountMinor || $providerPayment->currency !== $request->currency
            || ($providerPayment->metadata['payment_id'] ?? null) !== $request->paymentId
            || ($providerPayment->metadata['attempt_id'] ?? null) !== $request->attemptId
            || ($providerPayment->metadata['invoice_id'] ?? null) !== $request->invoiceId) {
            throw new \DomainException('Provider payment does not match the checkout request.');
        }
    }
}
