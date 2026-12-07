<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Billing\Application\BillingNotificationFeed;
use ControlPlane\M2m\DeploymentCredentialService;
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
    ) {}

    #[Route('/api/m2m/billing/events', name: 'm2m_billing_events', methods: ['GET'])]
    public function list(Request $request): JsonResponse
    {
        $identity = $this->credentials->authenticate(
            (string) $request->headers->get('Authorization', ''),
            $request->getClientIp() ?? 'unknown',
        );
        if ($identity === null) {
            return new JsonResponse(['error' => ['code' => 'authentication_required']], Response::HTTP_UNAUTHORIZED);
        }
        try {
            $this->scopes->requireScope($identity, 'entitlements.read');
        } catch (\DomainException) {
            return new JsonResponse(['error' => ['code' => 'scope_denied']], Response::HTTP_FORBIDDEN);
        }
        $afterRaw = (string) $request->query->get('after', '0');
        $limitRaw = (string) $request->query->get('limit', '100');
        if (preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $afterRaw) !== 1
            || preg_match('/\A(?:[1-9][0-9]{0,2})\z/D', $limitRaw) !== 1
            || (int) $limitRaw > 100) {
            return new JsonResponse(['error' => ['code' => 'invalid_cursor']], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        try {
            $page = $this->feed->page($identity->deploymentId, (int) $afterRaw, (int) $limitRaw);
        } catch (\InvalidArgumentException) {
            return new JsonResponse(['error' => ['code' => 'invalid_cursor']], Response::HTTP_UNPROCESSABLE_ENTITY);
        }
        $response = new JsonResponse($page);
        $response->headers->set('Cache-Control', 'no-store');
        return $response;
    }
}
