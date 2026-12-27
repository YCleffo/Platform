<?php

declare(strict_types=1);

namespace App\Core\Privacy\Domain;

/** Position within a subject, independent of module registration and configuration order. */
final readonly class RetentionCursor
{
    public function __construct(public string $contributorCode, public string $resourceId, public string $purposeCode) {}

    public function covers(string $resourceId, string $purposeCode): bool
    {
        return strcmp($resourceId, $this->resourceId) < 0
            || ($resourceId === $this->resourceId && strcmp($purposeCode, $this->purposeCode) <= 0);
    }
}
