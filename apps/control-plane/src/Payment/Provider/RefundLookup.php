<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface RefundLookup
{
    /** Return the unique provider reference, or null after a complete search without a match. */
    public function findRefund(ProviderAccount $account, RefundProviderRequest $request): ?string;
}
