<?php

declare(strict_types=1);

namespace ControlPlane\Subscription\Application;

use ControlPlane\Refund\Application\ReserveUnappliedPlanChangeRefund;
use ControlPlane\Shared\Application\IsolatedBatch;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

/** A canceled provider refund is a durable operator case, never a completed compensation. */
final readonly class MarkFailedPlanChangeCompensations
{
    private IsolatedBatch $batch;

    public function __construct(private Connection $connection, ?IsolatedBatch $batch = null)
    {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    public function runBatch(int $limit, string $correlationId): int
    {
        if ($limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid compensation recovery batch.');
        }
        $settled = ReserveUnappliedPlanChangeRefund::SETTLED;
        $ids = $this->connection->fetchFirstColumn(<<<SQL
SELECT c.id FROM commercial.subscription_plan_changes c
JOIN commercial.payments p ON p.invoice_id=c.invoice_id
JOIN commercial.refunds r ON r.payment_id=p.id
 AND r.client_request_key='plan-change-unapplied-' || c.id::text
WHERE c.status='paid_unapplied' AND c.compensation_status='pending' AND r.status='canceled' AND NOT $settled
ORDER BY c.updated_at, c.id LIMIT ?
SQL, [$limit], [ParameterType::INTEGER]);
        $marked = 0;
        $this->batch->runAll('plan_change.hand_over_compensation', $correlationId, $ids, function (string $id) use ($correlationId, &$marked, $settled): void {
            $marked += $this->connection->transactional(function (Connection $db) use ($id, $correlationId, $settled): int {
                $sourceId = $db->fetchOne('SELECT source_subscription_id FROM commercial.subscription_plan_changes WHERE id=?', [$id]);
                if (!is_string($sourceId)) return 0;
                $db->executeQuery('SELECT id FROM commercial.subscriptions WHERE id=? FOR UPDATE', [$sourceId]);
                $change = $db->fetchAssociative('SELECT status, compensation_status, commercial_account_id, invoice_id FROM commercial.subscription_plan_changes WHERE id=? FOR UPDATE', [$id]);
                if ($change === false || $change['status'] !== 'paid_unapplied' || $change['compensation_status'] !== 'pending') return 0;
                $db->executeQuery('SELECT id FROM commercial.payments WHERE invoice_id=? FOR UPDATE', [$change['invoice_id']]);
                $canceled = $db->fetchOne(<<<SQL
SELECT r.id FROM commercial.subscription_plan_changes c JOIN commercial.payments p ON p.invoice_id=c.invoice_id
JOIN commercial.refunds r ON r.payment_id=p.id
WHERE c.id=? AND r.client_request_key='plan-change-unapplied-' || c.id::text AND r.status='canceled'
 AND NOT $settled FOR UPDATE OF r
SQL, [$id]);
                if (!is_string($canceled)) return 0;
                $db->executeStatement("UPDATE commercial.subscription_plan_changes SET compensation_status='recovery_required', compensation_reason='provider_refund_canceled', updated_at=now() WHERE id=?", [$id]);
                $db->executeStatement("INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('system', ?, 'subscription.plan_change_recovery_required', 'subscription_plan_change', ?, ?, 'failure')", [$change['commercial_account_id'], $id, $correlationId]);
                return 1;
            });
        });
        return $marked;
    }
}
