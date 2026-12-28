<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

final class AuthFailure extends \DomainException
{
    /** @param string|null $reference Unused ID of a rejected registration, safe to return to the caller. */
    public function __construct(
        public readonly string $errorCode,
        string $message = 'Authentication request failed.',
        public readonly ?string $reference = null,
    ) {
        parent::__construct($message);
    }
}
