<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Deployment\Application\ReportDeploymentStatus;
use ControlPlane\M2m\DeploymentCredentialService;
use ControlPlane\M2m\DeploymentScopePolicy;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final readonly class M2mDeploymentStatusController
{
    public function __construct(private DeploymentCredentialService $credentials,
        private DeploymentScopePolicy $scopes, private ReportDeploymentStatus $reporter) {}

    #[Route('/api/m2m/deployment/status', name: 'm2m_deployment_status', methods: ['POST'])]
    public function report(Request $request): JsonResponse
    {
        $identity = $this->credentials->authenticate((string) $request->headers->get('Authorization', ''),
            $request->getClientIp() ?? 'unknown');
        if ($identity === null) {
            return ApiErrorResponse::create($request, 401, 'authentication_required', 'service_credential_required');
        }
        if (!in_array('deployment.status.write', $identity->scopes, true)
            && !(in_array('entitlements.read', $identity->scopes, true)
                && in_array('usage.write', $identity->scopes, true))) {
            return ApiErrorResponse::create($request, 403, 'scope_denied');
        }
        if (strlen($request->getContent()) > 4096 || !str_starts_with($request->headers->get('Content-Type', ''), 'application/json')) {
            return ApiErrorResponse::create($request, 422, 'invalid_report');
        }
        try {
            $body = json_decode($request->getContent(), true, 8, JSON_THROW_ON_ERROR);
            if (!is_array($body)) { throw new \DomainException('Invalid report.'); }
            if (($body['status'] ?? null) === 'ready' && count($body) === 2
                && isset($body['entitlementSequence']) && is_int($body['entitlementSequence'])) {
                $status = $this->reporter->ready($identity, $body['entitlementSequence']);
            } elseif (($body['status'] ?? null) === 'failed' && count($body) === 2
                && isset($body['errorCode']) && is_string($body['errorCode'])) {
                try { $this->scopes->requireScope($identity, 'deployment.status.write'); }
                catch (\DomainException) { return ApiErrorResponse::create($request, 403, 'scope_denied'); }
                $this->reporter->failed($identity->deploymentId, $body['errorCode']);
                $status = 'failed';
            } else {
                throw new \DomainException('Invalid report.');
            }
            return new JsonResponse(['status' => $status]);
        } catch (\DomainException|\JsonException) {
            return ApiErrorResponse::create($request, 422, 'invalid_report');
        }
    }
}
