<?php

declare(strict_types=1);

namespace App\Notifications\Api;

use App\Api\Shared\ApiMessage;
use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\RateLimiterUnavailableException;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\NotificationsAvailability;
use App\Notifications\Application\NotificationAccess;
use App\Shared\Application\HttpError;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Router\CurrentRoute;

final readonly class NotificationsAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        NotificationsService $notifications,
        ResponseFactory $responses,
        RateLimiterInterface $rateLimiter,
        NotificationsAvailability $availability,
        NotificationAccess $access,
    ): ResponseInterface {
        try {
            $identity = AuthenticatedIdentity::fromRequest($request);
            $operation = (string) $route->getArgument('operation');
            $idArg = $route->getArgument('id');
            $id = is_string($idArg) ? $idArg : '';
            if (in_array($operation, ['push_subscribe', 'push_revoke', 'push_click'], true)
                && !$rateLimiter->consume('notifications.' . $operation, hash('sha256', $identity->accountId), 30, 60)) {
                throw new HttpError(429, ApiMessage::HTTP_TOO_MANY_REQUESTS);
            }

            $body = $request->getParsedBody();
            /** @var array<string, mixed> $body */
            $body = is_array($body) ? $body : [];
            /** @var array<string, mixed> $query */
            $query = $request->getQueryParams();

            if ($operation === 'push_click') {
                return $responses->success($notifications->resolvePushClick($identity, $id));
            }

            $orgId = $request->getHeaderLine('X-Education-Organization');
            if ($orgId === '') {
                $orgId = (string) ($request->getHeaderLine('X-Platform-Organization') ?: ($body['organizationId'] ?? $query['organizationId'] ?? ''));
            }
            if ($orgId === '') {
                throw new HttpError(400, 'missing_organization_header');
            }
            if (!$availability->ready()) {
                $access->assertAccess($identity, $orgId);
                return $responses->error(ApiMessage::HTTP_SERVICE_UNAVAILABLE, 503);
            }

            $student = $request->getHeaderLine('X-Platform-Student');
            $student = $student !== '' ? $student : null;

            $result = match ($operation) {
                'list' => $notifications->listNotifications($identity, $orgId, $query, $student),
                'summary' => ['unreadCount' => $notifications->inboxUnreadCount($identity, $orgId, $student)],
                'mark_read' => $notifications->markRead($identity, $orgId, $id, $student),
                'mark_all_read' => $notifications->markAllRead(
                    $identity,
                    $orgId,
                    isset($body['category']) && is_string($body['category']) ? $body['category'] : null,
                    $student,
                ),
                'bulk_read' => $notifications->bulkRead($identity, $orgId, $body, $student),
                'bulk_archive' => $notifications->bulkArchive($identity, $orgId, $body, $student),
                'delivery_settings_get' => $notifications->deliverySettings($identity, $orgId),
                'delivery_settings_update' => $notifications->updateDeliverySettings($identity, $orgId, $body),
                'push_status' => $notifications->pushStatus($identity, $orgId),
                'push_subscriptions' => $notifications->pushSubscriptions($identity, $orgId),
                'preferences_get' => ['items' => $notifications->preferences($identity, $orgId)],
                'preferences_update' => $notifications->updatePreference($identity, $orgId, $body),
                'push_subscribe' => $notifications->registerPushSubscription($identity, $orgId, $body),
                'push_revoke' => $notifications->revokePushSubscription($identity, $orgId, $id),
                default => throw new HttpError(404, 'not_found'),
            };

            return $responses->success($result);
        } catch (HttpError $error) {
            return $responses->error($error->reason, $error->status);
        } catch (RateLimiterUnavailableException) {
            return $responses->error(ApiMessage::HTTP_SERVICE_UNAVAILABLE, 503);
        }
    }
}
