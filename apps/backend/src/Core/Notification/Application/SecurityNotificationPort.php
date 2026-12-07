<?php

declare(strict_types=1);

namespace App\Core\Notification\Application;

/**
 * Optional Core-facing port for security inbox notifications.
 *
 * Core must keep working when the Notifications module is absent, so the
 * concrete inbox integration is provided by that module and this parameter
 * stays nullable.
 */
interface SecurityNotificationPort
{
    public function accountSecurityUpdated(
        string $accountId,
        string $personId,
        string $organizationId,
        string $eventCode,
    ): void;
}
