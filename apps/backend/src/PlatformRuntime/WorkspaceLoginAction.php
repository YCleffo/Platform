<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Api\Shared\Uuid;
use App\Core\Account\Application\RegisterPersonalAccount;
use App\Core\Auth\Api\BrowserRefreshCookie;
use App\Core\Auth\Application\AuthRateLimitPolicy;
use App\Core\Auth\Application\ExternalAuthenticationException;
use App\Core\Auth\Application\ExternalSessionUnavailableException;
use App\Core\Auth\Application\InvalidCredentialsException;
use App\Core\Auth\Application\VerifiedExternalIdentityService;
use App\Core\Client\Domain\ClientContext;
use App\Core\Security\Application\IdentifierDigestService;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\RateLimiterUnavailableException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class WorkspaceLoginAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        ResponseFactory $responses,
        WorkspaceIdentityClient $issuer,
        VerifiedExternalIdentityService $identities,
        RegisterPersonalAccount $registration,
        RateLimiterInterface $limiter,
        IdentifierDigestService $digests,
        AuthRateLimitPolicy $policy,
    ): ResponseInterface {
        $native = $route->getArgument('channel') === 'native';
        $body = json_decode((string) $request->getBody());
        if ($native) {
            if ($request->hasHeader('Authorization') || $request->hasHeader('Cookie') || $request->getCookieParams() !== []
                || $request->hasHeader('X-Platform-Browser-Tab') || $request->hasHeader('X-Platform-Commercial-Session')
                || $request->hasHeader('X-Platform-Expected-Control-User')) {
                return $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNAUTHORIZED);
            }
            $fields = $body instanceof \stdClass ? get_object_vars($body) : [];
            $requestId = $fields['requestId'] ?? null;
            $expectedUser = $fields['platformUserId'] ?? null;
            $code = $fields['code'] ?? null;
            if (count($fields) !== 3 || !is_string($requestId) || !Uuid::isCanonicalV4($requestId)
                || !is_string($expectedUser) || !Uuid::isValid($expectedUser) || !is_string($code)) {
                return $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
        } else {
            if (!BrowserRefreshCookie::accepts($request)) {
                return $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNAUTHORIZED);
            }
            $requestId = $request->getHeaderLine('X-Platform-Browser-Tab');
            $expectedUser = $request->getHeaderLine('X-Platform-Expected-Control-User');
            $code = $request->getCookieParams()['__Secure-platform-workspace-' . $requestId] ?? null;
            if (!$body instanceof \stdClass || get_object_vars($body) !== []) {
                return $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
        }
        if ($expectedUser === '' || !is_string($code) || !preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $code)) {
            return $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNAUTHORIZED);
        }

        $context = ClientContext::fromRequest($request);
        try {
            // An untrusted grant occupies an IP slot until the issuer verifies it.
            // A whole classroom may share one address. Only trust the returned subject.
            $release = $limiter->reserve(
                'workspace:login',
                $digests->digest($context->ipAddress ?? 'unknown'),
                $policy->externalStartIpLimit,
                $policy->securityWindowSeconds,
            );
            if ($release === null) {
                return $responses->error(ApiMessage::AUTH_RATE_LIMITED, httpCode: Status::TOO_MANY_REQUESTS)
                    ->withHeader('Cache-Control', 'no-store');
            }
            try {
                [$verified, $reference] = $issuer->exchange($requestId, $code, $expectedUser, $native);
            } catch (ExternalSessionUnavailableException $error) {
                $release();
                throw $error;
            }
            $release();
            if (!$limiter->consume(
                'workspace:subject',
                $digests->digest($verified->externalUserId),
                $policy->externalStartIpLimit,
                $policy->securityWindowSeconds,
            )) {
                return $responses->error(ApiMessage::AUTH_RATE_LIMITED, httpCode: Status::TOO_MANY_REQUESTS)
                    ->withHeader('Cache-Control', 'no-store');
            }
            $result = $identities->signInOrRegister($verified, $context, $registration, $reference);
            $response = BrowserRefreshCookie::success($request, $responses, $result->toArray());
        } catch (ExternalAuthenticationException|InvalidCredentialsException) {
            $response = $responses->error(ApiMessage::AUTH_EXTERNAL_INVALID, httpCode: Status::UNAUTHORIZED);
        } catch (RateLimiterUnavailableException|ExternalSessionUnavailableException) {
            $response = $responses->error(ApiMessage::AUTH_LOGIN_UNAVAILABLE, httpCode: Status::SERVICE_UNAVAILABLE);
        }

        $response = $response->withHeader('Cache-Control', 'no-store');
        return $native ? $response : $response->withAddedHeader(
            'Set-Cookie',
            '__Secure-platform-workspace-' . $requestId . '=; Max-Age=0; Path=/api/auth/workspace-login; Secure; HttpOnly; SameSite=Strict',
        );
    }
}
