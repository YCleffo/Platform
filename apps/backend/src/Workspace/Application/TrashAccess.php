<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

interface TrashAccess
{
    public function isOrgAdmin(AuthenticatedIdentity $identity): bool;

    public function isModuleEnabled(string $moduleCode): bool;
}
