<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentFailure;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;

final class YooKassaCheckoutTest extends PaymentTestCase
{
    public function testPendingRubPaymentStartsSbpRedirectAndBindsProviderReference(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-checkout');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();

        $result = $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'yk-checkout-key', $this->uuid());

        self::assertSame('pending', $result['status']);
        self::assertSame('yookassa', $result['provider']);
        self::assertSame('sbp', $result['method']);
        self::assertSame('redirect', $result['confirmation']['type']);
        self::assertStringStartsWith('https://', $result['confirmation']['url']);
        self::assertCount(1, $gateway->createCalls);
        $attempt = $this->connection->fetchAssociative('SELECT id, method_type, provider_request_key, provider_payment_id, status FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]);
        self::assertIsArray($attempt);
        self::assertSame($result['attempt_id'], $attempt['id']);
        self::assertSame('sbp', $attempt['method_type']);
        self::assertFalse($gateway->createCalls[0][1]->savePaymentMethod);
        self::assertSame(0, $this->paymentReader()->get($owner, $account, $payment['id'])['refundable_minor']);
        self::assertSame($gateway->createCalls[0][1]->providerRequestKey, $attempt['provider_request_key']);
        self::assertNotNull($attempt['provider_payment_id']);
    }

    public function testSbpCannotSaveAMethodAndACancelledAttemptCanBeRetried(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('sbp-resume');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'sbp-pay', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);
        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', true, 'sbp-invalid', $this->uuid());
            self::fail('SBP cannot be saved.');
        } catch (\InvalidArgumentException $exception) {
            self::assertSame('The selected payment method cannot be saved.', $exception->getMessage());
        }
        self::assertSame([], $this->paymentReader()->get($owner, $account, $payment['id'])['attempts']);
        self::assertCount(0, $gateway->createCalls);

        $gateway->createCancellation = new ProviderPaymentFailure(ProviderPaymentFailure::RETRYABLE, 'insufficient_funds');
        $cancelled = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'sbp-first', $this->uuid());
        self::assertSame('cancelled', $cancelled['status']);
        self::assertNull($cancelled['confirmation']);
        $public = $this->paymentReader()->get($owner, $account, $payment['id']);
        self::assertSame('pending', $public['status']);
        self::assertSame('cancelled', $public['attempts'][0]['status']);
        self::assertSame(0, $public['refundable_minor']);

        $next = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'sbp-next', $this->uuid());
        self::assertNotSame($cancelled['attempt_id'], $next['attempt_id']);
        self::assertSame('pending', $next['status']);
        self::assertCount(2, $gateway->createCalls);
    }

    public function testSameAndDifferentLocalKeysReuseOneAttemptAndOneProviderPayment(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-idempotent');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-idempotent-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);

        $first = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'same-local-key', $this->uuid());
        $second = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'same-local-key', $this->uuid());
        $natural = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'different-local-key', $this->uuid());

        self::assertSame($first['attempt_id'], $second['attempt_id']);
        self::assertSame($first['attempt_id'], $natural['attempt_id']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]));
        self::assertCount(1, $gateway->createCalls);
        self::assertCount(2, $gateway->getCalls);
    }

    public function testSameCheckoutKeyReplaysAfterWebhookSettlementWithoutAnotherCharge(): void
    {
        [$owner, $account, , , , $subscription, $invoice] = $this->issuedRubInvoiceContext('yk-settled-replay');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'settled-replay-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);
        $first = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'settled-replay-key', $this->uuid());
        $request = $gateway->createCalls[0][1];
        $providerId = 'yk-' . str_replace('-', '', $first['attempt_id']);
        $gateway->payments[$providerId] = new ProviderPayment(
            $providerId, 'succeeded', true, $request->amountMinor, $request->currency,
            ['payment_id' => $payment['id'], 'attempt_id' => $first['attempt_id'], 'invoice_id' => $invoice['id']],
            null, new \DateTimeImmutable('2026-09-26T12:00:00Z'),
        );
        $this->yooKassaWebhook($gateway)->receive(
            json_encode(['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => $providerId]], JSON_THROW_ON_ERROR),
            'application/json', $this->uuid(),
        );

        $replay = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'settled-replay-key', $this->uuid());
        self::assertSame($first['attempt_id'], $replay['attempt_id']);
        self::assertSame('succeeded', $replay['status']);
        self::assertNull($replay['confirmation']);
        self::assertCount(1, $gateway->createCalls);
        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM commercial.invoices WHERE id = ?', [$invoice['id']]));
        self::assertSame('active', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id = ?', [$subscription]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action = 'payment.succeeded' AND resource_id = ?", [$payment['id']]));

        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'new-key-after-settlement', $this->uuid());
            self::fail('A new checkout after settlement was accepted.');
        } catch (\DomainException) {
            self::assertCount(1, $gateway->createCalls);
        }
    }

    public function testCheckoutRetryReadsPendingWebhookEvidenceWithoutAnotherCreate(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-webhook-retry');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-webhook-retry', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = fn() => $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'webhook-checkout', $this->uuid());
        $gateway->createFailure = PaymentProviderException::uncertain();
        try {
            $checkout();
            self::fail('The first response should be lost.');
        } catch (PaymentProviderException) {
            $request = $gateway->createCalls[0][1];
        }
        $gateway->payments['early'] = new ProviderPayment('early', 'pending', false, 1000, 'RUB',
            ['invoice_id' => $invoice['id'], 'payment_id' => $payment['id'], 'attempt_id' => $request->attemptId], 'https://yookassa.test/open', null);
        try {
            $this->yooKassaWebhook($gateway)->receive('{"type":"notification","event":"payment.succeeded","object":{"id":"early"}}', 'application/json', $this->uuid());
            self::fail('The pending provider response must not settle the invoice.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_state_not_final', $error->errorCode);
        }
        self::assertSame('https://yookassa.test/open', $checkout()['confirmation']['url']);
        self::assertCount(1, $gateway->createCalls);
        self::assertSame(['early', 'early'], array_column($gateway->getCalls, 1));
    }

    public function testUncertainCreateRemainsPendingAndRetryUsesSameRequest(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-uncertain');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-uncertain-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain();
        $checkout = $this->yooKassaCheckout($gateway);
        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'uncertain-key', $this->uuid());
            self::fail('An uncertain provider result must be surfaced.');
        } catch (PaymentProviderException $exception) {
            self::assertTrue($exception->retryable);
        }
        $attempt = $this->connection->fetchAssociative('SELECT id, provider_request_key, provider_payment_id, status FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]);
        self::assertIsArray($attempt);
        self::assertSame('pending', $attempt['status']);
        self::assertNull($attempt['provider_payment_id']);
        self::assertSame('pending_reconciliation', $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['reconciliation_status']);

        $retry = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'uncertain-key', $this->uuid());
        self::assertSame($attempt['id'], $retry['attempt_id']);
        self::assertNull($this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['reconciliation_status']);
        self::assertCount(2, $gateway->createCalls);
        self::assertSame($gateway->createCalls[0][1]->providerRequestKey, $gateway->createCalls[1][1]->providerRequestKey);
        self::assertEquals($gateway->createCalls[0][1], $gateway->createCalls[1][1]);
    }

    public function testExplicitResumeAfterReloadReusesTheAttemptAndCannotAllocateAfterBinding(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-resume');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-resume-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain();
        try {
            $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'lost-key', $this->uuid());
            self::fail('Expected a lost checkout response.');
        } catch (PaymentProviderException $exception) {
            self::assertTrue($exception->retryable);
        }
        $attempt = $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0];
        self::assertArrayNotHasKey('provider_request_key', $attempt);
        self::assertIsString($attempt['resume_until']);
        self::assertSame(strtotime($attempt['created_at']) + 86400, strtotime($attempt['resume_until']));
        $keys = $this->connection->fetchOne('SELECT count(*) FROM commercial.idempotency_keys');
        $checkout = $this->yooKassaCheckout($gateway);
        $gateway->createFailure = PaymentProviderException::uncertain();
        try {
            $checkout->resume($owner, $account, $payment['id'], $attempt['id'], $this->uuid());
            self::fail('A second timeout must remain uncertain.');
        } catch (PaymentProviderException $exception) {
            self::assertTrue($exception->retryable);
        }
        self::assertSame($attempt, $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]);
        $result = $checkout->resume($owner, $account, $payment['id'], $attempt['id'], $this->uuid());
        self::assertSame($attempt['id'], $result['attempt_id']);
        self::assertSame('redirect', $result['confirmation']['type']);
        self::assertNull($this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['resume_until']);
        try {
            $checkout->resume($owner, $account, $payment['id'], $attempt['id'], $this->uuid());
            self::fail('A stale tab cannot retry a bound checkout.');
        } catch (\DomainException) {
            self::assertCount(3, $gateway->createCalls);
        }
        self::assertEquals($gateway->createCalls[0], $gateway->createCalls[1]);
        self::assertEquals($gateway->createCalls[0], $gateway->createCalls[2]);
        self::assertSame($keys, $this->connection->fetchOne('SELECT count(*) FROM commercial.idempotency_keys'));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payment_attempts WHERE payment_id=?', [$payment['id']]));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['succeeded', 'succeeded', 'succeeded'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['canceled', 'cancelled', 'pending'])]
    public function testResumeCannotReopenTheProviderPageWhenAVerifiedWebhookSettledDuringDispatch(string $providerStatus, string $attemptStatus, string $paymentStatus): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-resume-webhook');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-resume-webhook-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain();
        $checkout = $this->yooKassaCheckout($gateway);
        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'resume-race-key', $this->uuid());
            self::fail('Expected a lost checkout response.');
        } catch (PaymentProviderException $exception) {
            self::assertTrue($exception->retryable);
        }
        $original = $gateway->createCalls[0][1];
        $gateway->onCreate = function () use ($original, $gateway, $providerStatus): void {
            $providerId = 'yk-' . str_replace('-', '', $original->attemptId);
            $gateway->payments[$providerId] = new ProviderPayment(
                $providerId, $providerStatus, $providerStatus === 'succeeded', $original->amountMinor, $original->currency,
                ['payment_id' => $original->paymentId, 'attempt_id' => $original->attemptId, 'invoice_id' => $original->invoiceId],
                null, $providerStatus === 'succeeded' ? new \DateTimeImmutable('now') : null,
            );
            $this->yooKassaWebhook($gateway)->receive(
                json_encode(['type' => 'notification', 'event' => 'payment.' . $providerStatus, 'object' => ['id' => $providerId]], JSON_THROW_ON_ERROR),
                'application/json', $this->uuid(),
            );
        };

        $result = $checkout->resume($owner, $account, $payment['id'], $original->attemptId, $this->uuid());
        $stored = $this->paymentReader()->get($owner, $account, $payment['id']);
        self::assertSame($paymentStatus, $stored['status']);
        self::assertCount(1, $stored['attempts']);
        self::assertSame($attemptStatus, $stored['attempts'][0]['status']);
        self::assertSame($original->attemptId, $result['attempt_id']);
        self::assertEquals($gateway->createCalls[0], $gateway->createCalls[1]);
        self::assertSame($providerStatus === 'succeeded' ? 1 : 0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action='payment.succeeded' AND resource_id=?", [$payment['id']]));
        self::assertSame($attemptStatus, $result['status']);
        self::assertNull($result['confirmation']);
    }

    public function testResumeIsScopedAndUnavailableOnceReconciliationHasEvidence(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-stale');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-stale-create', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);
        $viewer = $this->user();
        $this->connection->executeStatement("INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, 'technical')", [$viewer, $account]);
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, save_payment_method, provider_request_key, status, reconciliation_status) VALUES (?, ?, 'sbp', false, ?, 'pending', 'pending_reconciliation') RETURNING id", [$payment['id'], $provider, $this->uuid()]);
        self::assertIsString($attempt);
        self::assertNull($this->paymentReader()->get($viewer, $account, $payment['id'])['attempts'][0]['resume_until']);
        foreach ([$viewer, $this->user()] as $unauthorized) {
            try {
                $checkout->resume($unauthorized, $account, $payment['id'], $attempt, $this->uuid());
                self::fail('Billing permission is required on this account.');
            } catch (\Symfony\Component\Security\Core\Exception\AccessDeniedException) {
                self::assertCount(0, $gateway->createCalls);
            }
        }
        $foreignAccount = $this->account('yk-foreign');
        $foreignOwner = $this->connection->fetchOne('SELECT control_user_id FROM commercial.commercial_account_memberships WHERE commercial_account_id=?', [$foreignAccount]);
        self::assertIsString($foreignOwner);
        foreach ([
            [$owner, $account, $payment['id'], $this->uuid()],
            [$owner, $account, $this->uuid(), $attempt],
            [$foreignOwner, $foreignAccount, $payment['id'], $attempt],
        ] as [$userId, $accountId, $paymentId, $attemptId]) {
            try {
                $checkout->resume($userId, $accountId, $paymentId, $attemptId, $this->uuid());
                self::fail('An unrelated account, payment or attempt cannot be used.');
            } catch (\DomainException) {
                self::assertCount(0, $gateway->createCalls);
            }
        }
        foreach ([
            "lookup_cursor='more', lookup_match='candidate'",
            "lookup_cursor=NULL, lookup_match=NULL, reconciliation_status='manual_review'",
            "reconciliation_status='pending_reconciliation', observed_provider_payment_id='observed'",
        ] as $update) {
            $this->connection->executeStatement("UPDATE commercial.payment_attempts SET $update WHERE id=?", [$attempt]);
            self::assertNull($this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['resume_until']);
            try {
                $checkout->resume($owner, $account, $payment['id'], $attempt, $this->uuid());
                self::fail('Reconciliation evidence or manual review must block a stale click.');
            } catch (\DomainException) {
                self::assertCount(0, $gateway->createCalls);
            }
        }
    }

    public function testUnsupportedMoneyAndAmbiguousConfigurationFailBeforeProviderRequest(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedInvoiceContext('yk-usd');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-usd-create', $this->uuid());
        $this->yooKassaProviderAccount('one');
        $gateway = new FakePaymentProviderGateway();
        try {
            $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'usd-key', $this->uuid());
            self::fail('USD checkout must be rejected.');
        } catch (\DomainException $exception) {
            self::assertSame('Checkout method is unavailable for this currency or shop.', $exception->getMessage());
        }
        self::assertCount(0, $gateway->createCalls);

        [$rubOwner, $rubAccount, , , , , $rubInvoice] = $this->issuedRubInvoiceContext('yk-ambiguous');
        $rubPayment = $this->paymentCreator()->create($rubOwner, $rubAccount, $rubInvoice['id'], 'yk-ambiguous-create', $this->uuid());
        $this->yooKassaProviderAccount('two');
        try {
            $this->yooKassaCheckout($gateway)->start($rubOwner, $rubAccount, $rubPayment['id'], 'yookassa', 'sbp', false, 'ambiguous-key', $this->uuid());
            self::fail('Ambiguous configuration must fail closed.');
        } catch (\DomainException $exception) {
            self::assertSame('Payment provider configuration is ambiguous.', $exception->getMessage());
        }
        self::assertCount(0, $gateway->createCalls);
    }

    public function testDefinitiveProviderRejectionFailsAttemptButAllowsFreshRetry(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-rejected');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-rejected-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $gateway->createFailure = PaymentProviderException::definitive('provider_authentication_failed');
        $checkout = $this->yooKassaCheckout($gateway);

        try {
            $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'rejected-key', $this->uuid());
            self::fail('Definitive provider rejection was expected.');
        } catch (PaymentProviderException $exception) {
            self::assertFalse($exception->retryable);
        }
        self::assertSame('failed', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]));
        self::assertSame('provider_authentication_failed', $this->connection->fetchOne('SELECT failure_code FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]));
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id = ?', [$payment['id']]));

        $retry = $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'fresh-key', $this->uuid());
        self::assertSame('pending', $retry['status']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.payment_attempts WHERE payment_id = ?', [$payment['id']]));
    }

    public function testRejectionAfterAnUnknownResultClosesTheAttemptOnlyWhenTheProviderHasNoPayment(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-late-rejection');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-late-rejection-create', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $checkout = $this->yooKassaCheckout($gateway);
        $start = function (PaymentProviderException $failure) use ($gateway, $checkout, $owner, $account, $payment): void {
            $gateway->createFailure = $failure;
            try {
                $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'late-rejection-key', $this->uuid());
                self::fail('The provider failure must be surfaced.');
            } catch (PaymentProviderException $exception) {
                self::assertSame($failure, $exception);
            }
        };
        $attempt = fn (): array => $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0];
        $start(PaymentProviderException::uncertain());

        $gateway->lookupFailure = PaymentProviderException::definitive('provider_authentication_failed');
        $start(PaymentProviderException::definitive('provider_authentication_failed'));
        self::assertSame(['pending', 'pending_reconciliation'], [$attempt()['status'], $attempt()['reconciliation_status']]);

        $gateway->lookupFailure = null;
        $gateway->lookupPages = ['' => ['ids' => [], 'cursor' => 'page2'], 'page2' => ['ids' => ['yk-first-request'], 'cursor' => null]];
        $start(PaymentProviderException::definitive('invalid_provider_request'));
        self::assertSame(['pending', 'pending_reconciliation'], [$attempt()['status'], $attempt()['reconciliation_status']]);

        $gateway->lookupPages = [];
        $start(PaymentProviderException::definitive('invalid_provider_request'));
        self::assertSame(['failed', 'invalid_provider_request', null],
            [$attempt()['status'], $attempt()['failure_code'], $attempt()['reconciliation_status']]);

        self::assertSame('pending', $checkout->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'late-rejection-new-key', $this->uuid())['status']);
        self::assertSame(2, (int) $this->connection->fetchOne('SELECT count(DISTINCT provider_request_key) FROM commercial.payment_attempts WHERE payment_id=?', [$payment['id']]));
    }

    public function testExplicitResumeStopsAtTwentyFourHoursEvenWithNoProviderEvidence(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-limit');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-limit-create', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, save_payment_method, provider_request_key, status, reconciliation_status, created_at) VALUES (?, ?, 'sbp', false, ?, 'pending', 'pending_reconciliation', now() - interval '24 hours') RETURNING id", [$payment['id'], $provider, $this->uuid()]);
        self::assertIsString($attempt);
        self::assertNull($this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['resume_until']);
        try {
            $this->yooKassaCheckout($gateway)->resume($owner, $account, $payment['id'], $attempt, $this->uuid());
            self::fail('Resume at or beyond the deadline cannot send a request.');
        } catch (\DomainException) {
            self::assertCount(0, $gateway->createCalls);
            self::assertSame('pending_reconciliation', $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['reconciliation_status']);
        }
    }

    public function testUncertainAttemptOutsideProviderWindowRequiresReconciliation(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-window');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-window-create', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, created_at) VALUES (?, ?, 'sbp', ?, 'pending', now() - interval '25 hours') RETURNING id", [$payment['id'], $provider, 'old-provider-request']);
        self::assertIsString($attempt);
        $gateway = new FakePaymentProviderGateway();

        try {
            $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'old-window-key', $this->uuid());
            self::fail('An old uncertain attempt must require reconciliation.');
        } catch (\DomainException $exception) {
            self::assertSame('Payment attempt requires reconciliation.', $exception->getMessage());
        }
        self::assertCount(0, $gateway->createCalls);
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id = ?', [$attempt]));
    }
}
