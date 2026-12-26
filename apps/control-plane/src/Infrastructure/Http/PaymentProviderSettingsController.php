<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Payment\Application\PaymentProviderSettings;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control/operator/payment-providers', name: 'control_operator_payment_providers_')]
final class PaymentProviderSettingsController extends AbstractController
{
    public function __construct(private readonly PaymentProviderSettings $settings)
    {
    }

    #[Route('', name: 'list', methods: ['GET'])]
    public function list(): JsonResponse
    {
        return new JsonResponse(['items' => $this->settings->list($this->actor())], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/{provider}', name: 'update', methods: ['PUT'])]
    public function update(string $provider, Request $request): JsonResponse
    {
        $key = $request->headers->get('Idempotency-Key');
        if (!is_string($key) || strlen($request->getContent()) > 8192) {
            throw new \InvalidArgumentException('Invalid integration configuration request.');
        }
        return new JsonResponse($this->settings->update($this->actor(), $provider, ApiRequest::json($request), $key, ApiRequest::correlationId($request)), 200, ['Cache-Control' => 'no-store']);
    }

    private function actor(): ControlUserPrincipal
    {
        $actor = $this->getUser();
        return $actor instanceof ControlUserPrincipal ? $actor : throw $this->createAccessDeniedException();
    }
}
