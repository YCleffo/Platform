<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

final readonly class Scope
{
    /** @param non-empty-string $timezone */
    public function __construct(
        public string $organizationId,
        public string $accountId,
        public string $personId,
        public string $locale,
        public string $timezone,
        public ?string $studentId = null,
        /** The authenticated actor remains distinct from a delegated record owner. */
        public ?string $actorAccountId = null,
    ) {}

    public function identity(): AuthenticatedIdentity
    {
        return new AuthenticatedIdentity($this->actor(), $this->personId, 'scope', [], [], $this->locale, $this->timezone);
    }

    public function actor(): string
    {
        return $this->actorAccountId ?? $this->accountId;
    }
}
