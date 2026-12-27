<?php

declare(strict_types=1);

namespace App\Core\Settings\Application;

use App\Core\Module\Application\ModuleRepository;

/** Recognized controls, independent of current rollout, permissions and installation entitlements. */
final readonly class FeatureFlagCodes
{
    public const string CALLS = 'chat.calls';
    public const string AUDIO = self::CALLS . '.audio';
    public const string VIDEO = self::CALLS . '.video';

    /** @param list<string> $activityPlugins */
    public function __construct(
        private ModuleRepository $modules,
        private array $activityPlugins = [],
    ) {}

    /** @return list<string> */
    public function all(): array
    {
        $codes = [self::CALLS, self::AUDIO, self::VIDEO];
        foreach ($this->modules->findAll() as $module) {
            // Core is permanent. Its availability does not consult module.core.
            if ($module->code !== 'core') {
                $codes[] = 'module.' . $module->code;
            }
        }
        foreach ($this->activityPlugins as $plugin) {
            $codes[] = 'activity.' . $plugin;
        }
        sort($codes);

        return $codes;
    }
}
