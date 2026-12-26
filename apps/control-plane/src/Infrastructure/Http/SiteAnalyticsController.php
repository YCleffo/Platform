<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Analytics\Site\SiteAnalyticsSettings;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control', name: 'control_site_analytics_')]
final class SiteAnalyticsController extends AbstractController
{
    public function __construct(private readonly SiteAnalyticsSettings $settings, private readonly DatabaseRateLimiter $limiter)
    {
    }

    #[Route('/operator/site-analytics', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['items' => $this->settings->list($this->actor())], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/operator/site-analytics/{provider}', name: 'update', methods: ['PUT'])]
    public function update(string $provider, Request $request): JsonResponse
    {
        $key = $request->headers->get('Idempotency-Key');
        if (!is_string($key) || strlen($request->getContent()) > 16384) {
            throw new \InvalidArgumentException('Invalid analytics settings request.');
        }
        return new JsonResponse($this->settings->update($this->actor(), $provider, ApiRequest::json($request), $key, ApiRequest::correlationId($request)), 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/operator/site-analytics/{provider}/report', name: 'report', methods: ['GET'])]
    public function report(string $provider, Request $request): JsonResponse
    {
        $actor = $this->actor();
        $this->limiter->consume('site_analytics.report', $actor->id(), 30, 60);
        return new JsonResponse($this->settings->report($actor, $provider, $request->query->getInt('days', 7)), 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/site-analytics', name: 'counters', methods: ['GET'])]
    public function publicCounters(): JsonResponse
    {
        return new JsonResponse(['items' => $this->settings->publicCounters()], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/site-analytics/consents', name: 'consent', methods: ['POST'])]
    public function consent(Request $request): JsonResponse
    {
        $this->limiter->consume('site_analytics.consent', $request->getClientIp() ?? 'unknown', 60, 60);
        if (strlen($request->getContent()) > 1024) {
            throw new \InvalidArgumentException('Invalid consent request.');
        }
        return new JsonResponse(['expires_at' => $this->settings->consent(ApiRequest::json($request))], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/site-analytics/consents', name: 'withdraw', methods: ['DELETE'])]
    public function withdraw(Request $request): Response
    {
        $data = ApiRequest::json($request);
        if (array_keys($data) !== ['id']) {
            throw new \InvalidArgumentException('Invalid withdrawal request.');
        }
        $this->settings->withdraw(ApiRequest::string($data, 'id'));
        return new Response(null, 204, ['Cache-Control' => 'no-store']);
    }

    private function actor(): ControlUserPrincipal
    {
        $actor = $this->getUser();
        return $actor instanceof ControlUserPrincipal ? $actor : throw $this->createAccessDeniedException();
    }
}
