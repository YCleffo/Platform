<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Application\CurrentUser;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class MeController extends AbstractController
{
    public function __construct(private readonly CurrentUser $currentUser)
    {
    }

    #[Route('/api/control/me', name: 'control_me', methods: ['GET'])]
    public function me(): JsonResponse
    {
        return new JsonResponse($this->currentUser->profile($this->user()->id()), headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/control/me/interface-preferences', name: 'control_interface_preferences', methods: ['GET'])]
    public function interfacePreferences(): JsonResponse
    {
        return new JsonResponse(['preferences' => $this->currentUser->interfacePreferences($this->user()->id())], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/control/me/interface-preferences', name: 'control_interface_preferences_save', methods: ['PUT'])]
    public function saveInterfacePreference(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        if (!array_key_exists('value', $data)) {
            throw new \InvalidArgumentException('Interface preference value is required.');
        }
        $preferences = $this->currentUser->saveInterfacePreference($this->user()->id(), ApiRequest::string($data, 'key'), $data['value']);
        return new JsonResponse(['preferences' => $preferences], headers: ['Cache-Control' => 'no-store']);
    }

    private function user(): ControlUserPrincipal
    {
        $user = $this->getUser();
        if (!$user instanceof ControlUserPrincipal) {
            throw $this->createAccessDeniedException();
        }

        return $user;
    }
}
