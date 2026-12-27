<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Core\Account\Application\GetAccount;
use App\Core\AccountSettings\Application\AccountSettingsObserver;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Presence\Application\PresenceVisibilityPolicy;
use App\Realtime\Application\RealtimeService;
use Closure;
use Throwable;

final readonly class PresenceSettingObserver implements AccountSettingsObserver
{
    /** @param Closure(): RealtimeService $realtime Resolved late: the visibility policy reads the account settings. */
    public function __construct(
        private GetAccount $accounts,
        private OrganizationRepository $organizations,
        private Closure $realtime,
    ) {}

    public function accountSettingsChanged(string $accountId, array $changedPaths): void
    {
        if (!in_array(PresenceVisibilityPolicy::SETTING, $changedPaths, true)) {
            return;
        }
        try {
            $personId = $this->accounts->activePersonId($accountId);
            if ($personId === null) {
                return;
            }
            foreach ($this->organizations->listFor($personId) as $organization) {
                ($this->realtime)()->refreshPresenceVisibility($organization->id, $personId);
            }
        } catch (Throwable) {
            // The setting is already stored and the next presence pulse repeats the check.
        }
    }
}
