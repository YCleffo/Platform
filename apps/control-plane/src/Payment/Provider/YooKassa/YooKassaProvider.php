<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider\YooKassa;

use ControlPlane\Payment\Provider\FiscalReceiptProviderGateway;
use ControlPlane\Payment\Provider\PaymentProvider;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\ShopCapabilities;

final readonly class YooKassaProvider implements PaymentProvider
{
    public function __construct(
        private YooKassaApi $api,
        private YooKassaGateway $payments,
        private YooKassaRefundGateway $refunds,
        private YooKassaReceiptGateway $receipts,
    ) {
    }

    public function code(): string
    {
        return $this->payments->codes()[0];
    }

    public function currencies(): array
    {
        return ['RUB'];
    }

    public function payments(): PaymentProviderGateway
    {
        return $this->payments;
    }

    public function refunds(): RefundProviderGateway
    {
        return $this->refunds;
    }

    public function receipts(): FiscalReceiptProviderGateway
    {
        return $this->receipts;
    }

    public function inspect(ProviderAccount $account, #[\SensitiveParameter] ?string $candidateKey): ShopCapabilities
    {
        $available = array_keys($this->payments->checkoutMethods($account, 'RUB'));
        $shop = $this->api->shop($account, $candidateKey);
        if (($shop['account_id'] ?? null) !== $account->externalAccountId || ($shop['status'] ?? null) !== 'enabled'
            || !is_bool($shop['test'] ?? null) || !is_array($shop['payment_methods'] ?? null) || !array_is_list($shop['payment_methods'])
            || !is_array($shop['fiscalization'] ?? null) || ($shop['fiscalization']['enabled'] ?? null) !== true
            || !is_string($shop['fiscalization']['provider'] ?? null)) {
            throw new \DomainException('Payment shop or fiscalization is unavailable.');
        }
        if (array_filter($shop['payment_methods'], 'is_string') !== $shop['payment_methods']) {
            throw new \DomainException('Invalid payment shop methods.');
        }
        $methods = array_values(array_intersect($available, $shop['payment_methods']));
        if ($methods === []) {
            throw new \DomainException('No supported payment methods are enabled.');
        }
        $taxpayer = $shop['itn'] ?? null;
        if ($taxpayer !== null && (!is_string($taxpayer) || !preg_match('/\A(?:[0-9]{10}|[0-9]{12})\z/D', $taxpayer))) {
            throw new \DomainException('Invalid payment shop taxpayer number.');
        }

        return new ShopCapabilities($shop['test'], $methods, $taxpayer, $shop['fiscalization']['provider']);
    }
}
