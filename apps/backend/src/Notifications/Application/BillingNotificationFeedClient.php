<?php

declare(strict_types=1);

namespace App\Notifications\Application;

interface BillingNotificationFeedClient
{
    /** @return array<string, mixed> */
    public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array;
}
