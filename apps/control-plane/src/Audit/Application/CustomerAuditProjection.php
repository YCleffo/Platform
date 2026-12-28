<?php

declare(strict_types=1);

namespace ControlPlane\Audit\Application;

/**
 * The account journal and its aggregates must filter, count and paginate the
 * same publications. Internal financial audit remains append-only and private.
 */
final class CustomerAuditProjection
{
    public const SQL = <<<'SQL'
SELECT id, event_id, occurred_at, commercial_account_id, actor_type, actor_id, action,
       resource_type, resource_id,
       -- Settlement can publish several events under the same operator request.
       CASE WHEN resource_type NOT IN ('payment_attempt', 'payment', 'invoice', 'subscription',
                                       'subscription_plan_change', 'receipt', 'saved_payment_method')
            THEN correlation_id END AS correlation_id,
       outcome, CASE WHEN resource_type = 'payment_attempt' THEN '{}'::jsonb ELSE metadata END AS metadata
FROM commercial.audit_events
WHERE NOT starts_with(resource_type, 'refund')
  AND resource_type <> 'external_compensation_attestation'
  AND action NOT IN ('payment.review_requested', 'payment.absence_check_requested')
  AND (resource_type <> 'payment_attempt'
       OR (actor_type = 'system' AND actor_id IS NULL AND action IN ('payment.attempt.failed', 'payment_method.saved')))
  AND NOT starts_with(action, 'refund')
  AND NOT starts_with(action, 'receipt.refund')
  AND NOT starts_with(action, 'subscription.plan_change_refund')
  AND NOT starts_with(action, 'subscription.plan_change_recovery')
  AND NOT starts_with(action, 'subscription.external_compensation')

UNION ALL

-- Publish the change of customer status, never the underlying operator action.
-- A provider failure and a manual cancellation both publish the same cancellation.
SELECT e.id, e.event_id, e.occurred_at, e.commercial_account_id, 'system', NULL, e.action,
       e.resource_type, r.id::text, NULL, 'success',
       jsonb_strip_nulls(jsonb_build_object(
           'amount_minor', r.amount_minor, 'currency', r.currency,
           'customer_rejection_reason', CASE WHEN e.action = 'refund.rejected' THEN r.customer_rejection_reason END
       ))
FROM commercial.audit_events e
JOIN commercial.refunds r
  ON r.commercial_account_id = e.commercial_account_id
 AND r.id = CASE WHEN pg_input_is_valid(e.resource_id, 'uuid') THEN e.resource_id::uuid END
WHERE e.resource_type = 'refund'
  AND r.status IN ('pending', 'canceled', 'succeeded')
  AND (e.outcome = 'success' OR (e.outcome = 'failure' AND e.action = 'refund.canceled'))
  AND (
       (e.action = 'refund.requested' AND r.review_status IN ('requested', 'approved', 'rejected'))
    OR (e.action = 'refund.approved' AND r.review_status = 'approved')
    OR (e.action = 'refund.rejected' AND r.review_status = 'rejected' AND r.status = 'canceled')
    OR (e.action IN ('refund.canceled', 'refund.succeeded') AND e.action = 'refund.' || r.status
        AND (r.review_status IS NULL OR r.review_status = 'approved'))
  )
SQL;
}
