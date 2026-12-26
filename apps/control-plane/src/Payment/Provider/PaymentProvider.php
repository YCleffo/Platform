<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface PaymentProvider
{
    public function code(): string;

    /** @return list<string> */
    public function currencies(): array;

    public function payments(): PaymentProviderGateway;

    public function refunds(): RefundProviderGateway;

    public function receipts(): FiscalReceiptProviderGateway;

    public function inspect(ProviderAccount $account, #[\SensitiveParameter] ?string $candidateKey): ShopCapabilities;
}
