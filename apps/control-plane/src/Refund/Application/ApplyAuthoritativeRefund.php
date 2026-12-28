<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Billing\Domain\Money;
use ControlPlane\Fiscalization\Application\CreateRefundReceiptObligation;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class ApplyAuthoritativeRefund
{
    public function __construct(private Connection $connection, private CreateRefundReceiptObligation $receipts)
    {
    }

    /** The caller has locked the payment and checked the full merchant history. No new provider request is made. */
    public function recordLateSettlement(RefundProviderRequest $original, ProviderRefund $confirmed, string $actorId, string $correlationId): string
    {
        if (!$this->connection->isTransactionActive() || $confirmed->status !== 'succeeded' || $confirmed->localRefundId !== $original->refundId) {
            throw new \LogicException('A late settlement requires an original verified refund and a transaction.');
        }
        $id = Uuid::v7()->toRfc4122();
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO commercial.refunds
    (id,settles_refund_id,settled_by,payment_id,commercial_account_id,provider_account_id,amount_minor,currency,
     client_request_key,request_sha256,provider_request_key)
SELECT ?,id,?,payment_id,commercial_account_id,provider_account_id,amount_minor,currency,?,request_sha256,?
FROM commercial.refunds WHERE id=?
SQL, [$id, $actorId, 'late-settlement-' . $id, 'late-settlement-' . $id, $original->refundId]);
        $this->connection->executeStatement(<<<'SQL'
INSERT INTO commercial.refund_items
    (refund_id,invoice_line_id,description,quantity,unit_amount_minor,total_minor,currency,vat_code,payment_subject,payment_mode)
SELECT ?,invoice_line_id,description,quantity,unit_amount_minor,total_minor,currency,vat_code,payment_subject,payment_mode
FROM commercial.refund_items WHERE refund_id=?
SQL, [$id, $original->refundId]);
        $this->apply($id, $confirmed, $original, $correlationId, $actorId);
        $this->connection->executeStatement("INSERT INTO commercial.audit_events
            (actor_type,actor_id,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
            SELECT 'control_user',?,commercial_account_id,'refund.late_reconciled','refund',id,?,'success'
            FROM commercial.refunds WHERE id=?", [$actorId, $correlationId, $original->refundId]);
        return $id;
    }

    public function apply(string $refundId, ProviderRefund $provider, RefundProviderRequest $expected, string $correlationId, ?string $reviewer = null): bool
    {
        if ($provider->providerPaymentId !== $expected->providerPaymentId || $provider->amountMinor !== $expected->amountMinor || $provider->currency !== $expected->currency) {
            throw new \DomainException('Provider refund does not match the immutable local snapshot.');
        }

        $result = $this->connection->transactional(function (Connection $connection) use ($refundId, $provider, $correlationId, $reviewer): ?bool {
            if ($reviewer !== null && !FinancialOperator::isAuthorized($connection, $reviewer, lock: true)) {
                throw new AccessDeniedException('Active financial operator authorization required.');
            }
            RefundAvailability::lockPayment($connection, $refundId);
            $row = $connection->fetchAssociative('SELECT * FROM commercial.refunds WHERE id = ? FOR UPDATE', [$refundId]);
            if ($row === false || !in_array($row['review_status'], [null, 'approved'], true)) {
                throw new \DomainException('Refund was not found.');
            }
            if (is_string($row['provider_refund_id']) && $row['provider_refund_id'] !== $provider->id) {
                throw new \DomainException('Provider refund reference does not match local state.');
            }
            // A marker must agree with the existing binding before we record immutable late evidence.
            // A linked settlement intentionally keeps the original marker on subsequent notifications.
            if ($row['provider_refund_id'] === null) {
                $bound = RefundSnapshot::boundId($connection, (string) $row['provider_account_id'], $provider->id);
                if ($bound !== null) {
                    if ($provider->status === 'succeeded' && $connection->fetchOne(
                        "SELECT 1 FROM commercial.refunds WHERE id=? AND settles_refund_id=? AND status='succeeded'",
                        [$bound, $row['id']]) !== false) {
                        return false;
                    }
                    throw new \DomainException('Provider reference is already bound to another refund.');
                }
            }
            if (in_array($row['status'], ['succeeded', 'canceled'], true)) {
                if ($row['status'] === 'canceled' && $row['last_error_code'] === RefundHistory::MISSING
                    && $provider->status === 'succeeded' && $provider->localRefundId === $row['id']) {
                    $connection->executeStatement('INSERT INTO commercial.refund_late_conflicts(refund_id,provider_refund_id)
                        VALUES (?,?) ON CONFLICT DO NOTHING', [$row['id'], $provider->id]);
                    $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.audit_events (actor_type,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
SELECT 'system', ?, 'refund.late_provider_conflict', 'refund', ?, ?, 'failure'
WHERE NOT EXISTS (
    SELECT FROM commercial.audit_events WHERE commercial_account_id=? AND action='refund.late_provider_conflict'
        AND resource_type='refund' AND resource_id=?
)
SQL, [$row['commercial_account_id'], $row['id'], $correlationId, $row['commercial_account_id'], $row['id']]);
                    return null;
                }
                if ($row['status'] !== $provider->status) {
                    throw new \DomainException('Terminal refund status does not match provider state.');
                }

                return false;
            }
            if ($reviewer !== null && $row['last_error_code'] === 'refund_manual_review') {
                $connection->executeStatement("INSERT INTO commercial.audit_events
                    (actor_type, actor_id, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome)
                    VALUES ('control_user', ?, ?, 'refund.reconciled', 'refund', ?, ?, 'success')",
                    [$reviewer, $row['commercial_account_id'], $refundId, $correlationId]);
            }
            $connection->executeStatement('UPDATE commercial.refunds SET provider_refund_id = COALESCE(provider_refund_id, ?), last_attempted_at = clock_timestamp(), last_error_code = NULL, updated_at = now() WHERE id = ?', [$provider->id, $refundId]);
            if ($provider->status === 'pending') {
                return false;
            }
            $completed = ($provider->completedAt ?? new \DateTimeImmutable('now'))->setTimezone(new \DateTimeZone('UTC'))->format('Y-m-d H:i:s.uP');
            $error = $provider->status === 'canceled' ? 'provider_refund_canceled' : null;
            $connection->executeStatement('UPDATE commercial.refunds SET status = ?, completed_at = ?::timestamptz, last_error_code = ?, updated_at = now() WHERE id = ?', [$provider->status, $completed, $error, $refundId]);
            $event = 'refund.' . $provider->status;
            $outcome = $provider->status === 'succeeded' ? 'success' : 'failure';
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('system', ?, ?, 'refund', ?, ?, ?)", [$row['commercial_account_id'], $event, $refundId, $correlationId, $outcome]);
            $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES (?, 'refund', ?, jsonb_build_object('refund_id', ?::text, 'payment_id', ?::text, 'status', ?::text, 'amount_minor', ?::bigint, 'currency', ?::text))", [$event, $refundId, $refundId, $row['payment_id'], $provider->status, Money::nonNegativeBigInt($row['amount_minor']), $row['currency']]);
            if ($provider->status === 'succeeded') {
                $this->receipts->createInTransaction($connection, $refundId, $correlationId);
            }

            return true;
        });
        if ($result === null) {
            // Commit the discrepancy before the webhook is rejected. A terminal refund stays immutable.
            throw new LateRefundConflict('Late provider success conflicts with a released refund.');
        }
        return $result;
    }
}
