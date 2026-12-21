<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

final class RefundCreationTest extends RefundTestCase
{
    public function testPartialAllocationsAreIdempotentAndDriveRefundableBalance(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('refund-create');
        self::assertSame(2000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        $items = [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 500]];
        $first = $this->refundCreator()->create($owner, $account, $payment, $items, 'refund-create-key', $this->uuid());
        $second = $this->refundCreator()->create($owner, $account, $payment, $items, 'refund-create-key', $this->uuid());

        self::assertSame($first['id'], $second['id']);
        self::assertSame(500, $first['amount_minor']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.refunds WHERE payment_id = ?', [$payment]));
        $public = $this->paymentReader()->get($owner, $account, $payment);
        self::assertSame(0, $public['refunded_minor']);
        self::assertSame(1500, $public['refundable_minor']);
    }

    public function testFiscalConfigurationChangeStopsNewRefundsButKeepsIdempotentResult(): void
    {
        [$owner, $account, $payment, , $line, $provider] = $this->succeededRefundablePayment('refund-settings');
        $items = [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 500]];
        $created = $this->refundCreator()->create($owner, $account, $payment, $items, 'initial-refund', $this->uuid());
        $this->connection->executeStatement(
            "UPDATE commercial.payment_provider_accounts SET receipt_mode='disabled', receipt_vat_code=NULL,
             receipt_payment_subject=NULL, receipt_payment_mode=NULL, updated_at=now() WHERE id=?",
            [$provider],
        );

        self::assertSame(0, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        $replay = $this->refundCreator()->create($owner, $account, $payment, $items, 'initial-refund', $this->uuid());
        self::assertSame($created['id'], $replay['id']);
        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('Refund fiscal configuration is incomplete.');
        $this->refundCreator()->create($owner, $account, $payment, $items, 'new-refund', $this->uuid());
    }

    public function testSamePublicKeyWithChangedAllocationConflicts(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('refund-key');
        $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]], 'refund-same-key', $this->uuid());
        $this->expectException(\DomainException::class);
        $this->refundCreator()->create($owner, $account, $payment, [['invoice_line_id' => $line, 'quantity' => 2, 'unit_amount_minor' => 1000]], 'refund-same-key', $this->uuid());
    }
}
