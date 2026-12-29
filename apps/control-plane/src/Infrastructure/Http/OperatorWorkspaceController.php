<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Application\OperatorAccess;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Privacy\ControlPrivacyOperator;
use ControlPlane\Refund\Application\ReserveUnappliedPlanChangeRefund;
use ControlPlane\Refund\Application\ReviewRefund;
use Doctrine\DBAL\Connection;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

/** Operator read models only. Existing application services still authorize every write. */
#[Route('/api/control/operator', name: 'control_operator_')]
final class OperatorWorkspaceController extends AbstractController
{
    public function __construct(private readonly Connection $db, private readonly ControlPrivacyOperator $privacy, private readonly OperatorAccess $access) {}

    #[Route('/me', name: 'me', methods: ['GET'])]
    public function me(Request $request): JsonResponse
    {
        $user = $this->actor();
        $permissions = $this->access->permissions($user->id());
        if (!in_array(true, $permissions, true)) {
            return ApiErrorResponse::create($request, 403, 'operator_authorization_required',
                headers: ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
        }
        return $this->privateResponse(['user' => ['id' => $user->id(), 'email' => $user->getUserIdentifier()], ...$permissions]);
    }

    #[Route('/privacy/requests', name: 'requests', methods: ['GET'])]
    public function requests(Request $request): JsonResponse
    {
        $this->privacy->assertAuthorized($this->actor()->id());
        [$limit, $offset] = $this->pagination($request);
        return $this->privateResponse(['items' => $this->db->fetchAllAssociative('SELECT id, subject_kind, subject_reference, billing_profile_id, invoice_id, receipt_id, request_type, source_channel, status, received_at, completed_at, resolution_code FROM commercial.privacy_subject_requests ORDER BY received_at DESC, id DESC LIMIT ? OFFSET ?', [$limit, $offset]), 'total' => (int) $this->db->fetchOne('SELECT count(*) FROM commercial.privacy_subject_requests')]);
    }

    #[Route('/privacy/incidents', name: 'incidents', methods: ['GET'])]
    public function incidents(Request $request): JsonResponse
    {
        $this->privacy->assertAuthorized($this->actor()->id());
        [$limit, $offset] = $this->pagination($request);
        return $this->privateResponse(['items' => $this->db->fetchAllAssociative('SELECT id, status, detected_at, initial_notification_due_at, investigation_notification_due_at, estimated_subjects, containment_reference, investigation_reference, initial_notification_reference, investigation_notification_reference FROM commercial.privacy_incidents ORDER BY detected_at DESC, id DESC LIMIT ? OFFSET ?', [$limit, $offset]), 'total' => (int) $this->db->fetchOne('SELECT count(*) FROM commercial.privacy_incidents')]);
    }

    #[Route('/refund-requests', name: 'refund_requests', methods: ['GET'])]
    public function refundRequests(Request $request): JsonResponse
    {
        $this->requireFinance();
        [$limit, $offset] = $this->pagination($request);
        $queue = '(' . ReviewRefund::QUEUE_PREDICATE . ') OR (' . ReviewRefund::OPEN_LATE_CONFLICT . ')';
        $planChange = ReserveUnappliedPlanChangeRefund::PLAN_CHANGE_ID;
        $items = $this->db->fetchAllAssociative(<<<SQL
SELECT r.id, r.payment_id, ac.display_name AS account_name, r.review_status, r.reviewed_at,
 r.status='canceled' AS late_provider_conflict,
 r.requested_by, r.provider_refund_id, r.last_error_code, r.missing_check_after, $planChange AS plan_change_id,
 CASE WHEN r.review_status='requested' THEN 'requested' ELSE 'manual_review' END AS status,
 CASE WHEN r.last_error_code='refund_manual_review' AND r.provider_refund_id IS NULL AND EXISTS (
   SELECT FROM commercial.audit_events e
   WHERE e.commercial_account_id=r.commercial_account_id AND e.occurred_at=r.last_attempted_at
     AND e.resource_type='refund' AND e.resource_id=r.id::text AND e.action='refund.lookup.marker_not_found'
     AND e.actor_type='system' AND e.outcome='success'
 ) THEN to_char(r.last_attempted_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"') END AS marker_not_found_at,
 r.amount_minor, r.currency, r.created_at
FROM commercial.refunds r JOIN commercial.commercial_accounts ac ON ac.id=r.commercial_account_id
WHERE $queue ORDER BY r.created_at, r.id LIMIT ? OFFSET ?
SQL, [$limit, $offset]);
        $actor = $this->actor()->id();
        foreach ($items as $index => $row) {
            $items[$index] = array_intersect_key($row, array_flip(['id', 'payment_id', 'account_name', 'status', 'amount_minor', 'currency', 'created_at']));
            if ($row['status'] === 'manual_review') {
                if ($row['plan_change_id'] !== null) {
                    $items[$index]['plan_change_id'] = $row['plan_change_id'];
                }
                $items[$index]['marker_not_found_at'] = $row['marker_not_found_at'];
                $items[$index]['can_close_missing'] = ReviewRefund::canCloseMissing($row, $actor);
                if ($row['late_provider_conflict']) {
                    $items[$index]['late_provider_conflict'] = true;
                    $items[$index]['can_resolve_late'] = $row['requested_by'] !== strtolower($actor);
                }
            }
        }
        return $this->privateResponse(['items' => $items, 'total' => (int) $this->db->fetchOne("SELECT count(*) FROM commercial.refunds r WHERE $queue")]);
    }

    #[Route('/payment-reconciliations', name: 'payment_reconciliations', methods: ['GET'])]
    public function paymentReconciliations(Request $request): JsonResponse
    {
        $this->requireFinance();
        [$limit, $offset] = $this->pagination($request);
        return $this->privateResponse(['items' => $this->db->fetchAllAssociative(<<<'SQL'
SELECT a.id, a.payment_id, ac.display_name AS account_name, a.reconciliation_status AS status, p.amount_minor, p.currency, a.created_at
FROM commercial.payment_attempts a JOIN commercial.payments p ON p.id=a.payment_id
JOIN commercial.commercial_accounts ac ON ac.id=p.commercial_account_id
WHERE a.reconciliation_status IS NOT NULL
ORDER BY (a.reconciliation_status='manual_review') DESC, a.created_at, a.id LIMIT ? OFFSET ?
SQL, [$limit, $offset]), 'total' => (int) $this->db->fetchOne("SELECT count(*) FROM commercial.payment_attempts WHERE reconciliation_status IS NOT NULL")]);
    }

    private function requireFinance(): void
    {
        if (!$this->access->finance($this->actor()->id())) throw $this->createAccessDeniedException('Financial operator authorization required.');
    }

    #[Route('/compensations', name: 'compensations', methods: ['GET'])]
    public function compensations(Request $request): JsonResponse
    {
        $this->requireFinance();
        [$limit, $offset] = $this->pagination($request);
        return $this->privateResponse(['items' => $this->db->fetchAllAssociative(<<<'SQL'
SELECT c.id, c.commercial_account_id, ac.display_name AS account_name, c.status, c.compensation_status,
 a.id AS attestation_id, a.status AS attestation_status, a.proposed_by,
 a.external_transaction_reference, a.document_reference, a.document_sha256,
 COALESCE(a.amount_minor, CASE WHEN p.settled_count=1 THEN p.amount_minor END) AS amount_minor,
 COALESCE(a.currency, c.currency) AS currency
FROM commercial.subscription_plan_changes c
JOIN commercial.commercial_accounts ac ON ac.id=c.commercial_account_id
LEFT JOIN LATERAL (
 SELECT count(*) AS settled_count, min(amount_minor) AS amount_minor
 FROM commercial.payments WHERE invoice_id=c.invoice_id AND status='succeeded'
) p ON true
LEFT JOIN commercial.external_compensation_attestations a ON a.plan_change_id=c.id AND a.status IN ('proposed','approved')
WHERE c.compensation_status='recovery_required' OR a.id IS NOT NULL
ORDER BY c.requested_at DESC, c.id DESC LIMIT ? OFFSET ?
SQL, [$limit, $offset]), 'total' => (int) $this->db->fetchOne("SELECT count(*) FROM commercial.subscription_plan_changes c WHERE c.compensation_status='recovery_required' OR EXISTS (SELECT 1 FROM commercial.external_compensation_attestations a WHERE a.plan_change_id=c.id AND a.status IN ('proposed','approved'))")]);
    }

    /** @return array{int,int} */
    private function pagination(Request $request): array
    {
        $limit = filter_var($request->query->get('limit', '25'), FILTER_VALIDATE_INT);
        $offset = filter_var($request->query->get('offset', '0'), FILTER_VALIDATE_INT);
        if ($limit === false || $offset === false || $limit < 1 || $limit > 100 || $offset < 0) throw new \InvalidArgumentException('Invalid pagination.');
        return [$limit, $offset];
    }

    /** @param array<string,mixed> $data */
    private function privateResponse(array $data, int $status = 200): JsonResponse
    {
        return new JsonResponse($data, $status, ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function actor(): ControlUserPrincipal
    {
        $user = $this->getUser();
        if (!$user instanceof ControlUserPrincipal) throw $this->createAccessDeniedException();
        return $user;
    }
}
