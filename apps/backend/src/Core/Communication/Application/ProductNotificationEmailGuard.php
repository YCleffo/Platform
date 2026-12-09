<?php

declare(strict_types=1);

namespace App\Core\Communication\Application;

use App\Core\Messaging\Application\OutboxEvent;

interface ProductNotificationEmailGuard
{
    /** Return false for a permanent exclusion; a failure in revalidation must throw. */
    public function allowed(OutboxEvent $event, string $recipient): bool;
}
