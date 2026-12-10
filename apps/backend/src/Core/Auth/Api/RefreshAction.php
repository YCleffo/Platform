<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\RefreshSession;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Client\Domain\ClientContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;

final readonly class RefreshAction
{
    public function __invoke(
        ServerRequestInterface $request,
        RefreshSession $refresh,
        ResponseFactory $responses,
        AuthenticationService $authentication,
    ): ResponseInterface {
        $body = $request->getParsedBody();
        $cookieRequest = is_array($body) && ($body['browserSession'] ?? null) === true;
        $token = $cookieRequest
            ? BrowserRefreshCookie::read($request)
            : AuthInput::refreshToken($body);
        $context = ClientContext::fromRequest($request);
        $result = $token === null ? null : $refresh->execute($token, $context);
        $data = $result?->toArray();
        if ($cookieRequest && $result !== null) {
            $identity = $authentication->authenticate($result->accessToken, $context);
            $data = $identity === null ? null : ['identity' => MeAction::data($identity)] + $result->toArray();
        }

        return $data === null
            ? BrowserRefreshCookie::clear(
                $request,
                $responses
                    ->error(ApiMessage::AUTH_REFRESH_INVALID, httpCode: Status::UNAUTHORIZED)
                    ->withHeader('WWW-Authenticate', 'Bearer'),
            )
            : BrowserRefreshCookie::success($request, $responses, $data);
    }
}
