<?php

declare(strict_types=1);

namespace App\Core\Presence\Application;

use App\Core\AccountSettings\Application\AccountSettingsService;
use Throwable;

/** Common privacy gate. Modules must additionally enforce their own relationships. */
final readonly class PresenceVisibilityPolicy
{
    public const string SETTING = 'privacy.show_online_status';

    public function __construct(private AccountSettingsService $settings, private PresenceService $presence) {}

    /**
     * People who let others see their presence. Everyone else is hidden, also when the check itself fails.
     *
     * @param list<string> $personIds
     * @return list<string>
     */
    public function visiblePeople(array $personIds): array
    {
        try {
            return $this->settings->peopleWithEnabled(self::SETTING, $personIds);
        } catch (Throwable) {
            return [];
        }
    }

    /** @return 'hidden'|'online'|'offline'|'unknown' */
    public function visibleState(string $subjectAccountId): string
    {
        try {
            $privacy = $this->settings->get($subjectAccountId)->settings['privacy'] ?? null;
        } catch (Throwable) {
            return 'hidden';
        }
        if (!is_array($privacy) || ($privacy['show_online_status'] ?? null) !== true) {
            return 'hidden';
        }
        return $this->presence->state($subjectAccountId);
    }
}
