<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Domain\Money;
use Doctrine\DBAL\Connection;

/** Shared by the authorized payment read model and the locked refund command. */
final class RefundAvailability
{
    /** Every refund write takes the payment first. Its balance trigger locks the same row after the refund. */
    public static function lockPayment(Connection $connection, string $refundId): void
    {
        $connection->executeQuery('SELECT id FROM commercial.payments WHERE id=(SELECT payment_id FROM commercial.refunds WHERE id=?) FOR UPDATE', [$refundId]);
    }

    /** @return array<string,mixed>|null */
    public static function providerPayment(Connection $connection, string $accountId, string $paymentId, bool $forUpdate = false): ?array
    {
        $sql = <<<'SQL'
SELECT p.id, p.invoice_id, p.commercial_account_id, p.amount_minor, p.currency, p.status,
       pa.provider_account_id, pa.provider_payment_id,
       ppa.provider_code, ppa.receipt_mode, ppa.receipt_vat_code, ppa.receipt_payment_subject, ppa.receipt_payment_mode
FROM commercial.payments p
JOIN commercial.payment_attempts pa ON pa.payment_id = p.id AND pa.status = 'succeeded'
JOIN commercial.payment_provider_accounts ppa ON ppa.id = pa.provider_account_id
WHERE p.id = ? AND p.commercial_account_id = ?
SQL;
        $payment = $connection->fetchAssociative($sql . ($forUpdate ? ' FOR UPDATE OF p, pa, ppa' : ''), [$paymentId, $accountId]);
        if ($payment === false || $payment['status'] !== 'succeeded' || !is_string($payment['provider_payment_id'])) {
            return null;
        }

        return $payment;
    }

    /** Only the original system reservation can initiate a payout for an outstanding upgrade debt. */
    public static function reservedForPlanChange(Connection $db, string $paymentId, ?string $refundId = null): bool
    {
        $planChange = ReserveUnappliedPlanChangeRefund::PLAN_CHANGE_ID;
        return $db->fetchOne(<<<SQL
SELECT 1 FROM commercial.subscription_plan_changes debt
JOIN commercial.payments paid ON paid.invoice_id=debt.invoice_id
WHERE paid.id=? AND debt.status='paid_unapplied'
  AND debt.id IS DISTINCT FROM (
      SELECT $planChange FROM commercial.refunds r WHERE r.id=? AND r.payment_id=paid.id
  )
LIMIT 1
SQL, [$paymentId, $refundId]) !== false;
    }

    /**
     * The command checks this after locking the payment and returning any idempotent result.
     * @param array<string,mixed> $payment
     * @return array{refunded:int, available:int, blocked:?string}
     */
    public static function balance(Connection $connection, array $payment, ?string $settlingRefundId = null): array
    {
        $planChange = ReserveUnappliedPlanChangeRefund::PLAN_CHANGE_ID;
        $totals = $connection->fetchAssociative(<<<SQL
SELECT COALESCE(sum(amount_minor) FILTER (WHERE status = 'succeeded'), 0) AS refunded,
       COALESCE(sum(amount_minor), 0) AS reserved,
       CASE WHEN EXISTS (
           SELECT 1 FROM commercial.external_compensation_attestations
           WHERE payment_id = ? AND status IN ('proposed', 'approved')
       ) OR EXISTS (
           SELECT FROM commercial.refunds r WHERE r.payment_id=? AND r.status='canceled'
             AND r.last_error_code=? AND r.id IS DISTINCT FROM ?::uuid AND $planChange IS NOT NULL
       ) THEN 1 ELSE 0 END AS external_claim
FROM commercial.refunds
WHERE payment_id = ? AND status IN ('pending', 'succeeded')
SQL, [$payment['id'], $payment['id'], RefundHistory::MISSING, $settlingRefundId, $payment['id']]);
        if ($totals === false) {
            throw new \LogicException('Refund balance is unavailable.');
        }

        $blocked = null;
        if ((int) $totals['external_claim'] === 1) {
            $blocked = 'External compensation already claims this payment.';
        } elseif ($settlingRefundId === null && self::reservedForPlanChange($connection, (string) $payment['id'])) {
            $blocked = 'The payment is reserved for plan change compensation.';
        } elseif ($payment['receipt_mode'] === 'disabled' || $payment['receipt_mode'] !== $payment['provider_code'] || $payment['receipt_vat_code'] === null
            || !is_string($payment['receipt_payment_subject']) || !is_string($payment['receipt_payment_mode'])) {
            $blocked = 'Refund fiscal configuration is incomplete.';
        }

        return [
            'refunded' => Money::nonNegativeBigInt($totals['refunded']),
            'available' => $blocked === null
                ? max(0, Money::nonNegativeBigInt($payment['amount_minor']) - Money::nonNegativeBigInt($totals['reserved']))
                : 0,
            'blocked' => $blocked,
        ];
    }

    /** @param array<string,mixed> $payment A locked provider payment. */
    public static function assertLateSettlement(Connection $db, array $payment, string $refundId, int $amount): void
    {
        $balance = self::balance($db, $payment, $refundId);
        if ($balance['available'] < $amount || $db->fetchOne(<<<'SQL'
SELECT 1 FROM commercial.refund_items target JOIN commercial.invoice_lines line ON line.id=target.invoice_line_id
WHERE target.refund_id=? AND target.total_minor + (
    SELECT COALESCE(sum(ri.total_minor),0) FROM commercial.refund_items ri JOIN commercial.refunds r ON r.id=ri.refund_id
    WHERE ri.invoice_line_id=line.id AND r.payment_id=? AND r.status IN ('pending','succeeded')
) > line.total_minor LIMIT 1
SQL, [$refundId, $payment['id']]) !== false) {
            throw new \DomainException('The payment or its lines already have conflicting claims.');
        }
    }
}
