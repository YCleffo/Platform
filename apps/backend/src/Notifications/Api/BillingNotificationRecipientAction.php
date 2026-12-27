<?php

declare(strict_types=1);

namespace App\Notifications\Api;

use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\RateLimiterUnavailableException;
use App\Notifications\Application\BillingNotificationRecipientPolicy;
use App\Notifications\Application\NotificationsAvailability;
use DomainException;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Yiisoft\Http\Status;
use Yiisoft\Router\CurrentRoute;

final readonly class BillingNotificationRecipientAction
{
    public function __invoke(
        ServerRequestInterface $request,
        CurrentRoute $route,
        BillingNotificationRecipientPolicy $recipients,
        ResponseFactory $responses,
        RateLimiterInterface $rateLimiter,
        NotificationsAvailability $availability,
    ): ResponseInterface {
        $identity = AuthenticatedIdentity::fromRequest($request);
        $binding = $route->getArgument('bindingId');
        $organization = $route->getArgument('organizationId');
        $revoke = $request->getMethod() === 'DELETE';
        $status = $request->getMethod() === 'GET';
        if ((!$status && !is_string($binding)) || !is_string($organization) || !$availability->allows($identity->accountId, $organization)) {
            return $responses->notFound();
        }
        try {
            if (!$rateLimiter->consume($status ? 'notifications.billing_status' : 'notifications.billing_recipient', hash('sha256', $identity->accountId), $status ? 60 : 12, 60)) {
                return $responses->forStatus(Status::TOO_MANY_REQUESTS);
            }
            if ($status) {
                $state = $recipients->status(strtolower($organization), $identity->accountId);
                return $state === null ? $responses->notFound() : $responses->success($state);
            }
            if (!$recipients->change(strtolower($binding), strtolower($organization), $identity->accountId, $revoke)) {
                return $responses->notFound();
            }
            return $responses->success([$revoke ? 'revoked' : 'confirmed' => true]);
        } catch (DomainException | RateLimiterUnavailableException) {
            return $responses->forStatus(Status::SERVICE_UNAVAILABLE);
        }
    }
}
