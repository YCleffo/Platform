<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\RefundLookup;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use Doctrine\DBAL\Connection;

final class RefundHistory
{
    public const MISSING = 'provider_refund_not_found';

    /** @return list<ProviderRefund> */
    public static function read(RefundProviderGateway $gateway, ProviderAccount $account, RefundProviderRequest $request): array
    {
        if (!$gateway instanceof RefundLookup) {
            throw new \DomainException('Provider refund lookup is unavailable.');
        }
        return $gateway->listRefunds($account, $request->providerPaymentId);
    }

    /**
     * The provider already holds this request when only the answer to its POST was lost.
     *
     * @param list<ProviderRefund> $history
     */
    public static function accepted(RefundProviderRequest $request, array $history): ?ProviderRefund
    {
        $own = array_values(array_filter($history, static fn (ProviderRefund $refund): bool => $refund->localRefundId === $request->refundId));
        if (count($own) > 1) {
            throw new \DomainException('Several provider refunds match the local request.');
        }
        return $own[0] ?? null;
    }

    /**
     * An absent local marker is insufficient. Every provider refund must be accounted for
     * by a different local refund and every bound local reference must occur exactly once.
     *
     * @param list<ProviderRefund> $history
     */
    public static function assertAbsent(Connection $db, string $paymentId, RefundProviderRequest $request, array $history): void
    {
        $known = [];
        foreach ($db->fetchAllAssociative(<<<'SQL'
SELECT COALESCE(settles_refund_id,id) AS id, provider_refund_id, amount_minor, currency, status
FROM commercial.refunds
WHERE payment_id=? AND id<>? AND (provider_refund_id IS NOT NULL OR status='succeeded')
SQL, [$paymentId, $request->refundId]) as $other) {
            $reference = $other['provider_refund_id'];
            if (!is_string($reference) || isset($known[$reference])) {
                throw new \DomainException('Incomplete local refund history.');
            }
            $known[$reference] = $other;
        }
        foreach ($history as $refund) {
            $local = $known[$refund->id] ?? null;
            if ($local === null || $refund->providerPaymentId !== $request->providerPaymentId
                || $refund->localRefundId !== $local['id'] || $refund->status !== $local['status']
                || $refund->amountMinor !== Money::nonNegativeBigInt($local['amount_minor'])
                || $refund->currency !== $local['currency']) {
                throw new \DomainException('The provider refund history does not match this payment.');
            }
            unset($known[$refund->id]);
        }
        if ($known !== []) {
            throw new \DomainException('Incomplete provider refund history.');
        }
    }
}
