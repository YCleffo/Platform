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

final readonly class RefundHistory
{
    public const MISSING = 'provider_refund_not_found';

    /** @param list<ProviderRefund> $entries */
    private function __construct(
        private ProviderAccount $merchant,
        private RefundProviderRequest $request,
        private int $merchantRevision,
        public array $entries,
    ) {}

    public static function read(RefundProviderGateway $gateway, ProviderAccount $account, RefundProviderRequest $request, int $merchantRevision): self
    {
        if (!$gateway instanceof RefundLookup) {
            throw new \DomainException('Provider refund lookup is unavailable.');
        }
        return new self($account, $request, $merchantRevision, $gateway->listRefunds($account, $request->providerPaymentId));
    }

    public function assertCurrent(ProviderAccount $merchant, RefundProviderRequest $request, int $merchantRevision): void
    {
        if ($merchant != $this->merchant || $request != $this->request || $merchantRevision !== $this->merchantRevision) {
            throw new \DomainException('The original merchant or refund changed during reconciliation.');
        }
    }

    /** @return array<string,mixed> */
    public function lockPayment(Connection $db, string $accountId, string $paymentId): array
    {
        $payment = RefundAvailability::providerPayment($db, $accountId, $paymentId, forUpdate: true);
        if ($payment === null || $payment['provider_payment_id'] !== $this->request->providerPaymentId
            || $payment['provider_account_id'] !== $this->merchant->id) {
            throw new \DomainException('The original payment is unavailable.');
        }
        return $payment;
    }

    /** The provider already holds this request when only the answer to its POST was lost. */
    public function accepted(): ?ProviderRefund
    {
        $own = array_values(array_filter($this->entries, fn (ProviderRefund $refund): bool => $refund->localRefundId === $this->request->refundId));
        if (count($own) > 1) {
            throw new \DomainException('Several provider refunds match the local request.');
        }
        return $own[0] ?? null;
    }

    /** @return list<ProviderRefund> */
    public function otherRefunds(): array
    {
        return array_values(array_filter($this->entries, fn (ProviderRefund $refund): bool => $refund->localRefundId !== $this->request->refundId));
    }

    /** An absent local marker is insufficient. Account for all other refunds, including disputed payouts. */
    public function assertAbsent(Connection $db, string $paymentId): void
    {
        $this->assertMatches($db, $paymentId, $this->entries, $this->request->refundId);
    }

    public function assertOthersMatch(Connection $db, string $paymentId): void
    {
        $this->assertMatches($db, $paymentId, $this->otherRefunds(), $this->request->refundId);
    }

    /** External compensation also requires proof of a bound provider cancellation, when present. */
    public function assertComplete(Connection $db, string $paymentId): void
    {
        $this->assertMatches($db, $paymentId, $this->entries, null);
    }

    /** @param list<ProviderRefund> $history */
    private function assertMatches(Connection $db, string $paymentId, array $history, ?string $excludeId): void
    {
        $known = [];
        // A verified, disputed payout remains part of the merchant's history. A different
        // unbound reservation can only be released when the fresh list confirms it exactly.
        $open = ReviewRefund::OPEN_LATE_CONFLICT;
        foreach ($db->fetchAllAssociative(<<<SQL
SELECT COALESCE(settles_refund_id,id) AS id, provider_refund_id, amount_minor, currency, status
FROM commercial.refunds
WHERE payment_id=? AND id IS DISTINCT FROM ?::uuid AND (provider_refund_id IS NOT NULL OR status='succeeded')
UNION ALL
SELECT r.id, CASE WHEN count(e.provider_refund_id)=1 THEN max(e.provider_refund_id) END,
       r.amount_minor, r.currency, 'succeeded'
FROM commercial.refunds r JOIN commercial.refund_late_conflicts e ON e.refund_id=r.id
WHERE r.payment_id=? AND r.id IS DISTINCT FROM ?::uuid AND $open
GROUP BY r.id
SQL, [$paymentId, $excludeId, $paymentId, $excludeId]) as $other) {
            $reference = $other['provider_refund_id'];
            if (!is_string($reference) || isset($known[$reference])) {
                throw new \DomainException('Incomplete local refund history.');
            }
            $known[$reference] = $other;
        }
        foreach ($history as $refund) {
            $local = $known[$refund->id] ?? null;
            if ($local === null || $refund->providerPaymentId !== $this->request->providerPaymentId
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
