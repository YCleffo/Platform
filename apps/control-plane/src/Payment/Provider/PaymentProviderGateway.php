<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface PaymentProviderGateway
{
    /** @return list<string> */
    public function codes(): array;

    /** @return array<string, bool> Method code => can be saved for recurring payments. */
    public function checkoutMethods(ProviderAccount $account, string $currency): array;

    public function createPayment(ProviderAccount $account, ProviderPaymentRequest $request): ProviderPayment;

    public function getPayment(ProviderAccount $account, string $providerPaymentId): ProviderPayment;
}
