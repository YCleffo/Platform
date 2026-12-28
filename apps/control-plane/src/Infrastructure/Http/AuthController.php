<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Http;

use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Identity\Application\PasskeyService;
use ControlPlane\Identity\Application\WorkspaceLogin;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use Symfony\Bundle\FrameworkBundle\Controller\AbstractController;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\HttpKernel\Exception\AccessDeniedHttpException;
use Symfony\Component\Routing\Attribute\Route;

#[Route('/api/control/auth', name: 'control_auth_')]
final class AuthController extends AbstractController
{
    public function __construct(private readonly AuthService $auth, private readonly AuthSecurityService $security)
    {
    }

    #[Route('/workspace-login/v1/exchange', name: 'workspace_exchange', methods: ['POST'])]
    public function exchangeWorkspaceLogin(Request $request, WorkspaceLogin $login): JsonResponse
    {
        $body = ApiRequest::json($request);
        if (count($body) === 2 && isset($body['tab'])) {
            $identity = $login->redeem(ApiRequest::string($body, 'tab'), ApiRequest::string($body, 'code'));
        } elseif (count($body) === 3 && isset($body['requestId'], $body['platformUserId'])) {
            $identity = $login->redeem(
                ApiRequest::string($body, 'requestId'),
                ApiRequest::string($body, 'code'),
                ApiRequest::string($body, 'platformUserId'),
            );
        } else {
            throw new \InvalidArgumentException('A workspace login code and its binding are required.');
        }
        if ($identity === null) {
            return new JsonResponse(['error' => ['code' => 'invalid_grant', 'message' => 'Workspace login proof is invalid.']], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        return new JsonResponse($identity, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/workspace-login/v1/status', name: 'workspace_status', methods: ['POST'])]
    public function workspaceSessionStatus(Request $request, WorkspaceLogin $login): JsonResponse
    {
        $body = ApiRequest::json($request);
        if (count($body) !== 1) {
            throw new \InvalidArgumentException('A workspace session reference is required.');
        }
        $subject = $login->activeSubject(ApiRequest::string($body, 'reference'));
        if ($subject === null) {
            return new JsonResponse(['error' => ['code' => 'session_inactive', 'message' => 'Workspace session is inactive.']], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
        }
        return new JsonResponse(['subject' => $subject], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/register', name: 'register', methods: ['POST'])]
    public function register(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $locale = ApiRequest::nullableString($data, 'locale') ?? $request->getPreferredLanguage(['en', 'ru']) ?? 'en';
        try {
            $result = $this->auth->register(ApiRequest::string($data, 'email'), ApiRequest::string($data, 'password'), $this->ip($request), ApiRequest::correlationId($request), $locale);
            $reference = $result['user_id'];
        } catch (AuthFailure $failure) {
            // Keep the public response shape without exposing an existing account identifier.
            $reference = $failure->errorCode === 'email_unavailable' ? $failure->reference : null;
            if ($reference === null) {
                throw $failure;
            }
        }

        return new JsonResponse(['status' => 'verification_required', 'user_id' => $reference], Response::HTTP_ACCEPTED);
    }

    #[Route('/verification/resend', name: 'verification_resend', methods: ['POST'])]
    public function resend(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $locale = ApiRequest::nullableString($data, 'locale') ?? $request->getPreferredLanguage(['en', 'ru']) ?? 'en';
        $this->auth->resendVerification(ApiRequest::string($data, 'email'), $this->ip($request), ApiRequest::correlationId($request), $locale);

        return new JsonResponse(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }

    #[Route('/verify', name: 'verify', methods: ['POST'])]
    public function verify(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $this->auth->verifyEmail(ApiRequest::string($data, 'token'), ApiRequest::string($data, 'password'), ApiRequest::correlationId($request));

        return new JsonResponse(['status' => 'verified']);
    }

    #[Route('/login', name: 'login', methods: ['POST'])]
    #[Route('/browser/login', name: 'browser_login', methods: ['POST'])]
    public function login(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $browser = $this->useBrowserSession($request);
        $tokens = $this->security->login(ApiRequest::string($data, 'email'), ApiRequest::string($data, 'password'), $this->ip($request), (string) $request->headers->get('User-Agent', ''), ApiRequest::correlationId($request), $browser);

        return $browser ? BrowserSession::started($tokens) : new JsonResponse($tokens, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/passkeys', name: 'passkeys', methods: ['GET'])]
    public function passkeys(PasskeyService $keys): JsonResponse
    {
        return new JsonResponse(['items' => $keys->list($this->user())], headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/passkeys/registration/start', name: 'passkey_registration_start', methods: ['POST'])]
    #[Route('/passkeys/authentication/start', name: 'passkey_authentication_start', methods: ['POST'])]
    #[Route('/browser/passkeys/authentication/start', name: 'browser_passkey_authentication_start', methods: ['POST'])]
    public function passkeyStart(Request $request, PasskeyService $keys): JsonResponse
    {
        ApiRequest::emptyObject($request);
        $browser = $this->useBrowserSession($request);
        $registration = $request->attributes->get('_route') === 'control_auth_passkey_registration_start';
        $options = $keys->start(
            $registration ? $this->user() : null, $request->headers->get('Origin'),
            $this->ip($request), (string) $request->headers->get('User-Agent'), $browser,
        );
        return JsonResponse::fromJsonString($options, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/passkeys/registration/complete', name: 'passkey_registration_complete', methods: ['POST'])]
    #[Route('/passkeys/authentication/complete', name: 'passkey_authentication_complete', methods: ['POST'])]
    #[Route('/browser/passkeys/authentication/complete', name: 'browser_passkey_authentication_complete', methods: ['POST'])]
    public function passkeyComplete(Request $request, PasskeyService $keys): JsonResponse
    {
        $browser = $this->useBrowserSession($request);
        if (strlen($request->getContent()) > 35000) {
            throw new \InvalidArgumentException('Credential request is too large.');
        }
        $credential = ApiRequest::optionalObject($request, 'credential');
        $origin = $request->headers->get('Origin');
        $agent = (string) $request->headers->get('User-Agent');
        $correlation = ApiRequest::correlationId($request);
        if ($request->attributes->get('_route') === 'control_auth_passkey_registration_complete') {
            $record = $keys->register($this->user(), $origin, $agent, $credential, ApiRequest::nullableString(ApiRequest::json($request), 'label'), $correlation);
            return new JsonResponse($record, Response::HTTP_CREATED, ['Cache-Control' => 'no-store']);
        }
        $tokens = $keys->login($origin, $this->ip($request), $agent, $credential, $correlation, $browser);
        return $browser ? BrowserSession::started($tokens) : new JsonResponse($tokens, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/passkeys/{passkeyId}', name: 'passkey_rename', methods: ['PATCH'])]
    public function renamePasskey(string $passkeyId, Request $request, PasskeyService $keys): JsonResponse
    {
        $body = ApiRequest::json($request);
        if (!array_key_exists('label', $body)) {
            throw new \InvalidArgumentException('The credential label is required.');
        }
        $row = $keys->rename($this->user(), $passkeyId, ApiRequest::nullableString($body, 'label'), ApiRequest::correlationId($request));
        return new JsonResponse($row, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/passkeys/{passkeyId}', name: 'passkey_revoke', methods: ['DELETE'])]
    public function revokePasskey(string $passkeyId, Request $request, PasskeyService $keys): Response
    {
        $keys->revoke($this->user(), $passkeyId, ApiRequest::correlationId($request));
        return new Response(status: Response::HTTP_NO_CONTENT);
    }

    #[Route('/refresh', name: 'refresh', methods: ['POST'])]
    public function refresh(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $tokens = $this->auth->refresh(ApiRequest::string($data, 'refresh_token'), $this->ip($request), (string) $request->headers->get('User-Agent', ''), ApiRequest::correlationId($request));

        return new JsonResponse($tokens, headers: ['Cache-Control' => 'no-store']);
    }

    #[Route('/logout', name: 'logout', methods: ['POST'])]
    #[Route('/browser/logout', name: 'browser_logout', methods: ['POST'])]
    public function logout(Request $request): Response
    {
        $browser = $this->useBrowserSession($request);
        $credential = $browser ? BrowserSession::credential($request) : ApiRequest::bearer($request);
        $expectedUser = $browser ? $request->headers->get(BrowserSession::USER_CONTEXT_HEADER) : null;
        if ($expectedUser !== null && $expectedUser !== '' && $credential !== '') {
            try {
                $principal = $this->auth->authenticateAccessToken($credential, true);
                if ($principal->id() !== $expectedUser) {
                    return new JsonResponse(['error' => ['code' => 'authentication_required', 'message' => 'The browser session has changed.']], Response::HTTP_UNAUTHORIZED, ['Cache-Control' => 'no-store']);
                }
            } catch (AuthFailure) {
                // An already invalid session can still be cleared from the browser.
            }
        }
        $revoked = $this->auth->logout($credential, ApiRequest::correlationId($request), $browser);
        if (!$browser && !$revoked) {
            throw new AuthFailure('invalid_access_token');
        }
        $response = new Response(status: Response::HTTP_NO_CONTENT);
        if ($browser) {
            BrowserSession::clear($response);
        }

        return $response;
    }

    #[Route('/password/reset/request', name: 'password_reset_request', methods: ['POST'])]
    public function passwordResetRequest(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $locale = ApiRequest::nullableString($data, 'locale') ?? $request->getPreferredLanguage(['en', 'ru']) ?? 'en';
        $this->security->requestPasswordReset(ApiRequest::string($data, 'email'), $this->ip($request), ApiRequest::correlationId($request), $locale);
        return new JsonResponse(['status' => 'accepted'], Response::HTTP_ACCEPTED);
    }

    #[Route('/password/reset/confirm', name: 'password_reset_confirm', methods: ['POST'])]
    public function passwordResetConfirm(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $this->security->confirmPasswordReset(ApiRequest::string($data, 'token'), ApiRequest::string($data, 'password'), ApiRequest::correlationId($request));
        return new JsonResponse(['status' => 'password_changed']);
    }

    #[Route('/password/change', name: 'password_change', methods: ['POST'])]
    public function passwordChange(Request $request): JsonResponse
    { $data=ApiRequest::json($request); $this->security->changePassword($this->user(), ApiRequest::string($data,'current_password'), ApiRequest::string($data,'password'), ApiRequest::correlationId($request)); return new JsonResponse(['status'=>'password_changed']); }

    #[Route('/reauthenticate', name: 'reauthenticate', methods: ['POST'])]
    public function reauthenticate(Request $request): JsonResponse
    { $data=ApiRequest::json($request); $this->security->reauthenticate($this->user(),ApiRequest::string($data,'password'),ApiRequest::nullableString($data,'code'),ApiRequest::nullableString($data,'recovery_code'),ApiRequest::correlationId($request)); return new JsonResponse(['status'=>'reauthenticated']); }

    #[Route('/mfa/login/verify', name: 'mfa_login_verify', methods: ['POST'])]
    #[Route('/browser/mfa/login/verify', name: 'browser_mfa_login_verify', methods: ['POST'])]
    public function verifyMfaLogin(Request $request): JsonResponse
    {
        $data = ApiRequest::json($request);
        $browser = $this->useBrowserSession($request);
        $challenge = $browser ? BrowserSession::mfaChallenge($request) : ApiRequest::string($data, 'challenge_token');
        $result = $this->security->verifyMfaLogin($challenge, ApiRequest::nullableString($data, 'code'), ApiRequest::nullableString($data, 'recovery_code'), $this->ip($request), (string) $request->headers->get('User-Agent', ''), ApiRequest::correlationId($request), $browser);

        return $browser ? BrowserSession::started($result) : new JsonResponse($result, headers: ['Cache-Control' => 'no-store']);
    }

    private function useBrowserSession(Request $request): bool
    {
        $route = $request->attributes->get('_route');
        $browser = is_string($route) && str_starts_with($route, 'control_auth_browser_');
        if ($browser && !BrowserSession::accepts($request)) {
            throw new AccessDeniedHttpException();
        }

        return $browser;
    }

    #[Route('/mfa/status', name: 'mfa_status', methods: ['GET'])]
    public function mfaStatus(): JsonResponse { return new JsonResponse($this->security->mfaStatus($this->user())); }

    #[Route('/mfa/totp/setup', name: 'mfa_totp_setup', methods: ['POST'])]
    public function totpSetup(Request $request): JsonResponse
    { ApiRequest::emptyObject($request); return new JsonResponse($this->security->beginTotpSetup($this->user(), ApiRequest::correlationId($request)), Response::HTTP_CREATED); }

    #[Route('/mfa/totp/confirm', name: 'mfa_totp_confirm', methods: ['POST'])]
    public function totpConfirm(Request $request): JsonResponse
    { $data=ApiRequest::json($request); return new JsonResponse(['recovery_codes' => $this->security->confirmTotpSetup($this->user(), ApiRequest::string($data,'factor_id'), ApiRequest::string($data,'code'), ApiRequest::correlationId($request))]); }

    #[Route('/mfa/recovery-codes/regenerate', name: 'mfa_recovery_regenerate', methods: ['POST'])]
    public function recoveryRegenerate(Request $request): JsonResponse
    { ApiRequest::emptyObject($request); return new JsonResponse(['recovery_codes'=>$this->security->regenerateRecoveryCodes($this->user(),ApiRequest::correlationId($request))]); }

    #[Route('/mfa/disable', name: 'mfa_disable', methods: ['POST'])]
    public function mfaDisable(Request $request): Response
    { ApiRequest::emptyObject($request); $this->security->disableMfa($this->user(),ApiRequest::correlationId($request)); return new Response(status:Response::HTTP_NO_CONTENT); }

    #[Route('/sessions', name: 'sessions', methods: ['GET'])]
    public function sessions(): JsonResponse { return new JsonResponse(['items' => $this->security->sessions($this->user())]); }

    #[Route('/sessions/{sessionId}', name: 'session_revoke', methods: ['DELETE'])]
    public function revokeSession(string $sessionId, Request $request): Response
    { $this->security->revokeSession($this->user(), $sessionId, ApiRequest::correlationId($request)); return new Response(status: Response::HTTP_NO_CONTENT); }

    #[Route('/sessions/revoke-others', name: 'sessions_revoke_others', methods: ['POST'])]
    public function revokeOtherSessions(Request $request): Response
    { ApiRequest::emptyObject($request); $this->security->revokeOtherSessions($this->user(), ApiRequest::correlationId($request)); return new Response(status: Response::HTTP_NO_CONTENT); }

    private function ip(Request $request): string
    {
        return $request->getClientIp() ?? 'unknown';
    }

    private function user(): ControlUserPrincipal
    {
        $user = $this->getUser();
        if (!$user instanceof ControlUserPrincipal) { throw $this->createAccessDeniedException(); }
        return $user;
    }
}
