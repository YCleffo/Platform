<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

/** The issuer owns the lifetime of sessions established through its browser login. */
interface ExternalSessionVerifier
{
    /** @throws ExternalSessionUnavailableException */
    public function activeSubject(string $reference): ?string;
}
