<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\RefreshSession;
use App\Core\Auth\Application\ExternalSessionUnavailableException;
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
        ResponseFactoryInterface $httpResponses,
    ): ResponseInterface {
        $body = $request->getParsedBody();
        $cookieRequest = is_array($body) && ($body['browserSession'] ?? null) === true;
        $token = $cookieRequest
            ? BrowserRefreshCookie::read($request)
            : AuthInput::refreshToken($body);
        $context = ClientContext::fromRequest($request);
        try {
            $result = $token === null ? null : $refresh->execute($token, $context);
            $data = $result?->toArray();
            $identity = $result?->identity;
            if ($cookieRequest && $data !== null && $identity !== null) {
                $data['identity'] = MeAction::data($identity);
            }
        } catch (ExternalSessionUnavailableException) {
            return $responses->error(ApiMessage::AUTH_LOGIN_UNAVAILABLE, httpCode: Status::SERVICE_UNAVAILABLE);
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
