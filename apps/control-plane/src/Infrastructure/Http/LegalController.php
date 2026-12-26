<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Legal\LegalPublications;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control/legal', name: 'control_legal_')]
final readonly class LegalController
{
    public function __construct(private LegalPublications $publications)
    {
    }

    #[Route('', name: 'current', methods: ['GET'])]
    public function current(): JsonResponse
    {
        return new JsonResponse(['items' => $this->publications->current()], 200, ['Cache-Control' => 'no-store']);
    }

    #[Route('/{id}', name: 'publication', methods: ['GET'])]
    public function publication(string $id, Request $request): JsonResponse
    {
        return new JsonResponse($this->publications->get($id, $request->query->getString('locale', 'ru')));
    }
}
