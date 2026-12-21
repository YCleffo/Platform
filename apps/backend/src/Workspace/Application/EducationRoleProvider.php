<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

interface EducationRoleProvider
{
    /** @return array{teacher: bool, student: bool, parent: bool} */
    public function roles(AuthenticatedIdentity $identity, string $organizationId): array;
}
