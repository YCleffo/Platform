<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

final readonly class MediaScope
{
    public string $personId;

    public function __construct(
        public string $organizationId,
        public AuthenticatedIdentity $identity,
    ) {
        $this->personId = $identity->personId ?? throw new MediaError(401, 'auth_required');
    }
}
