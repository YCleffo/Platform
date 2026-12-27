<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** Preserve access needed to release an owned resource before Core removes the identity or membership. */
interface IdentityErasureGuard
{
    public function assertCanEraseIdentity(string $subject, ?string $organization = null): void;
}
