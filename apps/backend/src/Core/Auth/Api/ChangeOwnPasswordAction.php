<?php

declare(strict_types=1);

namespace App\Core\Auth\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\ChangePassword;
use App\Core\Auth\Application\PasswordChangeRejectedException;
use App\Core\Auth\Application\RecentAuthenticationRequiredException;
use App\Core\Client\Domain\ClientContext;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;

final readonly class ChangeOwnPasswordAction
{
    public function __invoke(ServerRequestInterface $request, ChangePassword $passwords, ResponseFactory $responses): ResponseInterface
    {
        $body = $request->getParsedBody();
        if (!is_array($body) || array_diff(array_keys($body), ['currentPassword', 'newPassword']) !== []) {
            return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        $newPassword = $body['newPassword'] ?? null;
        if (!is_string($newPassword)) {
            return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        $currentPassword = null;
        if (array_key_exists('currentPassword', $body)) {
            if (!is_string($body['currentPassword'])) {
                return $responses->error(ApiMessage::VALIDATION_INVALID, httpCode: Status::UNPROCESSABLE_ENTITY);
            }
            $currentPassword = $body['currentPassword'];
        }
        $identity = AuthenticatedIdentity::fromRequest($request);
        try {
            $passwords->authenticated(
                $identity->accountId,
                $identity->sessionId,
                $currentPassword,
                $newPassword,
                ClientContext::fromRequest($request),
            );
        } catch (RecentAuthenticationRequiredException) {
            return $responses->error(ApiMessage::AUTH_RECENT_REQUIRED, httpCode: Status::FORBIDDEN);
        } catch (PasswordChangeRejectedException) {
            return $responses->error(ApiMessage::AUTH_INVALID_CREDENTIALS, httpCode: Status::UNPROCESSABLE_ENTITY);
        }
        return $responses->success(['status' => 'password_changed']);
    }
}
