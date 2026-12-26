<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Fiscalization\Application\ApplyAuthoritativeReceipt;
use ControlPlane\Fiscalization\Application\GetReceipt;
use ControlPlane\Fiscalization\Application\ReconcileReceipts;
use ControlPlane\Fiscalization\Application\ReceiptSnapshot;
use ControlPlane\Fiscalization\Application\SubmitReceipt;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\FiscalRegistration;
use ControlPlane\Payment\Provider\ProviderReceipt;
use ControlPlane\Tests\Support\FakeFiscalReceiptProviderGateway;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderPayment;

final class FiscalReceiptLifecycleTest extends PaymentTestCase
{
    public function testSuccessfulProviderSettlementAtomicallySnapshotsAndFiscalizesReceipt(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('receipt-life');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'receipt-payment', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
        $this->attemptBinder()->bind($attempt['attempt_id'], 'provider-payment-one');
        $this->attemptCompleter()->complete($attempt['attempt_id'], 'succeeded', null, new \DateTimeImmutable('2026-09-26T10:00:00Z'), $this->uuid());

        $receipt = $this->connection->fetchAssociative('SELECT * FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]);
        self::assertIsArray($receipt);
        self::assertSame('pending', $receipt['status']);
        self::assertSame($invoice['total_minor'], (int) $receipt['amount_minor']);
        self::assertSame('billing-receipt-life@example.test', $receipt['customer_email']);
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.receipt_items WHERE receipt_id = ?', [$receipt['id']]));

        $gateway = new FakeFiscalReceiptProviderGateway();
        $submission = new SubmitReceipt($this->connection, new ReceiptSnapshot(), $gateway, new ApplyAuthoritativeReceipt($this->connection));
        self::assertFalse($submission->submit($receipt['id'], $this->uuid()));
        $bound = $this->connection->fetchOne('SELECT external_receipt_id FROM commercial.receipts WHERE id = ?', [$receipt['id']]);
        self::assertIsString($bound);
        $pending = $gateway->receipts[$bound];
        self::assertInstanceOf(ProviderReceipt::class, $pending);
        $registration = new FiscalRegistration(new \DateTimeImmutable('2026-09-26T13:01:00+03:00'), '9288000100115785', '57', '2617603921', 'cashbox-1', 1);
        $gateway->receipts[$bound] = new ProviderReceipt($pending->id, 'payment', $pending->providerPaymentId, 'succeeded', $pending->amountMinor, $pending->currency, $pending->items, new \DateTimeImmutable('2026-09-26T10:01:00Z'), null, $registration);
        $reconciled = (new ReconcileReceipts($this->connection, $submission))->reconcile(100, $this->uuid());
        self::assertGreaterThanOrEqual(1, $reconciled['selected']);
        self::assertSame(1, $reconciled['completed']);
        self::assertSame($reconciled['selected'] - 1, $reconciled['pending']);
        self::assertSame(0, $reconciled['failed']);
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT status FROM commercial.receipts WHERE id = ?', [$receipt['id']]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type = 'receipt.succeeded' AND aggregate_id = ?", [$receipt['id']]));

        $public = (new GetReceipt($this->connection, new AccountAuthorization($this->connection)))->get($owner, $account, $payment['id']);
        self::assertSame('succeeded', $public['status']);
        self::assertSame('payment', $public['type']);
        self::assertArrayNotHasKey('customer_email', $public);
        self::assertArrayNotHasKey('customer_name', $public);
        self::assertCount(1, $public['items']);
        self::assertNull($public['refund_id']);
        self::assertSame('2026-09-26T13:01:00+03:00', $public['fiscal']['registered_at']);
        self::assertSame('2026-09-26T10:01:00+00:00', $public['completed_at']);
        self::assertSame('t=20260926T1301&s=' . sprintf('%d.%02d', intdiv($invoice['total_minor'], 100), $invoice['total_minor'] % 100) . '&fn=9288000100115785&i=57&fp=2617603921&n=1', $public['fiscal']['qr']);
        self::assertFalse($submission->submit($receipt['id'], $this->uuid()));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.receipt_fiscal_data WHERE receipt_id = ?', [$receipt['id']]));
        $this->expectException(\Doctrine\DBAL\Exception\DriverException::class);
        $this->connection->executeStatement("UPDATE commercial.receipt_fiscal_data SET attribute = '999' WHERE receipt_id = ?", [$receipt['id']]);
    }

    public function testConflictingFiscalDocumentKeepsTheOriginalReceiptAndSecondPaymentIntact(): void
    {
        $provider = $this->yooKassaProviderAccount();
        $gateway = new FakeFiscalReceiptProviderGateway();
        $submission = $this->receiptSubmission($gateway);
        $registration = new FiscalRegistration(new \DateTimeImmutable('2026-09-26T13:01:00+03:00'), '9288000100115785', '57', '2617603921', null, 1);
        $receipts = [];
        foreach (['first', 'second'] as $suffix) {
            [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('duplicate-' . $suffix);
            $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], $this->uuid(), $this->uuid());
            $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
            $this->attemptBinder()->bind($attempt['attempt_id'], 'provider-' . $suffix);
            $this->attemptCompleter()->complete($attempt['attempt_id'], 'succeeded', null, new \DateTimeImmutable(), $this->uuid());
            $id = $this->connection->fetchOne('SELECT id FROM commercial.receipts WHERE payment_id=?', [$payment['id']]);
            self::assertIsString($id);
            $receipts[$suffix] = $id;
            self::assertFalse($submission->submit($id, $this->uuid()));
            $ref = $this->connection->fetchOne('SELECT external_receipt_id FROM commercial.receipts WHERE id=?', [$id]);
            $pending = $gateway->receipts[$ref];
            self::assertInstanceOf(ProviderReceipt::class, $pending);
            $gateway->receipts[$ref] = new ProviderReceipt($ref, 'payment', $pending->providerPaymentId, 'succeeded',
                $pending->amountMinor, $pending->currency, $pending->items, new \DateTimeImmutable(), null, $registration);
        }

        self::assertTrue($submission->submit($receipts['first'], $this->uuid()));
        try {
            $submission->submit($receipts['second'], $this->uuid());
            self::fail('A single fiscal document was accepted for two receipts.');
        } catch (\DomainException) {
            $row = $this->connection->fetchAssociative('SELECT status, last_error_code FROM commercial.receipts WHERE id=?', [$receipts['second']]);
            self::assertSame(['status' => 'pending', 'last_error_code' => 'receipt_provider_mismatch'], $row);
        }
        self::assertSame($receipts['first'], $this->connection->fetchOne('SELECT receipt_id FROM commercial.receipt_fiscal_data WHERE storage_number=? AND document_number=?', ['9288000100115785', '57']));
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id=?', [$payment['id']]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='receipt.succeeded' AND aggregate_id=?", [$receipts['second']]));
    }

    public function testUncertainSubmissionKeepsPaidStateAndRetriesStableSnapshot(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('receipt-retry');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'receipt-retry-payment', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
        $this->attemptBinder()->bind($attempt['attempt_id'], 'provider-payment-retry');
        $this->attemptCompleter()->complete($attempt['attempt_id'], 'succeeded', null, new \DateTimeImmutable('now'), $this->uuid());
        $receipt = $this->connection->fetchAssociative('SELECT id, provider_request_key FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]);
        self::assertIsArray($receipt);
        $gateway = new FakeFiscalReceiptProviderGateway();
        $gateway->createFailure = PaymentProviderException::uncertain('receipt_timeout');
        $submission = $this->receiptSubmission($gateway);
        try {
            $submission->submit($receipt['id'], $this->uuid());
            self::fail('Uncertain fiscal submission was expected.');
        } catch (PaymentProviderException) {
            self::addToAssertionCount(1);
        }
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id = ?', [$payment['id']]));
        self::assertSame('paid', $this->connection->fetchOne('SELECT status FROM commercial.invoices WHERE id = ?', [$invoice['id']]));
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.receipts WHERE id = ?', [$receipt['id']]));
        self::assertFalse($submission->submit($receipt['id'], $this->uuid()));
        self::assertCount(2, $gateway->createCalls);
        self::assertSame($receipt['provider_request_key'], $gateway->createCalls[0][1]->providerRequestKey);
        self::assertEquals($gateway->createCalls[0][1], $gateway->createCalls[1][1]);
    }

    public function testAuthoritativeCanceledReceiptIsTerminalAndEmitsOnce(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('receipt-canceled');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'receipt-canceled-payment', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
        $this->attemptBinder()->bind($attempt['attempt_id'], 'provider-payment-canceled');
        $this->attemptCompleter()->complete($attempt['attempt_id'], 'succeeded', null, new \DateTimeImmutable('now'), $this->uuid());
        $receiptId = $this->connection->fetchOne('SELECT id FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]);
        self::assertIsString($receiptId);
        $gateway = new FakeFiscalReceiptProviderGateway();
        $submission = $this->receiptSubmission($gateway);
        self::assertFalse($submission->submit($receiptId, $this->uuid()));
        $external = $this->connection->fetchOne('SELECT external_receipt_id FROM commercial.receipts WHERE id = ?', [$receiptId]);
        self::assertIsString($external);
        $pending = $gateway->receipts[$external];
        self::assertInstanceOf(ProviderReceipt::class, $pending);
        $gateway->receipts[$external] = new ProviderReceipt($pending->id, 'payment', $pending->providerPaymentId, 'canceled', $pending->amountMinor, $pending->currency, $pending->items, null);

        self::assertTrue($submission->submit($receiptId, $this->uuid()));
        self::assertFalse($submission->submit($receiptId, $this->uuid()));
        self::assertSame('canceled', $this->connection->fetchOne('SELECT status FROM commercial.receipts WHERE id = ?', [$receiptId]));
        $public = (new GetReceipt($this->connection, new AccountAuthorization($this->connection)))->get($owner, $account, $payment['id']);
        self::assertNull($public['fiscal']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type = 'receipt.canceled' AND aggregate_id = ?", [$receiptId]));
    }

    public function testZeroPaymentNeverCreatesReceipt(): void
    {
        [$owner, $account, $profile] = $this->readyAccount('receipt-zero');
        [$plan, $price] = $this->planPrice('receipt-zero-plan', 'month', 'RUB', 'draft');
        $this->connection->executeStatement('UPDATE commercial.plan_prices SET amount_minor = 0 WHERE id = ?', [$price]);
        $this->connection->executeStatement("UPDATE commercial.plans SET status = 'published', published_at = now() WHERE id = ?", [$plan]);
        $subscription = $this->draftSubscription($account, $profile, [$price]);
        $invoice = $this->issuer()->issue($owner, $account, $subscription, 'receipt-zero-invoice', $this->uuid());
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'receipt-zero-payment', $this->uuid());
        self::assertSame('succeeded', $payment['status']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]));
    }

    public function testWebhookIsProcessedWhenPostCommitReceiptSubmissionIsUncertain(): void
    {
        [$owner, $account, , , , , $invoice] = $this->issuedRubInvoiceContext('receipt-webhook');
        $payment = $this->paymentCreator()->create($owner, $account, $invoice['id'], 'receipt-webhook-payment', $this->uuid());
        $provider = $this->yooKassaProviderAccount();
        $attempt = $this->attemptBeginner()->begin($payment['id'], $provider, 'sbp', $this->uuid());
        $this->attemptBinder()->bind($attempt['attempt_id'], 'provider-webhook-payment');
        $payments = new FakePaymentProviderGateway();
        $payments->payments['provider-webhook-payment'] = new ProviderPayment(
            'provider-webhook-payment', 'succeeded', true, (int) $invoice['total_minor'], 'RUB',
            ['payment_id' => $payment['id'], 'attempt_id' => $attempt['attempt_id'], 'invoice_id' => $invoice['id']],
            null, new \DateTimeImmutable('2026-09-26T10:00:00Z'),
        );
        $receipts = new FakeFiscalReceiptProviderGateway();
        $receipts->createFailure = PaymentProviderException::uncertain('receipt_timeout');
        $body = json_encode(['type' => 'notification', 'event' => 'payment.succeeded', 'object' => ['id' => 'provider-webhook-payment']], JSON_THROW_ON_ERROR);

        $result = $this->yooKassaWebhook($payments, $receipts)->receive($body, 'application/json', $this->uuid());

        self::assertSame('processed', $result['status']);
        self::assertSame('succeeded', $this->connection->fetchOne('SELECT status FROM commercial.payments WHERE id = ?', [$payment['id']]));
        self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]));
        self::assertSame('receipt_timeout', $this->connection->fetchOne('SELECT last_error_code FROM commercial.receipts WHERE payment_id = ?', [$payment['id']]));
        self::assertSame('processed', $this->connection->fetchOne('SELECT status FROM commercial.payment_provider_events WHERE provider_object_id = ?', ['provider-webhook-payment']));
    }
}
