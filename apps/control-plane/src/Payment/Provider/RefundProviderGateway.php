<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider;

interface RefundProviderGateway
{
    /**
     * @param \Closure(): void $beforeDispatch Call once after preparation, immediately before the POST. An exception forbids sending.
     * @param-immediately-invoked-callable $beforeDispatch
     */
    public function createRefund(ProviderAccount $account, RefundProviderRequest $request, \Closure $beforeDispatch): ProviderRefund;

    public function getRefund(ProviderAccount $account, string $providerRefundId): ProviderRefund;
}
