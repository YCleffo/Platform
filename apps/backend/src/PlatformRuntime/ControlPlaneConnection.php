<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

/** Environment files made from earlier templates name the credential variable without any Control Plane, so a reference alone is not a connection. */
final readonly class ControlPlaneConnection
{
    public function __construct(
        public string $url,
        public string $credentialReference,
    ) {}

    public function configured(): bool
    {
        return trim($this->url) !== '' && trim($this->credentialReference) !== '';
    }
}
