<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Provider\YooKassa;

use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\RefundLookup;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use ControlPlane\Shared\Domain\IdentifierPolicy;

final readonly class YooKassaRefundGateway implements RefundProviderGateway, RefundLookup
{
    private const MAX_LOOKUP_PAGES = 10;

    public function __construct(private YooKassaApi $api)
    {
    }

    public function createRefund(ProviderAccount $account, RefundProviderRequest $request, \Closure $beforeDispatch): ProviderRefund
    {
        if ($request->currency !== 'RUB' || $request->amountMinor <= 0) {
            throw new \DomainException('YooKassa refund requires positive RUB money.');
        }

        $payload = [
            'payment_id' => IdentifierPolicy::opaqueKey($request->providerPaymentId),
            'amount' => ['value' => YooKassaApi::formatMinor($request->amountMinor), 'currency' => 'RUB'],
            'description' => 'Refund ' . $request->refundId,
        ];

        return $this->api->create($account, 'refunds', $request->providerRequestKey, $payload, $this->parse(...), $beforeDispatch);
    }

    public function getRefund(ProviderAccount $account, string $providerRefundId): ProviderRefund
    {
        return $this->api->get($account, 'refunds', $providerRefundId, $this->parse(...));
    }

    public function findRefund(ProviderAccount $account, RefundProviderRequest $request): ?string
    {
        $match = null;
        foreach ($this->refundItems($account, $request->providerPaymentId) as $item) {
            if (($item['description'] ?? null) !== 'Refund ' . $request->refundId) {
                continue;
            }
            if ($match !== null && $item['id'] !== $match) {
                throw new \DomainException('Several provider refunds match the local request.');
            }
            $match = $item['id'];
        }
        return $match;
    }

    public function listRefunds(ProviderAccount $account, string $providerPaymentId): array
    {
        $refunds = [];
        foreach ($this->refundItems($account, $providerPaymentId) as $item) {
            try {
                $refunds[] = $this->parse($item);
            } catch (\Exception) {
                throw new \DomainException('Invalid refund in payment history.');
            }
        }
        return $refunds;
    }

    /** @return \Generator<int, array{id:string, ...}> */
    private function refundItems(ProviderAccount $account, string $providerPaymentId): \Generator
    {
        $cursor = null;
        $seen = [];
        for ($i = 0; $i < self::MAX_LOOKUP_PAGES; ++$i) {
            $page = $this->api->refundList($account, $providerPaymentId, $cursor);
            $items = $page['items'] ?? null;
            if (($page['type'] ?? null) !== 'list' || !is_array($items) || !array_is_list($items)) {
                throw new \DomainException('Invalid provider refund list.');
            }
            foreach ($items as $item) {
                if (!is_array($item) || !is_string($item['id'] ?? null) || ($item['payment_id'] ?? null) !== $providerPaymentId
                    || (array_key_exists('description', $item) && !is_string($item['description']))) {
                    throw new \DomainException('Unexpected provider refund list item.');
                }
                $item['id'] = IdentifierPolicy::opaqueKey($item['id']);
                yield $item;
            }
            $cursor = $page['next_cursor'] ?? null;
            if ($cursor === null) {
                return;
            }
            if (!is_string($cursor) || $cursor === '' || strlen($cursor) > 4096 || isset($seen[$cursor])) {
                throw new \DomainException('Invalid provider refund cursor.');
            }
            $seen[$cursor] = true;
        }
        throw new \DomainException('Provider refund lookup did not finish.');
    }

    private function parse(mixed $data): ProviderRefund
    {
        if (!is_array($data) || array_is_list($data) || !is_string($data['id'] ?? null)
            || !is_string($data['payment_id'] ?? null) || !is_string($data['status'] ?? null)
            || !is_array($data['amount'] ?? null) || !isset($data['amount']['value']) || !is_string($data['amount']['currency'] ?? null)) {
            throw new \UnexpectedValueException('Invalid provider refund response.');
        }
        if (!in_array($data['status'], ['pending', 'succeeded', 'canceled'], true) || $data['amount']['currency'] !== 'RUB') {
            throw new \UnexpectedValueException('Unsupported provider refund state.');
        }
        $completedAt = null;
        if ($data['status'] !== 'pending') {
            $timestamp = $data['created_at'] ?? null;
            if (!is_string($timestamp) || preg_match('/(?:Z|[+-][0-9]{2}:[0-9]{2})\z/D', $timestamp) !== 1) {
                throw new \UnexpectedValueException('Invalid provider refund timestamp.');
            }
            $completedAt = (new \DateTimeImmutable($timestamp))->setTimezone(new \DateTimeZone('UTC'));
        }

        $localRefundId = null;
        if (is_string($data['description'] ?? null) && preg_match('/\ARefund ([0-9a-f-]{36})\z/D', $data['description'], $matches) === 1 && \Symfony\Component\Uid\Uuid::isValid($matches[1])) {
            $localRefundId = strtolower($matches[1]);
        }

        return new ProviderRefund(IdentifierPolicy::opaqueKey($data['id']), IdentifierPolicy::opaqueKey($data['payment_id']), $data['status'], YooKassaApi::parseMinor($data['amount']['value']), $data['amount']['currency'], $completedAt, $localRefundId);
    }
}
