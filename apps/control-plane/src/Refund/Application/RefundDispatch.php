<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Payment\Provider\ProviderRequestWindow;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;

/** One submission under the refund's session lock. Only the transport can mark a POST as dispatched. */
final class RefundDispatch
{
    private ?bool $first = null;

    public function __construct(
        private readonly Connection $connection,
        private readonly string $refundId,
        private readonly string $windowStart,
    ) {
    }

    public function wasDispatched(): bool
    {
        return $this->first !== null;
    }

    public function wasFirstPost(): bool
    {
        return $this->first === true;
    }

    public function beforePost(): void
    {
        if ($this->wasDispatched()) {
            throw new \LogicException('A refund submission may dispatch only once.');
        }
        $refundId = $this->refundId;
        $first = $this->connection->transactional(static function (Connection $db) use ($refundId): bool {
            RefundAvailability::lockPayment($db, $refundId);
            $row = $db->fetchAssociative(<<<'SQL'
SELECT payment_id, COALESCE(reviewed_at, created_at) AS window_start, last_attempted_at IS NULL AS first_dispatch
FROM commercial.refunds WHERE id=? AND status='pending' AND provider_refund_id IS NULL
    AND last_error_code IS DISTINCT FROM 'refund_manual_review' FOR UPDATE
SQL, [$refundId]);
            if ($row === false || ProviderRequestWindow::expired((string) $row['window_start'])) {
                throw new RefundDispatchSkipped();
            }
            if (ReviewRefund::hasOpenConflict($db, (string) $row['payment_id'])) {
                throw new \DomainException('The payment has an unresolved late refund.');
            }
            if (RefundAvailability::reservedForPlanChange($db, (string) $row['payment_id'], $refundId)) {
                throw new \DomainException('The payment is reserved for plan change compensation.');
            }
            // Commit the latest dispatch before the POST, including a crash before any response.
            $db->executeStatement(<<<'SQL'
WITH dispatch AS (SELECT clock_timestamp() AS sent_at)
UPDATE commercial.refunds SET last_attempted_at=sent_at,
    missing_check_after=GREATEST(missing_check_after, sent_at + ? * interval '1 second')
FROM dispatch WHERE id=?
SQL, [ProviderRequestWindow::SECONDS, $refundId], [ParameterType::INTEGER]);
            return (bool) $row['first_dispatch'];
        });
        // Even the transaction commit can cross the deadline.
        if (ProviderRequestWindow::expired($this->windowStart)) {
            throw new RefundDispatchSkipped();
        }
        $this->first = $first;
    }
}
