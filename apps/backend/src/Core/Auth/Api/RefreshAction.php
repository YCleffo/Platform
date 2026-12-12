<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\RefreshSession;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Client\Domain\ClientContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ResponseFactoryInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;

final readonly class RefreshAction
{
    public function __invoke(
        ServerRequestInterface $request,
        RefreshSession $refresh,
        ResponseFactory $responses,
        AuthenticationService $authentication,
        ResponseFactoryInterface $httpResponses,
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

        if ($data !== null) {
            return BrowserRefreshCookie::success($request, $responses, $data);
        }

        $optionalRestore = $cookieRequest && ($body['allowMissingSession'] ?? null) === true
            && BrowserRefreshCookie::accepts($request);
        $response = $optionalRestore
            ? $httpResponses->createResponse(Status::NO_CONTENT)
            : $responses
                ->error(ApiMessage::AUTH_REFRESH_INVALID, httpCode: Status::UNAUTHORIZED)
                ->withHeader('WWW-Authenticate', 'Bearer');

        return BrowserRefreshCookie::clear($request, $response);
    }
}
