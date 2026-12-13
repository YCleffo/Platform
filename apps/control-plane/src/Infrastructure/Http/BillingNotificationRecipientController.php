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

#[Route('/api/control/accounts/{accountId}', name: 'billing_recipient_')]
final class BillingNotificationRecipientController extends AbstractController
{
    public function __construct(
        private readonly BillingNotificationRecipient $recipient,
        private readonly AuthSecurityService $auth,
    ) {}

    #[Route('/billing-recipients', name: 'list', methods: ['GET'])]
    public function list(Request $request, string $accountId): JsonResponse
    {
        $offset = $request->query->getString('offset', '0');
        if (preg_match('/\A(?:0|[1-9][0-9]{0,8})\z/D', $offset) !== 1) {
            throw new \InvalidArgumentException();
        }
        return new JsonResponse($this->recipient->forOwner($this->owner(), $accountId, (int) $offset),
            headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/deployments/{deploymentId}/billing-recipient', name: 'grant', methods: ['PUT'])]
    public function grant(Request $request, string $accountId, string $deploymentId): JsonResponse
    {
        $owner = $this->owner();
        $data = ApiRequest::json($request);
        $id = $this->recipient->grant($owner, $accountId, $deploymentId,
            ApiRequest::string($data, 'organization_id'), ApiRequest::string($data, 'account_id'),
            array_key_exists('installation_id', $data) ? ApiRequest::string($data, 'installation_id') : null);
        return new JsonResponse(['binding_id' => $id], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/deployments/{deploymentId}/billing-recipient/{bindingId}', name: 'revoke', methods: ['DELETE'])]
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
