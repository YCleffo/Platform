<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Payment\Provider\ProviderReceipt;
use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Fiscalization\Application\GetReceipt;
use ControlPlane\Fiscalization\Application\ApplyAuthoritativeReceipt;
use ControlPlane\Fiscalization\Application\ReceiptSnapshot;
use ControlPlane\Payment\Provider\FiscalRegistration;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Tests\Support\FakeFiscalReceiptProviderGateway;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;

final class RefundReceiptLifecycleTest extends RefundTestCase
{
    public function testRefundSuccessCreatesAndReconcilesSeparateRefundReceipt(): void
    {
        [$owner, $account, $payment, , $line, , $providerPayment] = $this->succeededRefundablePayment('refund-receipt');
        $refund = $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-receipt-key', $this->uuid());
        $this->approveRefund($refund['id']);
        $refundGateway = new FakeRefundProviderGateway();
        $receiptGateway = new FakeFiscalReceiptProviderGateway();
        $submission = $this->refundSubmission($refundGateway, $receiptGateway);
        self::assertFalse($submission->submit($refund['id'], $this->uuid()));
        $providerRefund = (string) $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refunds WHERE id = ?', [$refund['id']]);
        $refundGateway->refunds[$providerRefund] = new ProviderRefund($providerRefund, $providerPayment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable('2026-09-27T10:00:00Z'), $refund['id']);
        self::assertTrue($submission->submit($refund['id'], $this->uuid()));
        $receipt = $this->connection->fetchAssociative("SELECT id, external_receipt_id FROM commercial.receipts WHERE refund_id = ? AND receipt_type = 'refund'", [$refund['id']]);
        self::assertIsArray($receipt);
        self::assertIsString($receipt['external_receipt_id']);
        $pending = $receiptGateway->receipts[$receipt['external_receipt_id']];
        self::assertInstanceOf(ProviderReceipt::class, $pending);
        self::assertSame('refund', $pending->type);
        self::assertSame($providerRefund, $pending->providerRefundId);
        $reader = new GetReceipt($this->connection, new AccountAuthorization($this->connection));
        $public = $reader->forRefund($owner, $account, $refund['id']);
        self::assertSame($payment, $public['payment_id']);
        self::assertSame($refund['id'], $public['refund_id']);
        self::assertSame('pending', $public['status']);
        self::assertNull($public['fiscal']);
        self::assertSame(1000, $public['amount_minor']);
        self::assertSame(1000, $public['items'][0]['total_minor']);
        $registration = new FiscalRegistration(new \DateTimeImmutable('2026-09-27T15:05:00+05:00'), '9288000100115786', '123', '3567', null, null);
        $success = new ProviderReceipt($pending->id, 'refund', '', 'succeeded', 1000, 'RUB', $pending->items, $registration->registeredAt, $providerRefund, $registration);
        [, , $request] = (new ReceiptSnapshot())->load($this->connection, $receipt['id']);
        $apply = new ApplyAuthoritativeReceipt($this->connection);
        self::assertTrue($apply->apply($receipt['id'], $success, $request, $this->uuid()));
        self::assertFalse($apply->apply($receipt['id'], $success, $request, $this->uuid()));
        $public = $reader->forRefund($owner, $account, $refund['id']);
        self::assertSame('succeeded', $public['status']);
        self::assertSame('t=20260927T1505&s=10.00&fn=9288000100115786&i=123&fp=3567&n=2', $public['fiscal']['qr']);
        self::assertArrayNotHasKey('customer_email', $public);
        [$otherOwner, $otherAccount] = $this->readyAccount('other-receipt-reader');
        $this->connection->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->expectException(\DomainException::class);
        $reader->forRefund($otherOwner, $otherAccount, $refund['id']);
    }

    public function testPendingReceiptCannotBeForgedInDatabase(): void
    {
        [, , $payment] = $this->succeededRefundablePayment('receipt-no-forgery');
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->connection->executeStatement("INSERT INTO commercial.receipt_fiscal_data (receipt_id, document_number) SELECT id, '123' FROM commercial.receipts WHERE payment_id = ?", [$payment]);
    }
}
