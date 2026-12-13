<?php

declare(strict_types=1);

namespace App\Notifications\Application;

/** Resolve private file labels only when the recipient reads the inbox. */
interface NotificationMediaLookup
{
    /**
     * @param list<string> $assetIds
     * @return array<string, string> Live assets owned by this account, keyed by ID.
     */
    public function ownedNames(string $organizationId, string $personId, string $accountId, array $assetIds): array;
}
