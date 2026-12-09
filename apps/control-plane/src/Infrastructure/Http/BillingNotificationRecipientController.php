<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Billing\Application\BillingNotificationRecipient;
use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control/accounts/{accountId}/deployments/{deploymentId}/billing-recipient', name: 'billing_recipient_')]
final class BillingNotificationRecipientController extends AbstractController
{
    public function __construct(
        private readonly BillingNotificationRecipient $recipient,
        private readonly AuthSecurityService $auth,
    ) {}

    #[Route('', name: 'grant', methods: ['PUT'])]
    public function grant(Request $request, string $accountId, string $deploymentId): JsonResponse
    {
        $owner = $this->owner();
        $data = ApiRequest::json($request);
        $id = $this->recipient->grant($owner, $accountId, $deploymentId,
            ApiRequest::string($data, 'organization_id'), ApiRequest::string($data, 'account_id'));
        return new JsonResponse(['binding_id' => $id], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/{bindingId}', name: 'revoke', methods: ['DELETE'])]
    public function revoke(string $accountId, string $deploymentId, string $bindingId): Response
    {
        $this->recipient->revokeOwner($this->owner(), $accountId, $deploymentId, $bindingId);
        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    private function owner(): string
    {
        $principal = $this->getUser();
        if (!$principal instanceof ControlUserPrincipal) {
            throw $this->createAccessDeniedException();
        }
        $this->auth->requireSensitiveMfa($principal);
        return $principal->id();
    }
}
