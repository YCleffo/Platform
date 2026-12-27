<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Notification\Application\SecurityNotificationPort;

final readonly class SecurityNotificationAdapter implements SecurityNotificationPort
{
    private const TITLES = [
        'auth.account.created' => 'Account created',
        'auth.password.changed' => 'Password changed',
        'auth.password.reset' => 'Password reset completed',
        'auth.totp.enabled' => 'Two-factor authentication enabled',
        'auth.totp.disabled' => 'Two-factor authentication disabled',
        'auth.passkey.registered' => 'Passkey registered',
        'auth.passkey.revoked' => 'Passkey revoked',
        'auth.external_identity.linked' => 'External sign-in linked',
        'auth.external_identity.unlinked' => 'External sign-in unlinked',
        'auth.mfa.recovery_requested' => 'Account recovery requested',
        'auth.mfa.recovery_completed' => 'Account recovery completed',
        'auth.recovery_codes.regenerated' => 'Recovery codes regenerated',
        'auth.security_change' => 'Account security updated',
    ];

    public function __construct(private NotificationsService $notifications) {}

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
                title: self::TITLES[$eventCode] ?? 'Account security updated',
                resourcePath: '/settings/security',
                priority: 'high',
                accountId: $accountId,
                payload: ['securityEvent' => $eventCode],
            ),
        );
    }
}
