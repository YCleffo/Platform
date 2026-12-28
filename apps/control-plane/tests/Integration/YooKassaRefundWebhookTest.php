<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Payment\Application\ReceiveYooKassaWebhook;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use PHPUnit\Framework\Attributes\DataProvider;

final class YooKassaRefundWebhookTest extends RefundTestCase
{
    /** @return iterable<string,array{bool}> */
    public static function mismatches(): iterable
    {
        yield 'GET returned a different refund' => [false];
        yield 'the active merchant changed before binding' => [true];
    }

    #[DataProvider('mismatches')]
    public function testUnboundRefundCannotBeSettledByDifferentProviderObjectOrMerchant(bool $rotated): void
    {
        [$owner, $account, $payment, , $line, $original, $providerPayment] = $this->succeededRefundablePayment('refund-context');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'refund-context', $this->uuid())['id'];
        $this->approveRefund($id);
        $merchant = $original;
        if ($rotated) {
            $this->connection->executeStatement("UPDATE commercial.payment_provider_accounts SET status='disabled', updated_at=now() WHERE id=?", [$original]);
            $merchant = $this->yooKassaProviderAccount('refund-replacement');
        }
        $gateway = new FakeRefundProviderGateway();
        $gateway->refunds['notified'] = new ProviderRefund($rotated ? 'notified' : 'different', $providerPayment,
            'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection),
            new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $this->refundSubmission($gateway));
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => 'notified']], JSON_THROW_ON_ERROR);
        try {
            $webhook->receive($body, 'application/json', $this->uuid());
            self::fail('An unrelated provider response must not settle the refund.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_state_mismatch', $error->errorCode);
        }
        self::assertSame($merchant, $gateway->getCalls[0][0]->id);
        self::assertSame(['status' => 'pending', 'provider_refund_id' => null],
            $this->connection->fetchAssociative('SELECT status,provider_refund_id FROM commercial.refunds WHERE id=?', [$id]));
        self::assertSame('failed', $this->connection->fetchOne("SELECT status FROM commercial.payment_provider_events
            WHERE provider_account_id=? AND event_type='refund.succeeded' AND provider_object_id='notified'", [$merchant]));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM commercial.receipts WHERE refund_id=?', [$id]));
        self::assertSame(0, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='refund.succeeded' AND aggregate_id=?", [$id]));
    }

    public function testBoundReferenceAndMarkerMustIdentifyTheSameRefund(): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('refund-bound');
        $ids = [];
        foreach (['refund-first', 'refund-second'] as $key) {
            $id = $this->refundCreator()->create($owner, $account, $payment, [
                ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
            ], $key, $this->uuid())['id'];
            $this->approveRefund($id);
            $ids[] = $id;
        }
        $gateway = new FakeRefundProviderGateway();
        $submission = $this->refundSubmission($gateway);
        self::assertFalse($submission->submit($ids[0], $this->uuid()));
        $reference = $this->refundReader()->one($owner, $account, $ids[0])['provider_refund_id'];
        self::assertIsString($reference);
        $gateway->refunds[$reference] = new ProviderRefund($reference, $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $ids[1]);
        $this->connection->executeStatement("UPDATE commercial.refunds SET last_error_code='refund_manual_review' WHERE id=?", [$ids[1]]);
        try {
            $submission->review($this->integrationOperator('payment')->id(), $ids[1], $reference, $this->uuid());
            self::fail('An operator cannot bind another refund’s reference.');
        } catch (\DomainException) {
            self::assertSame('refund_manual_review', $this->connection->fetchOne('SELECT last_error_code FROM commercial.refunds WHERE id=?', [$ids[1]]));
        }
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection),
            new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $submission);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => $reference]], JSON_THROW_ON_ERROR);
        try {
            $webhook->receive($body, 'application/json', $this->uuid());
            self::fail('Conflicting merchant reference and marker must be rejected.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_state_mismatch', $error->errorCode);
        }
        self::assertSame('failed', $this->connection->fetchOne("SELECT status FROM commercial.payment_provider_events
            WHERE event_type='refund.succeeded' AND provider_object_id=?", [$reference]));
        foreach ($ids as $i => $id) {
            $refund = $this->refundReader()->one($owner, $account, $id);
            self::assertSame('pending', $refund['status']);
            self::assertSame($i === 0 ? $reference : null, $refund['provider_refund_id']);
        }
    }

    public function testKnownReferenceWithoutMarkerStillUsesOriginalMerchantAfterRotation(): void
    {
        [$owner, $account, $payment, , $line, $original, $providerPayment] = $this->succeededRefundablePayment('refund-after-rotation');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'refund-after-rotation', $this->uuid())['id'];
        $this->approveRefund($id);
        $gateway = new FakeRefundProviderGateway();
        $submission = $this->refundSubmission($gateway);
        self::assertFalse($submission->submit($id, $this->uuid()));
        $reference = $this->refundReader()->one($owner, $account, $id)['provider_refund_id'];
        self::assertIsString($reference);
        $this->connection->executeStatement("UPDATE commercial.payment_provider_accounts SET status='disabled', updated_at=now() WHERE id=?", [$original]);
        $this->yooKassaProviderAccount('refund-new');
        $gateway->refunds[$reference] = new ProviderRefund($reference, $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable());
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection),
            new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $submission);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => $reference]], JSON_THROW_ON_ERROR);
        self::assertSame('processed', $webhook->receive($body, 'application/json', $this->uuid())['status']);
        self::assertSame($original, $gateway->getCalls[0][0]->id);
        self::assertSame('succeeded', $this->refundReader()->one($owner, $account, $id)['status']);
        self::assertCount(1, $gateway->createCalls);
    }

    public function testDuplicateRefundWebhookUsesAuthoritativeGetAndSettlesOnce(): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('refund-webhook');
        $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-webhook-key', $this->uuid());
        $this->approveRefund($refund['id']);
        $gateway = new FakeRefundProviderGateway();
        $submission = $this->refundSubmission($gateway);
        self::assertFalse($submission->submit($refund['id'], $this->uuid()));
        $providerRefund = (string) $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refunds WHERE id = ?', [$refund['id']]);
        $gateway->refunds[$providerRefund] = new ProviderRefund($providerRefund, $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable('2026-09-27T10:00:00Z'), $refund['id']);
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection), new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $submission);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => $providerRefund]], JSON_THROW_ON_ERROR);

        $webhook->receive($body, 'application/json', $this->uuid());
        $webhook->receive($body, 'application/json', $this->uuid());
        self::assertSame('processed', $this->connection->fetchOne("SELECT status FROM commercial.payment_provider_events WHERE event_type = 'refund.succeeded' AND provider_object_id = ?", [$providerRefund]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type = 'refund.succeeded' AND aggregate_id = ?", [$refund['id']]));
        self::assertCount(1, $gateway->getCalls);
    }
}
