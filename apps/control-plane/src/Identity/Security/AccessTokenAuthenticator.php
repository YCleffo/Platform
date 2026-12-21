<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Security;

use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Infrastructure\Http\ApiRequest;
use ControlPlane\Infrastructure\Http\BrowserSession;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;
use Symfony\Component\Security\Core\Authentication\Token\TokenInterface;
use Symfony\Component\Security\Core\Exception\AuthenticationException;
use Symfony\Component\Security\Core\Exception\CustomUserMessageAuthenticationException;
use Symfony\Component\Security\Http\Authenticator\AbstractAuthenticator;
use Symfony\Component\Security\Http\Authenticator\Passport\Badge\UserBadge;
use Symfony\Component\Security\Http\Authenticator\Passport\Passport;
use Symfony\Component\Security\Http\Authenticator\Passport\SelfValidatingPassport;
use Symfony\Component\Security\Http\EntryPoint\AuthenticationEntryPointInterface;

final class AccessTokenAuthenticator extends AbstractAuthenticator implements AuthenticationEntryPointInterface
{
    public const AUTHENTICATED = 'commercial.authenticated';

    public function __construct(private AuthService $auth)
    {
    }

    public function supports(Request $request): bool
    {
        return ApiRequest::bearer($request) !== '' || $this->browserCredential($request) !== '';
    }

    public function authenticate(Request $request): Passport
    {
        $token = ApiRequest::bearer($request);
        $browser = $token === '';
        if ($browser) {
            $token = $this->browserCredential($request);
        }

        return new SelfValidatingPassport(new UserBadge($token, function () use ($token, $browser, $request): ControlUserPrincipal {
            $principal = $this->auth->authenticateAccessToken($token, $browser, $this->operatorEndpoint($request));
            if ($browser) {
                $expectedUser = $request->headers->get(BrowserSession::USER_CONTEXT_HEADER);
                $allowsUnboundCheck = $request->isMethod('GET') && $request->getPathInfo() === '/api/control/me';
                if ($expectedUser !== $principal->id() && !($expectedUser === null && $allowsUnboundCheck)) {
                    throw new CustomUserMessageAuthenticationException('The browser session has changed.');
                }
            }

            return $principal;
        }));
    }

    public function onAuthenticationSuccess(Request $request, TokenInterface $token, string $firewallName): ?Response
    {
        $request->attributes->set(self::AUTHENTICATED, true);

        return null;
    }

    private function operatorEndpoint(Request $request): bool
    {
        $path = $request->getPathInfo();
        return str_starts_with($path, '/api/control/operator/')
            || str_starts_with($path, '/api/control/privacy/operator/')
            || str_starts_with($path, '/api/control/finance/');
    }

    private function browserCredential(Request $request): string
    {
        if (!str_starts_with($request->getPathInfo(), '/api/control/')
            || str_starts_with($request->getPathInfo(), '/api/control/auth/browser/')
            || $this->operatorEndpoint($request)
        ) {
            return '';
        }

        return BrowserSession::credential($request);
    }

    public function onAuthenticationFailure(Request $request, AuthenticationException $exception): Response
    {
        return self::unauthorized();
    }

    public function start(Request $request, ?AuthenticationException $authException = null): Response
    {
        return self::unauthorized();
    }

    private static function unauthorized(): JsonResponse
    {
        return new JsonResponse(['error' => ['code' => 'authentication_required', 'message' => 'Authentication is required.']], Response::HTTP_UNAUTHORIZED);
    }
}
