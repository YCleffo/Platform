<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Shared\Domain\TextPolicy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class ReviewRefund
{
    /** Shared read model for the operator queue and backlog metrics. Alias r is commercial.refunds. */
    public const QUEUE_PREDICATE = "r.status='pending' AND (r.review_status='requested' OR r.last_error_code='refund_manual_review')";
    public const OPEN_LATE_CONFLICT = "r.status='canceled' AND r.last_error_code='" . RefundHistory::MISSING . "' AND " . <<<'SQL'
EXISTS (
 SELECT FROM commercial.refund_late_conflicts evidence
 WHERE evidence.refund_id=r.id AND NOT EXISTS (
    SELECT FROM commercial.refunds settled WHERE settled.settles_refund_id=r.id AND settled.status='succeeded'
     AND (evidence.provider_refund_id IS NULL OR settled.provider_refund_id=evidence.provider_refund_id)
 )
)
SQL;

    public static function hasOpenConflict(Connection $db, string $paymentId): bool
    {
        return $db->fetchOne('SELECT 1 FROM commercial.refunds r WHERE r.payment_id=? AND ' . self::OPEN_LATE_CONFLICT . ' LIMIT 1', [$paymentId]) !== false;
    }

    public const NOTIFICATION = 'refund.review_notification_requested';
    private const RECIPIENTS = FinancialOperator::ACTIVE . <<<'SQL'

 AND u.email_verified_at IS NOT NULL
 AND EXISTS (SELECT 1 FROM commercial.refunds r WHERE r.id=? AND r.status='pending'
             AND r.review_status='requested' AND r.requested_by<>u.id)
SQL;

    public function __construct(private Connection $connection)
    {
    }

    /** Called once, in the transaction that creates the reservation. Never queue the address. */
    public static function notifyOperators(Connection $db, string $refundId): void
    {
        $db->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload)
            SELECT ?, 'refund', ?::uuid, jsonb_build_object('refund_id', ?::uuid, 'operator_id', u.id) " . self::RECIPIENTS,
            [self::NOTIFICATION, $refundId, $refundId, $refundId]);
    }

    public static function notificationRecipient(Connection $db, string $refundId, string $operatorId): ?string
    {
        $recipient = $db->fetchOne('SELECT u.email ' . self::RECIPIENTS . ' AND u.id=?', [$refundId, $operatorId]);
        return is_string($recipient) ? $recipient : null;
    }

    /** @param array<string,mixed> $row */
    public static function canCloseMissing(array $row, string $actorId): bool
    {
        $start = match ($row['review_status']) {
            'approved' => $row['reviewed_at'],
            null => is_string($row['plan_change_id']) ? $row['created_at'] : null,
            default => null,
        };
        return is_string($start) && ProviderRequestWindow::expired($start)
            && $row['last_error_code'] === 'refund_manual_review'
            && $row['provider_refund_id'] === null && $row['requested_by'] !== strtolower($actorId)
            && ($row['missing_check_after'] === null || new \DateTimeImmutable((string) $row['missing_check_after']) <= new \DateTimeImmutable());
    }

    /** @return array{id:string,review_status:string} */
    public function decide(string $actorId, string $refundId, bool $approve, string $correlationId, ?string $customerReason = null): array
    {
        if (!Uuid::isValid($actorId) || !Uuid::isValid($refundId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid refund review identifier.');
        }

        if ($customerReason !== null) {
            $customerReason = TextPolicy::label($customerReason, 500);
            if ($approve || preg_match('/\S/u', $customerReason) !== 1 || preg_match('/\p{Cc}/u', $customerReason) !== 0) {
                throw new \InvalidArgumentException('Invalid customer rejection reason.');
            }
        }

        return $this->connection->transactional(function (Connection $db) use ($actorId, $refundId, $approve, $correlationId, $customerReason): array {
            if (!FinancialOperator::isAuthorized($db, $actorId, lock: true)) {
                throw new AccessDeniedException('Active financial operator authorization required.');
            }
            RefundAvailability::lockPayment($db, $refundId);
            $row = $db->fetchAssociative('SELECT * FROM commercial.refunds WHERE id=? AND review_status IS NOT NULL FOR UPDATE', [$refundId]);
            if ($row === false || $row['requested_by'] === strtolower($actorId)) {
                throw new AccessDeniedException('Independent financial review required.');
            }
            $decision = $approve ? 'approved' : 'rejected';
            $result = ['id' => (string) $row['id'], 'review_status' => $decision];
            if ($row['review_status'] === $decision && $row['reviewed_by'] === strtolower($actorId)) {
                if ($row['customer_rejection_reason'] !== $customerReason) {
                    throw new \DomainException('Refund request already reviewed with a different reason.');
                }
                return $result;
            }
            if ($row['review_status'] !== 'requested') {
                throw new \DomainException('Refund request already reviewed.');
            }
            if ($approve) {
                $payment = RefundAvailability::providerPayment($db, (string) $row['commercial_account_id'], (string) $row['payment_id'], forUpdate: true);
                if ($payment === null || RefundAvailability::balance($db, $payment)['blocked'] !== null) {
                    throw new \DomainException('Refund payment is no longer eligible.');
                }
            }
            $status = $approve ? 'pending' : 'canceled';
            $db->executeStatement(<<<'SQL'
UPDATE commercial.refunds SET reviewed_by=?, reviewed_at=clock_timestamp(), review_status=?, status=?,
 completed_at=CASE WHEN ?='rejected' THEN clock_timestamp() END, last_error_code=?, customer_rejection_reason=?, updated_at=now()
WHERE id=?
SQL, [$actorId, $decision, $status, $decision, $approve ? null : 'review_rejected', $customerReason, $refundId]);
            $db->executeStatement("INSERT INTO commercial.audit_events (actor_type,actor_id,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
                VALUES ('control_user',?,?,?,'refund',?,?,'success')", [$actorId, $row['commercial_account_id'], 'refund.' . $decision, $refundId, $correlationId]);
            $db->executeStatement("INSERT INTO commercial.outbox_events (event_type,aggregate_type,aggregate_id,payload)
                VALUES (?,'refund',?,jsonb_build_object('refund_id',?::text,'payment_id',?::text,'commercial_account_id',?::text,
                  'amount_minor',?::bigint,'currency',?::text,'status',?::text))",
                [$approve ? 'refund.created' : 'refund.canceled', $refundId, $row['id'], $row['payment_id'], $row['commercial_account_id'], $row['amount_minor'], $row['currency'], $status]);

            return $result;
        });
    }
}
