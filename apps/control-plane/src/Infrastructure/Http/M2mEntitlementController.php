<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Entitlement\Application\DeploymentEntitlementIssuer;
use ControlPlane\M2m\DeploymentCredentialService;
use ControlPlane\M2m\DeploymentScopePolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

final readonly class M2mEntitlementController
{
    public function __construct(private DeploymentCredentialService $credentials,
        private DeploymentScopePolicy $scopes, private DeploymentEntitlementIssuer $issuer) {}

    #[Route('/api/m2m/entitlements/latest', name: 'm2m_entitlements_latest', methods: ['GET'])]
    public function latest(Request $request): JsonResponse
    {
        $identity = $this->credentials->authenticate((string) $request->headers->get('Authorization', ''),
            $request->getClientIp() ?? 'unknown');
        if ($identity === null) {
            return ApiErrorResponse::create($request, Response::HTTP_UNAUTHORIZED, 'authentication_required', 'service_credential_required');
        }
        try {
            $this->scopes->requireScope($identity, 'entitlements.read');
        } catch (\DomainException) {
            return ApiErrorResponse::create($request, Response::HTTP_FORBIDDEN, 'scope_denied');
        }
        try {
            $issued = $this->issuer->ensureLatest($identity->deploymentId);
        } catch (\DomainException) {
            return ApiErrorResponse::create($request, Response::HTTP_CONFLICT, 'entitlements_unavailable');
        }
        $response = new JsonResponse(['documentBase64' => $issued['documentBase64'],
            'signatureBase64' => $issued['signatureBase64'], 'keyId' => $issued['keyId']]);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
