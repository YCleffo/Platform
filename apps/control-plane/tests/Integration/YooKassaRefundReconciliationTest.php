<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Refund\Application\ReconcileRefunds;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;

final class YooKassaRefundReconciliationTest extends RefundTestCase
{
    /** @return array{string, string} */
    private function expiredRefund(): array
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('refund-expired');
        $refund = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'refund-expired-key', $this->uuid());
        // Simulate a restart after approval. The lost response may have preceded even the first local error write.
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved',
            reviewed_at=now()-interval '25 hours', reviewed_by=? WHERE id=?", [$this->integrationOperator('payment')->id(), $refund['id']]);
        return [$refund['id'], $providerPayment];
    }

    public function testExpiredCreateIsRecoveredFromTheOriginalShopWithoutAnotherPost(): void
    {
        [$id, $payment] = $this->expiredRefund();
        $gateway = new FakeRefundProviderGateway();
        $gateway->refunds['existing'] = new ProviderRefund('existing', $payment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $submission = $this->refundSubmission($gateway);
        self::assertTrue($submission->submit($id, $this->uuid()));
        self::assertFalse($submission->submit($id, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        self::assertSame('existing', $gateway->getCalls[0][1]);
        self::assertSame('existing', $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refunds WHERE id=?', [$id]));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.receipts WHERE refund_id=?', [$id]));
    }

    public function testExpiredMissingRefundIsHeldForManualReviewAndCanStillSettleByWebhook(): void
    {
        [$id, $payment] = $this->expiredRefund();
        $gateway = new FakeRefundProviderGateway();
        $submission = $this->refundSubmission($gateway);
        self::assertFalse($submission->submit($id, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        self::assertSame(['status' => 'pending', 'last_error_code' => 'refund_manual_review'],
            $this->connection->fetchAssociative('SELECT status,last_error_code FROM commercial.refunds WHERE id=?', [$id]));
        self::assertSame(0, (new ReconcileRefunds($this->connection, $submission))->reconcile(100, $this->uuid())['selected']);
        self::assertFalse($submission->submit($id, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        $refund = new ProviderRefund('late', $payment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        self::assertTrue($submission->processAuthoritative($this->refundMerchant($id), $refund, $this->uuid()));
        self::assertFalse($submission->processAuthoritative($this->refundMerchant($id), $refund, $this->uuid()));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events
            WHERE event_type='refund.succeeded' AND aggregate_id=?", [$id]));
    }

    public function testTemporaryLookupFailureDoesNotCancelOrFreezeRefund(): void
    {
        [$id, $payment] = $this->expiredRefund();
        $gateway = new FakeRefundProviderGateway();
        $gateway->lookupFailure = PaymentProviderException::uncertain('refund_timeout');
        $submission = $this->refundSubmission($gateway);
        try {
            $submission->submit($id, $this->uuid());
            self::fail('The network failure must remain visible to the scheduler.');
        } catch (PaymentProviderException $error) {
            self::assertTrue($error->retryable);
        }
        $gateway->lookupFailure = null;
        $gateway->refunds['existing'] = new ProviderRefund('existing', $payment, 'pending', 1000, 'RUB', null, $id);
        self::assertFalse($submission->submit($id, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        $gateway->refunds['existing'] = PaymentProviderException::definitive('provider_authentication_failed');
        try {
            $submission->submit($id, $this->uuid());
            self::fail('A failed GET cannot prove cancellation.');
        } catch (PaymentProviderException $error) {
            self::assertFalse($error->retryable);
        }
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.refunds WHERE id=?', [$id]));
    }

    public function testLostCreateResponseRetriesSameProviderRequestKey(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('refund-reconcile');
        $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-reconcile-key', $this->uuid());
        $this->approveRefund($refund['id']);
        $gateway = new FakeRefundProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain('refund_timeout');
        $submission = $this->refundSubmission($gateway);
        try {
            $submission->submit($refund['id'], $this->uuid());
        } catch (PaymentProviderException) {
            self::addToAssertionCount(1);
        }
        $result = (new ReconcileRefunds($this->connection, $submission))->reconcile(100, $this->uuid());
        self::assertGreaterThanOrEqual(1, $result['selected']);
        $ownCalls = array_values(array_filter($gateway->createCalls,
            static fn (array $call): bool => $call[1]->refundId === $refund['id']));
        self::assertCount(2, $ownCalls);
        self::assertSame($ownCalls[0][1]->providerRequestKey, $ownCalls[1][1]->providerRequestKey);
    }
}
