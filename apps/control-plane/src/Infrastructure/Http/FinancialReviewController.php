<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Payment\Application\ReconcilePayments;
use ControlPlane\Refund\Application\ReviewRefund;
use ControlPlane\Refund\Application\SubmitRefund;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control/finance', name: 'control_finance_')]
final class FinancialReviewController extends AbstractController
{
    public function __construct(
        private readonly ReviewRefund $refunds,
        private readonly ReconcilePayments $payments,
        private readonly AuthSecurityService $security,
        private readonly SubmitRefund $submission,
    ) {
    }

    #[Route('/refund-requests/{refundId}/approve', name: 'refund_approve', methods: ['POST'])]
    public function approve(string $refundId, Request $request): JsonResponse
    {
        return $this->review($refundId, $request, true);
    }

    #[Route('/refund-requests/{refundId}/reject', name: 'refund_reject', methods: ['POST'])]
    public function reject(string $refundId, Request $request): JsonResponse
    {
        return $this->review($refundId, $request, false);
    }

    #[Route('/refund-requests/{refundId}/reconcile', name: 'refund_reconcile', methods: ['POST'])]
    public function reconcileRefund(string $refundId, Request $request): JsonResponse
    {
        $actor = $this->actorId();
        $body = ApiRequest::json($request);
        if (array_keys($body) !== ['providerRefundId']) {
            throw new \InvalidArgumentException('Only the provider refund reference is accepted.');
        }
        $data = $this->submission->review($actor, $refundId, ApiRequest::string($body, 'providerRefundId'), ApiRequest::correlationId($request));
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/payment-reconciliations/{attemptId}/reconcile', name: 'payment_reconcile', methods: ['POST'])]
    public function reconcile(string $attemptId, Request $request): JsonResponse
    {
        $actor = $this->actorId();
        $body = ApiRequest::json($request);
        if (array_keys($body) !== ['providerPaymentId']) {
            throw new \InvalidArgumentException('Only the provider payment reference is accepted.');
        }
        $data = $this->payments->review($actor, $attemptId, ApiRequest::string($body, 'providerPaymentId'), ApiRequest::correlationId($request));
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/refund-requests/{refundId}/close-missing', name: 'refund_close_missing', methods: ['POST'])]
    public function closeMissingRefund(string $refundId, Request $request): JsonResponse
    {
        $actor = $this->actorId();
        if ($request->getContent() !== '') {
            ApiRequest::emptyObject($request);
        }
        $data = $this->submission->closeMissing($actor, $refundId, ApiRequest::correlationId($request));
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/refund-requests/{refundId}/resolve-late', name: 'refund_resolve_late', methods: ['POST'])]
    public function resolveLateRefund(string $refundId, Request $request): JsonResponse
    {
        $actor = $this->actorId();
        if ($request->getContent() !== '') {
            ApiRequest::emptyObject($request);
        }
        $data = $this->submission->resolveLate($actor, $refundId, ApiRequest::correlationId($request));
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/payment-reconciliations/{attemptId}/close-missing', name: 'payment_close_missing', methods: ['POST'])]
    public function closeMissing(string $attemptId, Request $request): JsonResponse
    {
        $actor = $this->actorId();
        if ($request->getContent() !== '') {
            ApiRequest::emptyObject($request);
        }
        $data = $this->payments->closeMissing($actor, $attemptId, ApiRequest::correlationId($request));
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    private function review(string $refundId, Request $request, bool $approve): JsonResponse
    {
        $actor = $this->actorId();
        $reason = null;
        if ($request->getContent() !== '') {
            $body = ApiRequest::json($request, allowEmptyObject: true);
            if ($body !== []) {
                if ($approve || array_keys($body) !== ['customerReason']) {
                    throw new \InvalidArgumentException('Only the customer rejection reason may be supplied on rejection.');
                }
                $reason = ApiRequest::string($body, 'customerReason');
            }
        }
        $data = $this->refunds->decide($actor, $refundId, $approve, ApiRequest::correlationId($request), $reason);
        return new JsonResponse($data, headers: ['Cache-Control' => 'no-store']);
    }

    private function actorId(): string
    {
        $actor = $this->getUser();
        if (!$actor instanceof ControlUserPrincipal) throw $this->createAccessDeniedException();
        $this->security->requireSensitiveMfa($actor);
        return $actor->id();
    }
}
