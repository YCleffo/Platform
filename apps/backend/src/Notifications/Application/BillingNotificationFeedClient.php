<?php

declare(strict_types=1);

namespace App\Notifications\Application;

interface BillingNotificationFeedClient
{
    public function recipient(string $controlPlaneUrl, string $authorization): ?BillingNotificationBinding;

    /** @param array<string,string> $identity
     * @return array{binding_id:string,confirmed:bool}|null */
    public function proposal(string $controlPlaneUrl, string $authorization, array $identity): ?array;

    /** @param array<string, string> $identity */
    public function changeRecipient(string $controlPlaneUrl, string $authorization, array $identity, bool $revoke): bool;
    /** @return array<string, mixed> */
    public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array;
}
