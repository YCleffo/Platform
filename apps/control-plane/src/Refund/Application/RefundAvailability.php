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

    /**
     * The command checks this after locking the payment and returning any idempotent result.
     * @param array<string,mixed> $payment
     * @return array{refunded:int, available:int, blocked:?string}
     */
    public static function balance(Connection $connection, array $payment): array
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
             AND r.last_error_code=? AND $planChange IS NOT NULL
       ) THEN 1 ELSE 0 END AS external_claim
FROM commercial.refunds
WHERE payment_id = ? AND status IN ('pending', 'succeeded')
SQL, [$payment['id'], $payment['id'], RefundHistory::MISSING, $payment['id']]);
        if ($totals === false) {
            throw new \LogicException('Refund balance is unavailable.');
        }

        $blocked = null;
        if ((int) $totals['external_claim'] === 1) {
            $blocked = 'External compensation already claims this payment.';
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
}
