<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Notification\Application\SecurityNotificationPort;

final readonly class SecurityNotificationAdapter implements SecurityNotificationPort
{
    public function __construct(
        private NotificationsService $notifications,
        private NotificationContent $content,
    ) {}

    public function accountSecurityUpdated(
        string $accountId,
        string $personId,
        string $organizationId,
        string $eventCode,
    ): void {
        $kind = NotificationTypeRegistry::isSecurityKind($eventCode)
            ? $eventCode
            : 'core_account_security_changed';
        $this->notifications->notify(
            organizationId: $organizationId,
            personId: $personId,
            request: new NotificationRequest(
                category: 'security',
                kind: $kind,
                title: $this->content->format($kind, '', '', 'en-US', [])['title'],
                resourcePath: '/settings/security',
                priority: 'high',
                accountId: $accountId,
                payload: ['securityEvent' => $eventCode],
            ),
        );
    }
}
