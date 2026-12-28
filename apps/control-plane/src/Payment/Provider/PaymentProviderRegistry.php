<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

use Symfony\Component\DependencyInjection\Attribute\AutowireIterator;

final class PaymentProviderRegistry implements PaymentProviderGateway, RefundProviderGateway, FiscalReceiptProviderGateway, PaymentAttemptLookup, RefundLookup
{
    /** @var array<string, PaymentProvider> */
    private array $providers = [];

    /** @param iterable<PaymentProvider> $providers */
    public function __construct(#[AutowireIterator('control.payment_provider')] iterable $providers)
    {
        foreach ($providers as $provider) {
            $code = $provider->code();
            if (isset($this->providers[$code]) || !preg_match('/\A[a-z][a-z0-9_]{0,23}\z/D', $code)) {
                throw new \LogicException('Invalid or duplicate payment provider code.');
            }
            $this->providers[$code] = $provider;
        }
    }

    /** @return list<string> */
    public function codes(): array
    {
        return array_keys($this->providers);
    }

    public function provider(string $code): PaymentProvider
    {
        return $this->providers[$code] ?? throw new \DomainException('Payment provider is unavailable.');
    }

    public function checkoutMethods(ProviderAccount $account, string $currency): array
    {
        return $this->provider($account->providerCode)->payments()->checkoutMethods($account, $currency);
    }

    public function createPayment(ProviderAccount $account, ProviderPaymentRequest $request): ProviderPayment
    {
        return $this->provider($account->providerCode)->payments()->createPayment($account, $request);
    }

    public function getPayment(ProviderAccount $account, string $providerPaymentId): ProviderPayment
    {
        return $this->provider($account->providerCode)->payments()->getPayment($account, $providerPaymentId);
    }

    public function lookupAttempts(ProviderAccount $account, string $attemptId, \DateTimeImmutable $createdAt, ?string $cursor): array
    {
        $provider = $this->provider($account->providerCode)->payments();
        if (!$provider instanceof PaymentAttemptLookup) {
            throw new \DomainException('Payment provider does not support order lookup.');
        }
        return $provider->lookupAttempts($account, $attemptId, $createdAt, $cursor);
    }

    public function createRefund(ProviderAccount $account, RefundProviderRequest $request, \Closure $beforeDispatch): ProviderRefund
    {
        return $this->provider($account->providerCode)->refunds()->createRefund($account, $request, $beforeDispatch);
    }

    public function getRefund(ProviderAccount $account, string $providerRefundId): ProviderRefund
    {
        return $this->provider($account->providerCode)->refunds()->getRefund($account, $providerRefundId);
    }

    public function findRefund(ProviderAccount $account, RefundProviderRequest $request): ?string
    {
        return $this->refundLookup($account)->findRefund($account, $request);
    }

    public function listRefunds(ProviderAccount $account, string $providerPaymentId): array
    {
        return $this->refundLookup($account)->listRefunds($account, $providerPaymentId);
    }

    private function refundLookup(ProviderAccount $account): RefundLookup
    {
        $provider = $this->provider($account->providerCode)->refunds();
        if (!$provider instanceof RefundLookup) {
            throw new \DomainException('Provider refund lookup is unavailable.');
        }
        return $provider;
    }

    public function createReceipt(ProviderAccount $account, FiscalReceiptRequest $request): ProviderReceipt
    {
        return $this->provider($account->providerCode)->receipts()->createReceipt($account, $request);
    }

    public function getReceipt(ProviderAccount $account, string $providerReceiptId): ProviderReceipt
    {
        return $this->provider($account->providerCode)->receipts()->getReceipt($account, $providerReceiptId);
    }
}
