<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface RefundLookup
{
    /** Return the unique provider reference, or null after a complete search without a match. */
    public function findRefund(ProviderAccount $account, RefundProviderRequest $request): ?string;

    /** @return list<ProviderRefund> All refunds of this payment, including unmarked ones. Throw on any incomplete read. */
    public function listRefunds(ProviderAccount $account, string $providerPaymentId): array;
}
