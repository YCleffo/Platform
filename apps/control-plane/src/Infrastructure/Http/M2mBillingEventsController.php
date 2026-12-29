<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Billing\Application\BillingNotificationFeed;
use ControlPlane\Billing\Application\BillingNotificationRecipient;
use ControlPlane\M2m\DeploymentCredentialService;
use ControlPlane\M2m\DeploymentIdentity;
use ControlPlane\M2m\DeploymentScopePolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class M2mBillingEventsController
{
    public function __construct(
        private DeploymentCredentialService $credentials,
        private DeploymentScopePolicy $scopes,
        private BillingNotificationFeed $feed,
        private BillingNotificationRecipient $recipient,
    ) {}

    #[Route('/api/m2m/billing/events', name: 'm2m_billing_events', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $identity = $this->identity($request);
        if ($identity instanceof JsonResponse) {
            return $identity;
        }
        $afterRaw = (string) $request->query->get('after', '0');
        $limitRaw = (string) $request->query->get('limit', '100');
        if (preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $afterRaw) !== 1
            || preg_match('/\A(?:[1-9][0-9]{0,2})\z/D', $limitRaw) !== 1
            || (int) $limitRaw > 100) {
            return ApiErrorResponse::create($request, Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_cursor');
        }
        try {
            // Older consumers do not bind individual recipients and must never receive financial data.
            $page = $request->query->getString('recipient_contract') === '1'
                ? $this->feed->page($identity->deploymentId, (int) $afterRaw, (int) $limitRaw)
                : ['events' => [], 'next_cursor' => $afterRaw];
        } catch (\InvalidArgumentException) {
            return ApiErrorResponse::create($request, Response::HTTP_UNPROCESSABLE_ENTITY, 'invalid_cursor');
        }
        $response = new JsonResponse($page);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }

    #[Route('/api/m2m/billing/recipient', name: 'm2m_billing_recipient', methods: ['GET'])]
    public function recipient(Request $request): JsonResponse
    {
        $identity = $this->identity($request);
        return $identity instanceof JsonResponse ? $identity
            : new JsonResponse(['recipient' => $this->recipient->active($identity->deploymentId)], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/m2m/billing/recipient/status', name: 'm2m_billing_recipient_status', methods: ['POST'])]
    public function recipientStatus(Request $request): JsonResponse
    {
        $identity = $this->identity($request, true);
        if ($identity instanceof JsonResponse) {
            return $identity;
        }
        $data = ApiRequest::json($request);
        $recipient = $this->recipient->proposal($identity->deploymentId,
            ApiRequest::string($data, 'installation_id'), ApiRequest::string($data, 'organization_id'),
            ApiRequest::string($data, 'account_id'));
        return new JsonResponse(['proposal' => $recipient], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/m2m/billing/recipient/confirm', name: 'm2m_billing_recipient_confirm', methods: ['POST'])]
    public function confirm(Request $request): JsonResponse
    {
        return $this->changeRecipient($request, false);
    }

    #[Route('/api/m2m/billing/recipient/revoke', name: 'm2m_billing_recipient_revoke', methods: ['POST'])]
    public function revoke(Request $request): JsonResponse
    {
        return $this->changeRecipient($request, true);
    }

    private function changeRecipient(Request $request, bool $revoke): JsonResponse
    {
        $identity = $this->identity($request, true);
        if ($identity instanceof JsonResponse) {
            return $identity;
        }
        $data = ApiRequest::json($request);
        $args = [$identity->deploymentId, ApiRequest::string($data, 'installation_id'), ApiRequest::string($data, 'binding_id'),
            ApiRequest::string($data, 'organization_id'), ApiRequest::string($data, 'account_id')];
        $ok = $revoke ? $this->recipient->revokeLocal(...$args) : $this->recipient->confirm(...$args);
        if (!$ok) {
            return ApiErrorResponse::create($request, Response::HTTP_NOT_FOUND, 'billing_recipient_unavailable',
                headers: ['Cache-Control' => 'no-store']);
        }
        return new JsonResponse([($revoke ? 'revoked' : 'confirmed') => true], headers: ['Cache-Control' => 'no-store']);
    }

    private function identity(Request $request, bool $write = false): DeploymentIdentity|JsonResponse
    {
        $identity = $this->credentials->authenticate(
            (string) $request->headers->get('Authorization', ''),
            $request->getClientIp() ?? 'unknown',
        );
        if ($identity === null) {
            return ApiErrorResponse::create($request, Response::HTTP_UNAUTHORIZED, 'authentication_required', 'service_credential_required');
        }
        try {
            $this->scopes->requireScope($identity, 'entitlements.read');
            if ($write) {
                $this->scopes->requireScope($identity, 'usage.write');
            }
        } catch (\DomainException) {
            return ApiErrorResponse::create($request, Response::HTTP_FORBIDDEN, 'scope_denied');
        }
        return $identity;
    }
}
