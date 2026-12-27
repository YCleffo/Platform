<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Module\Application\ModuleRepository;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Availability is evaluated from current installation and organization state on every request. */
final readonly class ActivityPluginAvailability
{
    public function __construct(
        private ConnectionInterface $db,
        private ModuleRepository $modules,
        private ?\App\Core\Settings\Application\OptionalFeatureAccess $features = null,
    ) {}

    /** Scheduler preflight only. Each locked attempt still needs its own account and organization check. */
    public function canProcessAttempts(): bool
    {
        return $this->modules->accountFilter('activity') !== null;
    }

    public function activityEnabled(?string $accountId = null, ?string $organizationId = null): bool
    {
        return $this->modules->findByCode('activity', $accountId, $organizationId)?->enabled === true;
    }

    /** @return list<array{code:string,enabled:bool,available:bool}> */
    public function modules(string $organizationId, ?string $accountId = null): array
    {
        if (!$this->activityEnabled($accountId, $organizationId)) {
            return [];
        }
        $rows = $this->db->createCommand(
            'SELECT p.code, p.enabled::int AS available, (p.enabled AND COALESCE(o.enabled, true))::int AS enabled
             FROM activity.plugins p
             LEFT JOIN activity.organization_plugins o ON o.plugin_code = p.code AND o.organization_id = CAST(:org AS uuid)
             ORDER BY p.code',
            [':org' => $organizationId],
        )->queryAll();

        $result = [];
        foreach ($rows as $row) {
            $code = (string) $row['code'];
            $available = (int) $row['available'] === 1 && ($this->features?->allows('activity.' . $code, $organizationId, $accountId) ?? true);
            $result[] = [
                'code' => $code,
                'enabled' => $available && (int) $row['enabled'] === 1,
                'available' => $available,
            ];
        }
        return $result;
    }

    /** @return list<string> */
    public function enabledCodes(string $organizationId, ?string $accountId = null): array
    {
        return array_column(array_filter($this->modules($organizationId, $accountId), static fn(array $row): bool => $row['enabled']), 'code');
    }

    public function isEnabled(string $organizationId, string $code, ?string $accountId = null): bool
    {
        return in_array($code, $this->enabledCodes($organizationId, $accountId), true);
    }

    public function assertEnabled(string $organizationId, string $code, ?string $accountId = null): void
    {
        if (!$this->isEnabled($organizationId, $code, $accountId)) {
            throw new HttpError(404, 'module_unavailable');
        }
    }

    /** Use within a transaction. The first override may not exist yet, so a row lock alone is insufficient. */
    public function lockEnabled(string $organizationId, string $code, ?string $accountId = null): void
    {
        $this->lock($organizationId, $code, false);
        $this->assertEnabled($organizationId, $code, $accountId);
    }

    /** A room created before an off/on cycle must never become playable again. */
    public function generation(string $organizationId, string $code): string
    {
        $value = $this->db->createCommand(
            'SELECT to_char(updated_at AT TIME ZONE \'UTC\', \'YYYY-MM-DD"T"HH24:MI:SS.US"Z"\')
             FROM activity.organization_plugins WHERE organization_id = CAST(:org AS uuid) AND plugin_code = :code',
            [':org' => $organizationId, ':code' => $code],
        )->queryScalar();

        return is_string($value) ? $value : '1970-01-01T00:00:00.000000Z';
    }

    /** Called under the catalog service's transaction, after checking the administrator's current access. */
    public function setEnabled(string $organizationId, string $code, bool $enabled, string $actorAccountId): bool
    {
        $this->lock($organizationId, $code, true);
        $module = array_column($this->modules($organizationId), null, 'code')[$code] ?? null;
        if ($module === null || !$module['available']) {
            throw new HttpError(404, 'module_unavailable');
        }
        if ($module['enabled'] === $enabled) {
            return false;
        }

        $this->db->createCommand(
            "INSERT INTO activity.organization_plugins (organization_id, plugin_code, enabled, updated_at, updated_by_account_id)
             VALUES (CAST(:org AS uuid), :code, :enabled, clock_timestamp(), CAST(:actor AS uuid))
             ON CONFLICT (organization_id, plugin_code) DO UPDATE SET
               enabled = EXCLUDED.enabled,
               updated_at = GREATEST(EXCLUDED.updated_at, activity.organization_plugins.updated_at + interval '1 microsecond'),
               updated_by_account_id = EXCLUDED.updated_by_account_id",
            [':org' => $organizationId, ':code' => $code, ':enabled' => $enabled, ':actor' => $actorAccountId],
        )->execute();
        return true;
    }

    private function lock(string $organizationId, string $code, bool $exclusive): void
    {
        $function = $exclusive ? 'pg_advisory_xact_lock' : 'pg_advisory_xact_lock_shared';
        $this->db->createCommand(
            "SELECT {$function}(hashtextextended(:key, 0))",
            [':key' => 'activity.plugin:' . strtolower($organizationId) . ':' . $code],
        )->queryScalar();
    }
}
