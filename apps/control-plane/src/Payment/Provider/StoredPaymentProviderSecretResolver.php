<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

use ControlPlane\Payment\Provider\YooKassa\EnvPaymentProviderSecretResolver;
use ControlPlane\Shared\Security\IntegrationVault;

final readonly class StoredPaymentProviderSecretResolver implements PaymentProviderSecretResolver
{
    public function __construct(private IntegrationVault $vault, private EnvPaymentProviderSecretResolver $environment)
    {
    }

    public function resolve(ProviderAccount $account): string
    {
        if (str_starts_with($account->secretRef, 'env:')) {
            return $this->environment->resolve($account);
        }

        return $this->vault->resolve($account->secretRef, 'payment.' . $account->providerCode, $account->externalAccountId);
    }
}
