<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Support;

use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\RefundLookup;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\RefundProviderRequest;

final class FakeRefundProviderGateway implements RefundProviderGateway, RefundLookup
{
    /** @var list<array{ProviderAccount, RefundProviderRequest}> */
    public array $createCalls = [];
    /** @var list<array{ProviderAccount, string}> */
    public array $getCalls = [];
    /** @var array<string, ProviderRefund|PaymentProviderException> */
    public array $refunds = [];
    public ?PaymentProviderException $createFailure = null;
    public ?PaymentProviderException $lookupFailure = null;
    public int $listCalls = 0;
    public ?\Closure $duringList = null;
    public ?\Closure $duringCreate = null;

    /** @return list<ProviderRefund> */
    public function listRefunds(ProviderAccount $account, string $providerPaymentId): array
    {
        ++$this->listCalls;
        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }
        $refunds = [];
        foreach ($this->refunds as $item) {
            if ($item instanceof ProviderRefund && $item->providerPaymentId === $providerPaymentId) {
                $refunds[] = $item;
            }
        }
        if ($this->duringList !== null) {
            ($this->duringList)();
        }
        return $refunds;
    }

    public function findRefund(ProviderAccount $account, RefundProviderRequest $request): ?string
    {
        if ($this->lookupFailure !== null) {
            throw $this->lookupFailure;
        }
        $matches = array_filter($this->refunds, static fn ($item): bool => $item instanceof ProviderRefund
            && $item->providerPaymentId === $request->providerPaymentId && $item->localRefundId === $request->refundId);
        if (count($matches) > 1) {
            throw new \DomainException('Ambiguous refund.');
        }
        return array_key_first($matches);
    }

    public function createRefund(ProviderAccount $account, RefundProviderRequest $request, \Closure $beforeDispatch): ProviderRefund
    {
        $beforeDispatch();
        $this->createCalls[] = [$account, $request];
        if ($this->duringCreate !== null) {
            ($this->duringCreate)();
        }
        if ($this->createFailure !== null) {
            $failure = $this->createFailure;
            $this->createFailure = null;
            throw $failure;
        }
        $refund = new ProviderRefund('yk-refund-' . str_replace('-', '', $request->refundId), $request->providerPaymentId, 'pending', $request->amountMinor, $request->currency, null, $request->refundId);
        $this->refunds[$refund->id] = $refund;

        return $refund;
    }

    public function getRefund(ProviderAccount $account, string $providerRefundId): ProviderRefund
    {
        $this->getCalls[] = [$account, $providerRefundId];
        $refund = $this->refunds[$providerRefundId] ?? null;
        if ($refund instanceof PaymentProviderException) {
            throw $refund;
        }
        if (!$refund instanceof ProviderRefund) {
            throw PaymentProviderException::uncertain('provider_refund_unavailable');
        }

        return $refund;
    }
}
