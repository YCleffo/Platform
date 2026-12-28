<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Unit;

use ControlPlane\Payment\Provider\FiscalReceiptProviderGateway;
use ControlPlane\Payment\Provider\FiscalReceiptRequest;
use ControlPlane\Payment\Provider\PaymentProvider;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\PaymentProviderRegistry;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderPayment;
use ControlPlane\Payment\Provider\ProviderPaymentRequest;
use ControlPlane\Payment\Provider\ProviderReceipt;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;

final class PaymentProviderRegistryTest extends TestCase
{
    public function testTheOriginalShopSelectsAllGatewaysEvenWhenAnotherProviderIsFirst(): void
    {
        $first = $this->createMock(PaymentProvider::class);
        $first->method('code')->willReturn('yookassa');
        $first->expects(self::never())->method('payments');
        $first->expects(self::never())->method('refunds');
        $first->expects(self::never())->method('receipts');

        $second = $this->createMock(PaymentProvider::class);
        $second->method('code')->willReturn('international');
        $payments = $this->createMock(PaymentProviderGateway::class);
        $refunds = $this->createMock(RefundProviderGateway::class);
        $receipts = $this->createMock(FiscalReceiptProviderGateway::class);
        $second->method('payments')->willReturn($payments);
        $second->method('refunds')->willReturn($refunds);
        $second->method('receipts')->willReturn($receipts);
        $registry = new PaymentProviderRegistry([$first, $second]);
        $account = new ProviderAccount('shop-id', 'international', 'shop', 'reference');
        self::assertSame(['yookassa', 'international'], $registry->codes());
        self::assertSame($second, $registry->provider('international'));

        $charge = new ProviderPaymentRequest(1500, 'USD', 'pay-key', 'Subscription', 'payment', 'attempt', 'invoice', 'bank_card');
        $payment = new ProviderPayment('pay', 'succeeded', true, 1500, 'USD', [], null, null);
        $payments->expects(self::once())->method('checkoutMethods')->with($account, 'USD')->willReturn(['bank_card' => false]);
        $payments->expects(self::once())->method('createPayment')->with($account, $charge)->willReturn($payment);
        $payments->expects(self::once())->method('getPayment')->with($account, 'pay')->willReturn($payment);
        self::assertSame(['bank_card' => false], $registry->checkoutMethods($account, 'USD'));
        self::assertSame($payment, $registry->createPayment($account, $charge));
        self::assertSame($payment, $registry->getPayment($account, 'pay'));

        $reversal = new RefundProviderRequest('refund-key', 'pay', 500, 'USD', 'refund');
        $refund = new ProviderRefund('ref', 'pay', 'succeeded', 500, 'USD', null);
        $beforeDispatch = static function (): void {};
        $refunds->expects(self::once())->method('createRefund')->with($account, $reversal, $beforeDispatch)->willReturn($refund);
        $refunds->expects(self::once())->method('getRefund')->with($account, 'ref')->willReturn($refund);
        self::assertSame($refund, $registry->createRefund($account, $reversal, $beforeDispatch));
        self::assertSame($refund, $registry->getRefund($account, 'ref'));

        $fiscal = new FiscalReceiptRequest('receipt-key', 'pay', 'buyer@example.test', null, 500, 'USD', [], 'refund', 'ref');
        $receipt = new ProviderReceipt('doc', 'refund', 'pay', 'succeeded', 500, 'USD', [], null, 'ref');
        $receipts->expects(self::once())->method('createReceipt')->with($account, $fiscal)->willReturn($receipt);
        $receipts->expects(self::once())->method('getReceipt')->with($account, 'doc')->willReturn($receipt);
        self::assertSame($receipt, $registry->createReceipt($account, $fiscal));
        self::assertSame($receipt, $registry->getReceipt($account, 'doc'));
    }

    public function testMissingShopProviderCannotFallBackToAnotherAdapter(): void
    {
        $provider = $this->createMock(PaymentProvider::class);
        $provider->method('code')->willReturn('yookassa');
        $provider->expects(self::never())->method('payments');
        $registry = new PaymentProviderRegistry([$provider]);
        $this->expectException(\DomainException::class);
        $registry->getPayment(new ProviderAccount('shop', 'missing', 'external', 'key'), 'pay');
    }

    /** @return iterable<string, array{string}> */
    public static function invalidCodes(): iterable
    {
        yield 'duplicate' => ['yookassa'];
        yield 'empty' => [''];
        yield 'path' => ['../provider'];
        yield 'uppercase' => ['Provider'];
        yield 'too long' => [str_repeat('a', 25)];
    }

    #[DataProvider('invalidCodes')]
    public function testAmbiguousOrInvalidRegistrationFailsAtStartup(string $code): void
    {
        $first = $this->createStub(PaymentProvider::class);
        $first->method('code')->willReturn('yookassa');
        $other = $this->createStub(PaymentProvider::class);
        $other->method('code')->willReturn($code);
        $this->expectException(\LogicException::class);
        new PaymentProviderRegistry([$first, $other]);
    }
}
