<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\ConfirmSecurityPassword;
use App\Core\Auth\Application\LoginRateLimitedException;
use App\Core\Auth\Application\PasswordChangeRejectedException;
use App\Core\Auth\Application\RecentAuthenticationRequiredException;
use App\Core\Client\Domain\ClientContext;
use App\Core\Security\Application\RateLimiterUnavailableException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;

final readonly class OwnSecurityConfirmationAction
{
    public function __invoke(
        ServerRequestInterface $request,
        ConfirmSecurityPassword $confirmation,
        ResponseFactory $responses,
    ): ResponseInterface {
        $identity = AuthenticatedIdentity::fromRequest($request);
        try {
            if ($request->getMethod() === 'GET') {
                return $responses->success($confirmation->status($identity->accountId, $identity->sessionId));
            }
            $body = $request->getParsedBody();
            $password = is_array($body) && count($body) === 1 ? ($body['password'] ?? null) : null;
            if (!is_string($password) || $password === '' || strlen($password) > 4096) {
                return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
            return $responses->success($confirmation->confirm(
                $identity->accountId,
                $identity->sessionId,
                $password,
                ClientContext::fromRequest($request),
            ));
        } catch (RecentAuthenticationRequiredException) {
            return $responses->error(ApiMessage::AUTH_RECENT_REQUIRED, httpCode: Status::FORBIDDEN);
        } catch (PasswordChangeRejectedException) {
            return $responses->error(ApiMessage::AUTH_INVALID_CREDENTIALS, httpCode: Status::UNPROCESSABLE_ENTITY);
        } catch (LoginRateLimitedException) {
            return $responses->error(ApiMessage::AUTH_RATE_LIMITED, httpCode: Status::TOO_MANY_REQUESTS);
        } catch (RateLimiterUnavailableException) {
            return $responses->error(ApiMessage::AUTH_LOGIN_UNAVAILABLE, httpCode: Status::SERVICE_UNAVAILABLE);
        }
    }
}
