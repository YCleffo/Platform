<?php

declare(strict_types=1);

namespace App\Chat\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

interface ChatMediaLookup
{
    public function canAttach(AuthenticatedIdentity $identity, string $organization, string $asset): bool;

    /**
     * @param list<string> $assetIds
     * @return array<string,array<string,mixed>> Attachment DTOs indexed by readable asset ID.
     */
    public function attachments(AuthenticatedIdentity $identity, string $organization, array $assetIds): array;
}
