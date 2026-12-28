<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Analytics\Application\GetAccountAnalytics;
use ControlPlane\Audit\Application\ListAccountAuditEvents;
use ControlPlane\Infrastructure\Console\ReconcilePaymentsCommand;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Usage\Application\CurrentUsage;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class YooKassaReconciliationTest extends PaymentTestCase
{
    public function testSuccessfulReviewPublishesSettlementWithoutTheOperatorsRequestId(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('journal-payment-settlement');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'journal-review', $this->uuid());
        $attempt = $this->unboundAttempt($payment['id'], '25 hours', 'manual_review');
        $actor = $this->integrationOperator('payment')->id();
        $correlation = $this->uuid();
        $gateway = new FakePaymentProviderGateway();
        $gateway->payments['payment-review'] = new ProviderPayment('payment-review', 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']], null, new \DateTimeImmutable());
        self::assertSame(1, $this->yooKassaReconciliation($gateway)->review($actor, $attempt, 'payment-review', $correlation)['completed']);
        $events = new ListAccountAuditEvents($this->connection, new AccountAuthorization($this->connection));
        $items = $events->forUser($owner, $account)['items'];
        self::assertContains('payment.succeeded', array_column($items, 'action'));
        self::assertContains('invoice.paid', array_column($items, 'action'));
        self::assertNotContains($correlation, array_column($items, 'correlation_id'));
        self::assertNotContains($actor, array_column($items, 'actor_id'));
    }

    public function testOperatorChecksStayPrivateInTheAccountJournalAndAllItsStatistics(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('journal-payment-review');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'review-payment', $this->uuid());
        $attempt = $this->unboundAttempt($payment['id'], '25 hours', 'manual_review');
        $actor = $this->integrationOperator('payment')->id();
        $auth = new AccountAuthorization($this->connection);
        $events = new ListAccountAuditEvents($this->connection, $auth);
        $analytics = new GetAccountAnalytics($this->connection, $auth, new CurrentUsage($this->connection, $auth));
        $page = $events->forUser($owner, $account, 1);
        $counts = $analytics->forUser($owner, $account)['audit'];
        $gateway = new FakePaymentProviderGateway();
        $service = $this->yooKassaReconciliation($gateway);
        $gateway->payments['review-reference'] = PaymentProviderException::uncertain();
        $gateway->lookupFailure = PaymentProviderException::uncertain();
        $this->assertRefused(fn() => $service->review($actor, $attempt, 'review-reference', $this->uuid()));
        $this->assertRefused(fn() => $service->closeMissing($actor, $attempt, $this->uuid()));
        self::assertSame(['payment.review_requested', 'payment.absence_check_requested'], $this->connection->fetchFirstColumn(
            'SELECT action FROM commercial.audit_events WHERE resource_id=? AND actor_id=? ORDER BY id', [$attempt, $actor],
        ));
        foreach (['payment.review', 'payment.absence'] as $prefix) {
            self::assertSame(['items' => [], 'next_cursor' => null], $events->forUser($owner, $account, action: $prefix));
        }
        self::assertEquals($page, $events->forUser($owner, $account, 1));
        self::assertSame($counts, $analytics->forUser($owner, $account)['audit']);

        $gateway->lookupFailure = null;
        $correlation = $this->uuid();
        self::assertSame(1, $service->closeMissing($actor, $attempt, $correlation)['completed']);
        $failures = $events->forUser($owner, $account, action: 'payment.attempt.failed')['items'];
        self::assertCount(1, $failures);
        self::assertNull($failures[0]['correlation_id']);
        self::assertEquals(new \stdClass(), $failures[0]['metadata']);
        self::assertSame('provider_payment_not_found', $this->connection->fetchOne(
            "SELECT metadata->>'failure_code' FROM commercial.audit_events WHERE resource_id=? AND correlation_id=? AND action='payment.attempt.failed'",
            [$attempt, $correlation],
        ));
    }

    public function testEmptySearchDuringCheckoutCannotPreventTheOriginalResponseFromBinding(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-inflight');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'inflight-payment', $this->uuid());
        $this->yooKassaProviderAccount();
        $gateway = new FakePaymentProviderGateway();
        $gateway->onCreate = function () use ($gateway): void {
            self::assertSame(1, $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid())['pending']);
        };
        $result = $this->yooKassaCheckout($gateway)->start($owner, $account, $payment['id'], 'yookassa', 'sbp', false, 'inflight-create', $this->uuid());
        $attempt = $this->connection->fetchAssociative('SELECT provider_payment_id, reconciliation_status, status FROM commercial.payment_attempts WHERE id=?', [$result['attempt_id']]);
        self::assertIsArray($attempt);
        self::assertSame([array_key_first($gateway->payments), null, 'pending'], array_values($attempt));
        self::assertCount(1, $gateway->createCalls);
        self::assertSame([null], $gateway->lookupCalls);
    }

    public function testEmptySearchAtTheRequestWindowBoundaryStillRequiresManualReview(): void
    {
        $start = new \DateTimeImmutable('+1 day');
        $createdAt = $start->format(DATE_ATOM);
        self::assertFalse(ProviderRequestWindow::expired($createdAt, $start->modify('+86399 seconds')));
        self::assertTrue(ProviderRequestWindow::expired($createdAt, $start->modify('+86400 seconds')));
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-boundary');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'boundary-payment', $this->uuid());
        $attempt = $this->unboundAttempt($payment['id'], '24 hours');
        $gateway = new FakePaymentProviderGateway();
        $service = $this->yooKassaReconciliation($gateway);
        self::assertSame(1, $service->reconcile(10, $this->uuid())['pending']);
        self::assertSame('manual_review', $this->connection->fetchOne('SELECT reconciliation_status FROM commercial.payment_attempts WHERE id=?', [$attempt]));
        self::assertSame(0, $service->reconcile(10, $this->uuid())['selected']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testLostCreateResponseIsRecoveredAcrossSearchPagesByReadOnlyProviderCalls(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-auto-lookup');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-auto-lookup-pay', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, created_at) VALUES (?, ?, 'sbp', ?, 'pending', now()-interval '25 hours') RETURNING id", [$payment['id'], $provider, 'yk-orphan-lookup']);
        $gateway = new FakePaymentProviderGateway();
        $gateway->lookupPages = [
            '' => ['ids' => ['yk-recovered'], 'cursor' => 'page2'],
            'page2' => ['ids' => [], 'cursor' => null],
        ];
        $gateway->payments['yk-recovered'] = new ProviderPayment('yk-recovered', 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']], null, new \DateTimeImmutable());
        $service = $this->yooKassaReconciliation($gateway);
        self::assertSame(1, $service->reconcile(10, $this->uuid())['pending']);
        self::assertSame([], $gateway->getCalls);
        self::assertSame(1, $service->reconcile(10, $this->uuid())['completed']);
        self::assertSame('succeeded', $this->paymentReader()->get($owner, $account, $payment['id'])['status']);
        self::assertSame(0, $service->reconcile(10, $this->uuid())['selected']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testAmbiguousProviderSearchRequiresReviewButLateWebhookCanStillResolveIt(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-manual-review');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'manual-review-pay', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, created_at) VALUES (?, ?, 'sbp', ?, 'pending', now()-interval '25 hours') RETURNING id", [$payment['id'], $provider, 'yk-orphan-review']);
        $gateway = new FakePaymentProviderGateway();
        $gateway->lookupPages = ['' => ['ids' => ['provider1', 'provider2'], 'cursor' => null]];
        $service = $this->yooKassaReconciliation($gateway);
        self::assertSame(1, $service->reconcile(10, $this->uuid())['pending']);
        self::assertSame('manual_review', $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['reconciliation_status']);
        self::assertSame(0, $service->reconcile(10, $this->uuid())['selected']);
        self::assertSame([], $gateway->getCalls);
        $gateway->payments['provider1'] = new ProviderPayment('provider1', 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']], null, new \DateTimeImmutable());
        $body = json_encode(['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider1']], JSON_THROW_ON_ERROR);
        self::assertSame(['status' => 'processed'], $this->yooKassaWebhook($gateway)->receive($body, 'application/json', $this->uuid()));
        $result = $this->paymentReader()->get($owner, $account, $payment['id']);
        self::assertSame('succeeded', $result['status']);
        self::assertNull($result['attempts'][0]['reconciliation_status']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testOperatorReopensPaymentOnlyWhenTheProviderHasNeverReceivedTheAttempt(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-missing');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-missing-pay', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, created_at) VALUES (?, ?, 'sbp', ?, 'pending', now()-interval '25 hours') RETURNING id", [$payment['id'], $provider, 'yk-missing']);
        self::assertIsString($attempt);
        $gateway = new FakePaymentProviderGateway();
        $service = $this->yooKassaReconciliation($gateway);
        $service->reconcile(10, $this->uuid());
        $state = fn(): mixed => $this->connection->fetchOne('SELECT reconciliation_status FROM commercial.payment_attempts WHERE id=?', [$attempt]);
        self::assertSame('manual_review', $state());
        $actor = $this->integrationOperator('payment')->id();

        try {
            $service->closeMissing($owner, $attempt, $this->uuid());
            self::fail('A customer must not close an attempt.');
        } catch (AccessDeniedException) {
        }
        $gateway->lookupFailure = PaymentProviderException::uncertain();
        $this->assertRefused(fn() => $service->closeMissing($actor, $attempt, $this->uuid()));
        $gateway->lookupFailure = null;
        $gateway->lookupPages = ['' => ['ids' => ['one'], 'cursor' => 'next'], 'next' => ['ids' => ['two'], 'cursor' => null]];
        $this->assertRefused(fn() => $service->closeMissing($actor, $attempt, $this->uuid()));
        $gateway->lookupPages = [];
        self::assertSame('manual_review', $state());
        self::assertSame(1, $service->closeMissing($actor, $attempt, $this->uuid())['completed']);
        $result = $this->paymentReader()->get($owner, $account, $payment['id']);
        self::assertSame('pending', $result['status']);
        self::assertSame(['failed', 'provider_payment_not_found', null], [
            $result['attempts'][0]['status'], $result['attempts'][0]['failure_code'], $result['attempts'][0]['reconciliation_status'],
        ]);
        self::assertSame([], $gateway->createCalls);
        self::assertContains('payment.absence_check_requested', $this->connection->fetchFirstColumn('SELECT action FROM commercial.audit_events WHERE resource_id=?', [$attempt]));
        // The invoice is payable again with a new attempt.
        $fresh = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid())['attempt_id'];
        self::assertNotSame($attempt, $fresh);
        // This request may still be repeated with its key, so an empty search proves nothing.
        $this->connection->executeStatement("UPDATE commercial.payment_attempts SET reconciliation_status='pending_reconciliation' WHERE id=?", [$fresh]);
        $this->assertRefused(fn() => $service->closeMissing($actor, $fresh, $this->uuid()));
    }

    private function assertRefused(callable $operation): void
    {
        try {
            $operation();
            self::fail('The attempt must stay open.');
        } catch (PaymentProviderException|\DomainException) {
            self::addToAssertionCount(1);
        }
    }

    public function testTemporaryProviderFailureKeepsAnOldAttemptInAutomaticReconciliation(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-late-outage');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-late-outage-pay', $this->uuid());
        $attempt = $this->unboundAttempt($payment['id'], '25 hours');
        $gateway = new FakePaymentProviderGateway();
        $gateway->lookupFailure = PaymentProviderException::uncertain();
        $service = $this->yooKassaReconciliation($gateway);

        self::assertSame(1, $service->reconcile(10, $this->uuid())['failed']);
        self::assertSame('pending_reconciliation', $this->paymentReader()->get($owner, $account, $payment['id'])['attempts'][0]['reconciliation_status']);

        $gateway->lookupFailure = null;
        $gateway->lookupPages = ['' => ['ids' => ['yk-after-outage'], 'cursor' => null]];
        $gateway->payments['yk-after-outage'] = new ProviderPayment('yk-after-outage', 'succeeded', true, 1000, 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']], null, new \DateTimeImmutable());
        self::assertSame(1, $service->reconcile(10, $this->uuid())['completed']);
        self::assertSame('succeeded', $this->paymentReader()->get($owner, $account, $payment['id'])['status']);
    }

    public function testOperatorCanRecoverAnUnboundAttemptOnlyFromMatchingProviderEvidence(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('yk-recover-unbound');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-recover-payment', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, created_at) VALUES (?, ?, 'sbp', ?, 'pending', now() - interval '25 hours') RETURNING id", [$payment['id'], $provider, 'lost-yk-reference']);
        self::assertIsString($attempt);
        $gateway = new FakePaymentProviderGateway();
        $service = $this->yooKassaReconciliation($gateway);
        $command = new CommandTester(new ReconcilePaymentsCommand($service));
        $reference = 'yk-lost-reference';
        $options = ['--attempt-id' => $attempt, '--provider-payment-id' => $reference];
        $metadata = ['payment_id' => $payment['id'], 'attempt_id' => $attempt, 'invoice_id' => $invoice['id']];
        self::assertSame(2, $command->execute(['--attempt-id' => $attempt]));
        self::assertSame([], $gateway->getCalls);
        foreach ([
            new ProviderPayment($reference, 'pending', false, 999, 'RUB', $metadata, null, null),
            new ProviderPayment($reference, 'pending', false, 1000, 'RUB', ['attempt_id' => $this->uuid()] + $metadata, null, null),
            new ProviderPayment('different', 'pending', false, 1000, 'RUB', $metadata, null, null),
        ] as $mismatch) {
            $gateway->payments[$reference] = $mismatch;
            self::assertSame(1, $command->execute($options));
            self::assertNull($this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$attempt]));
        }
        $gateway->payments[$reference] = new ProviderPayment($reference, 'pending', false, 1000, 'RUB', $metadata, null, null);
        self::assertSame(0, $command->execute($options));
        self::assertSame($reference, $this->connection->fetchOne('SELECT provider_payment_id FROM commercial.payment_attempts WHERE id=?', [$attempt]));
        $gateway->payments[$reference] = new ProviderPayment($reference, 'canceled', false, 1000, 'RUB', $metadata, null, null);
        self::assertSame(1, $service->reconcile(1000, $this->uuid())['completed']);
        self::assertSame('cancelled', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id=?', [$attempt]));
        self::assertSame([], $gateway->createCalls);
    }

    public function testReconciliationCompletesSuccessAndLeavesPendingUntouched(): void
    {
        [$owner, $account, , , , $subscription, $invoice] = $this->issuedRubInvoiceContext('yk-reconcile-success');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'yk-reconcile-create', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
        $providerId = 'yk-reconcile-success-provider';
        $this->attemptBinder()->bind($attempt['attempt_id'], $providerId);
        $gateway = new FakePaymentProviderGateway();
        $gateway->payments[$providerId] = new ProviderPayment(
            $providerId,
            'succeeded',
            true,
            1000,
            'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt['attempt_id'], 'invoice_id' => $invoice['id']],
            null,
            new \DateTimeImmutable('2026-09-26T13:00:00Z'),
        );

        $result = $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid());

        self::assertSame(['selected' => 1, 'completed' => 1, 'pending' => 0, 'failed' => 0], $result);
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id = ?', [$payment['id']]));
        self::assertSame('active', $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id = ?', [$subscription]));

        [$pendingOwner, $pendingAccount, , , , , $pendingInvoice] = $this->issuedRubInvoiceContext('yk-reconcile-pending');
        $pendingPayment = $this->paymentCreator()->create($pendingOwner, $pendingAccount, $pendingInvoice['id'], 'yk-reconcile-pending-create', $this->uuid());
        $pendingAttempt = $this->attemptBeginner()->begin($pendingPayment['id'], $provider, 'sbp', $this->uuid());
        $pendingProviderId = 'yk-reconcile-pending-provider';
        $this->attemptBinder()->bind($pendingAttempt['attempt_id'], $pendingProviderId);
        $gateway->payments[$pendingProviderId] = new ProviderPayment(
            $pendingProviderId,
            'pending',
            false,
            1000,
            'RUB',
            ['payment_id' => $pendingPayment['id'], 'attempt_id' => $pendingAttempt['attempt_id'], 'invoice_id' => $pendingInvoice['id']],
            'https://yookassa.test/confirmation/pending',
            null,
        );

        $pendingResult = $this->yooKassaReconciliation($gateway)->reconcile(10, $this->uuid());
        self::assertSame(['selected' => 1, 'completed' => 0, 'pending' => 1, 'failed' => 0], $pendingResult);
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id = ?', [$pendingAttempt['attempt_id']]));
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id = ?', [$pendingPayment['id']]));
    }

    private function unboundAttempt(string $paymentId, string $age, ?string $reconciliation = null): string
    {
        $attempt = $this->connection->fetchOne("INSERT INTO commercial.payment_attempts (payment_id, provider_account_id, method_type, provider_request_key, status, reconciliation_status, created_at)
            VALUES (?, ?, 'sbp', ?, 'pending', ?, now()-?::interval) RETURNING id", [$paymentId, $this->yooKassaProviderAccount(), 'key-' . $paymentId, $reconciliation, $age]);
        self::assertIsString($attempt);

        return $attempt;
    }
}
