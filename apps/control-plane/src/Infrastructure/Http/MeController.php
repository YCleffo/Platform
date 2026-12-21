<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Identity\Application\CurrentUser;
use ControlPlane\Identity\Application\OperatorAccess;
use ControlPlane\Identity\Application\WorkspaceLogin;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\Cookie;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\Routing\Attribute\Route;

final class MeController extends AbstractController
{
    public function __construct(private readonly CurrentUser $currentUser)
    {
    }

    #[Route('/api/control/me', name: 'control_me', methods: ['GET'])]
    public function me(OperatorAccess $access): JsonResponse
    {
        $id = $this->user()->id();
        $profile = $this->currentUser->profile($id);
        $profile['operator_access'] = in_array(true, $access->permissions($id), true);
        return new JsonResponse($profile, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/api/control/me/operator-access', name: 'control_operator_access', methods: ['POST'])]
    public function operatorAccess(Request $request, AuthService $auth, OperatorAccess $access): JsonResponse
    {
        $this->requireBrowserAction($request);
        return new JsonResponse([
            'access_token' => $auth->issueOperatorAccess($this->user(), $access),
        ], headers: ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
    }

    private function requireBrowserAction(Request $request): void
    {
        if (!BrowserSession::accepts($request) || $request->headers->has('Authorization')) {
            throw $this->createAccessDeniedException();
        }
        ApiRequest::emptyObject($request);
    }

    #[Route('/api/control/me/workspace-login', name: 'control_workspace_login', methods: ['POST'])]
    public function startWorkspaceLogin(Request $request, WorkspaceLogin $login): JsonResponse
    {
        $this->requireBrowserAction($request);
        $tab = (string) $request->headers->get('X-Platform-Browser-Tab');
        $code = $login->issue($this->user(), $tab);
        $response = new JsonResponse(['status' => 'issued'], headers: ['Cache-Control' => 'no-store']);
        $response->headers->setCookie(Cookie::create(
            '__Secure-platform-workspace-' . $tab, $code, time() + WorkspaceLogin::TTL_SECONDS,
            '/api/auth/workspace-login', secure: true, httpOnly: true, sameSite: Cookie::SAMESITE_STRICT,
        ));

        return $response;
    }

    #[Route('/api/control/me/workspace-login/native', name: 'control_workspace_login_native', methods: ['POST'])]
    public function startNativeWorkspaceLogin(Request $request, WorkspaceLogin $login): JsonResponse
    {
        if (ApiRequest::bearer($request) === '' || $request->cookies->count() !== 0
            || $request->headers->has('Cookie') || $request->headers->has('X-Platform-Browser-Tab')
            || $request->headers->has(BrowserSession::USER_CONTEXT_HEADER) || $request->headers->has(BrowserSession::TRANSPORT_HEADER)) {
            throw $this->createAccessDeniedException();
        }
        $body = ApiRequest::json($request);
        if (count($body) !== 1) {
            throw new \InvalidArgumentException('Only a request_id is accepted.');
        }
        $user = $this->user();
        $code = $login->issue($user, ApiRequest::string($body, 'request_id'), native: true);

        return new JsonResponse([
            'code' => $code,
            'user_id' => $user->id(),
            'expires_in' => WorkspaceLogin::TTL_SECONDS,
        ], headers: ['Cache-Control' => 'no-store', 'Pragma' => 'no-cache']);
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
