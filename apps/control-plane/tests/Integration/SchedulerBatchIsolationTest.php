<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Billing\Application\IssueRenewalInvoice;
use ControlPlane\Fiscalization\Application\ReconcileReceipts;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Refund\Application\ReconcileRefunds;
use ControlPlane\Subscription\Application\AdvanceSubscriptionPeriod;
use ControlPlane\Subscription\Application\ExpireSubscription;
use ControlPlane\Subscription\Application\SubscriptionPeriodCalculator;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;

/** One record that cannot be processed must not hold back the rest of a scheduled batch. */
final class SchedulerBatchIsolationTest extends RefundTestCase
{
    public function testRenewalInvoicesAreIssuedIndependently(): void
    {
        [$broken, $healthy] = $this->endedSubscriptions('isolated-issue');
        $this->rejectWrites('invoices', 'subscription_id', $broken);
        $issuer = new IssueRenewalInvoice($this->connection, new SubscriptionPeriodCalculator());

        $this->expectIncompleteBatch(fn () => $issuer->prepareDue(new \DateTimeImmutable('2000-02-01T00:00:01Z'), 0, 2, $this->uuid()), 1);

        self::assertSame(0, $this->renewals($broken));
        self::assertSame(1, $this->renewals($healthy));
    }

    public function testPaidPeriodsAdvanceIndependently(): void
    {
        [$broken, $healthy] = $this->endedSubscriptions('isolated-advance', paidRenewal: true);
        $this->rejectWrites('usage_periods', 'subscription_id', $broken);

        $this->expectIncompleteBatch(fn () => (new AdvanceSubscriptionPeriod($this->connection))->advanceDue(new \DateTimeImmutable('2000-02-01T00:00:01Z'), 2, $this->uuid()), 1);

        self::assertStringStartsWith('2000-01-01', $this->periodStart($broken));
        self::assertStringStartsWith('2000-02-01', $this->periodStart($healthy));
    }

    public function testSubscriptionsExpireIndependently(): void
    {
        [$broken, $healthy] = $this->endedSubscriptions('isolated-expire');
        $this->rejectWrites('subscriptions', 'id', $broken);

        $this->expectIncompleteBatch(fn () => (new ExpireSubscription($this->connection))->expireDue(new \DateTimeImmutable('2000-02-01T00:00:01Z'), 2, $this->uuid()), 1);

        self::assertSame(['active', 'expired'], array_map(fn (string $id): mixed => $this->connection->fetchOne('SELECT status FROM commercial.subscriptions WHERE id=?', [$id]), [$broken, $healthy]));
        self::assertFalse((bool) $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', ['renewal-execution:' . $broken]));
    }

    public function testPendingPaymentsRotateAcrossBoundedReconciliationRuns(): void
    {
        $gateway = new FakePaymentProviderGateway();
        $provider = $this->yooKassaProviderAccount('rotate-payments');
        $references = [];
        foreach (['rotate-payment-a', 'rotate-payment-b'] as $suffix) {
            [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext($suffix);
            $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], $suffix . '-key', $this->uuid());
            $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
            $reference = 'yk-' . $attempt['attempt_id'];
            $this->attemptBinder()->bind($attempt['attempt_id'], $reference);
            $gateway->payments[$reference] = new ProviderPayment($reference, 'pending', false, $invoice['total_minor'], 'RUB',
                ['payment_id' => $payment['id'], 'attempt_id' => $attempt['attempt_id'], 'invoice_id' => $invoice['id']], null, null);
            $references[] = $reference;
        }
        $service = $this->yooKassaReconciliation($gateway);
        $count = (int) $this->connection->fetchOne(<<<'SQL'
SELECT count(*) FROM commercial.payment_attempts a
JOIN commercial.payment_provider_accounts p ON p.id=a.provider_account_id
WHERE a.status='pending' AND a.provider_payment_id IS NOT NULL AND p.provider_code='yookassa'
SQL);
        for ($i = 0; $i < $count; ++$i) {
            self::assertSame(1, $service->reconcile(1, $this->uuid())['selected']);
        }
        self::assertEqualsCanonicalizing($references, array_intersect(array_column($gateway->getCalls, 1), $references));
    }

    public function testPendingRefundsRotateAcrossBoundedReconciliationRuns(): void
    {
        $gateway = new FakeRefundProviderGateway();
        $refunds = [];
        foreach (['rotate-refund-a', 'rotate-refund-b'] as $suffix) {
            [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment($suffix);
            $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], $suffix . '-key', $this->uuid());
            $this->approveRefund($refund['id']);
            $refunds[] = $refund['id'];
        }
        $service = new ReconcileRefunds($this->connection, $this->refundSubmission($gateway));
        $count = (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.refunds WHERE status='pending'");
        for ($i = 0; $i < $count; ++$i) {
            self::assertSame(1, $service->reconcile(1, $this->uuid())['selected']);
        }
        self::assertEqualsCanonicalizing($refunds, array_intersect(array_column(array_column($gateway->createCalls, 1), 'refundId'), $refunds));
    }

    public function testPendingReceiptsRotateAcrossBoundedReconciliationRuns(): void
    {
        $payments = [];
        foreach (['rotate-receipt-a', 'rotate-receipt-b'] as $suffix) {
            [, , , , , , $payments[]] = $this->succeededRefundablePayment($suffix);
        }
        $gateway = new \ControlPlane\Tests\Support\FakeFiscalReceiptProviderGateway();
        $service = new ReconcileReceipts($this->connection, $this->receiptSubmission($gateway));
        $count = (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.receipts WHERE status='pending'");
        for ($i = 0; $i < $count; ++$i) {
            self::assertSame(1, $service->reconcile(1, $this->uuid())['selected']);
        }
        self::assertEqualsCanonicalizing($payments, array_intersect(array_column(array_column($gateway->createCalls, 1), 'providerPaymentId'), $payments));
    }

    public function testPaymentsAreReconciledIndependently(): void
    {
        $gateway = new FakePaymentProviderGateway();
        $attempts = [];
        $provider = $this->yooKassaProviderAccount('isolated-payments');
        foreach (['isolated-payment-a', 'isolated-payment-b'] as $suffix) {
            [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext($suffix);
            $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], $suffix . '-key', $this->uuid());
            $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
            $reference = 'yk-' . $attempt['attempt_id'];
            $this->attemptBinder()->bind($attempt['attempt_id'], $reference);
            $gateway->payments[$reference] = new ProviderPayment($reference, 'canceled', false, $invoice['total_minor'], 'RUB',
                ['payment_id' => $payment['id'], 'attempt_id' => $attempt['attempt_id'], 'invoice_id' => $invoice['id']], null, null);
            $attempts[] = $attempt['attempt_id'];
        }
        $this->rejectWrites('payment_attempts', 'id', $attempts[0]);

        $result = $this->yooKassaReconciliation($gateway)->reconcile(1000, $this->uuid());

        self::assertSame(1, $result['completed']);
        self::assertGreaterThanOrEqual(1, $result['failed']);
        self::assertSame(['pending', 'cancelled'], array_map(fn (string $id): mixed => $this->connection->fetchOne('SELECT status FROM commercial.payment_attempts WHERE id=?', [$id]), $attempts));
    }

    public function testRefundsAreReconciledIndependently(): void
    {
        $gateway = new FakeRefundProviderGateway();
        $refunds = [];
        foreach (['isolated-refund-a', 'isolated-refund-b'] as $suffix) {
            [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment($suffix);
            $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], $suffix . '-key', $this->uuid());
            $this->approveRefund($refund['id']);
            $reference = 'refund-' . $refund['id'];
            $this->connection->executeStatement('UPDATE commercial.refunds SET provider_refund_id=? WHERE id=?', [$reference, $refund['id']]);
            $gateway->refunds[$reference] = new ProviderRefund($reference, $providerPayment, 'canceled', 1000, 'RUB', null, $refund['id']);
            $refunds[] = $refund['id'];
        }
        $this->rejectWrites('refunds', 'id', $refunds[0]);

        $result = (new ReconcileRefunds($this->connection, $this->refundSubmission($gateway)))->reconcile(1000, $this->uuid());

        self::assertSame(1, $result['completed']);
        self::assertGreaterThanOrEqual(1, $result['failed']);
        self::assertSame(['pending', 'canceled'], array_map(fn (string $id): mixed => $this->connection->fetchOne('SELECT status FROM commercial.refunds WHERE id=?', [$id]), $refunds));
    }

    public function testReceiptsAreReconciledIndependently(): void
    {
        $receipts = [];
        foreach (['isolated-receipt-a', 'isolated-receipt-b'] as $suffix) {
            [, , $payment] = $this->succeededRefundablePayment($suffix);
            $receipts[] = (string) $this->connection->fetchOne('SELECT id FROM commercial.receipts WHERE payment_id=?', [$payment]);
        }
        $this->rejectWrites('receipts', 'id', $receipts[0]);

        $result = (new ReconcileReceipts($this->connection, $this->receiptSubmission()))->reconcile(1000, $this->uuid());

        self::assertGreaterThanOrEqual(1, $result['failed']);
        self::assertSame([false, true], array_map(fn (string $id): bool => is_string($this->connection->fetchOne('SELECT external_receipt_id FROM commercial.receipts WHERE id=?', [$id])), $receipts));
    }

    /** @return array{string, string} two subscriptions whose first period ended on 2000-02-01, in processing order */
    private function endedSubscriptions(string $suffix, bool $paidRenewal = false): array
    {
        $subscriptions = [];
        foreach (['a', 'b'] as $position => $name) {
            [$owner, $account, , , , $subscription] = $this->invoiceContext($suffix . '-' . $name);
            $this->activatePaid($account, $subscription, new \DateTimeImmutable(sprintf('2000-01-01T00:00:0%dZ', $position)), $this->uuid());
            // The period ends one second apart, so the broken subscription is always processed first.
            if ($paidRenewal) {
                $renewal = (new IssueRenewalInvoice($this->connection, new SubscriptionPeriodCalculator()))->issue($account, $subscription, $this->uuid());
                $payment = $this->paymentCreator()->create($owner, $account, $renewal['id'], $suffix . $name, $this->uuid());
                $attempt = $this->attemptBeginner()->begin($payment['id'], $this->providerAccount($suffix . '-' . $name), 'bank_transfer', $this->uuid());
                $this->attemptBinder()->bind($attempt['attempt_id'], $suffix . '-provider-' . $name);
                $this->attemptCompleter()->complete($attempt['attempt_id'], 'succeeded', null, new \DateTimeImmutable('2000-01-20T00:00:00Z'), $this->uuid());
            }
            $subscriptions[] = $subscription;
        }

        return [$subscriptions[0], $subscriptions[1]];
    }

    private function renewals(string $subscription): int
    {
        return (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.invoices WHERE subscription_id=? AND billing_reason='subscription_renewal'", [$subscription]);
    }

    private function periodStart(string $subscription): string
    {
        return (new \DateTimeImmutable((string) $this->connection->fetchOne('SELECT current_period_start FROM commercial.subscriptions WHERE id=?', [$subscription])))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d');
    }
}
