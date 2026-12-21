<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Education\Application\ParentScope;

interface NotificationEducationLookup
{
    public function pendingInvitation(ParentScope $parent, string $eventKey): bool;

    /**
     * @param array<string,list<string>> $resources
     * @return array<string,list<string>> Visible targets by resource type and recipient role.
     */
    public function visibleIds(AuthenticatedIdentity $identity, string $organization, ?ParentScope $parent, array $resources): array;
}
