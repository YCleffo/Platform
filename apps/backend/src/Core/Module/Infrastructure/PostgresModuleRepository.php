<?php

declare(strict_types=1);

namespace App\Core\Module\Infrastructure;

use App\Core\Module\Application\ModuleRepository;
use App\Core\Module\Application\ModuleStateChange;
use App\Core\Module\Application\ModuleView;
use App\Core\Settings\Application\FeatureFlag;
use Closure;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresModuleRepository implements ModuleRepository
{
    private const string SELECT_COLUMNS = <<<'SQL'
        SELECT
            id::text AS id,
            code,
            name,
            description,
            version,
            settings_schema_version,
            enabled,
            to_char(installed_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS installed_at,
            to_char(enabled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS enabled_at,
            to_char(disabled_at AT TIME ZONE 'UTC', 'YYYY-MM-DD"T"HH24:MI:SS"Z"') AS disabled_at
        SQL;

    public function __construct(
        private ConnectionInterface $db,
        private \App\PlatformRuntime\InstallationAccess $installation,
        private \App\Core\Settings\Application\FeatureFlagRepository $flags,
        private \Yiisoft\RequestProvider\RequestProviderInterface $requests,
    ) {}

    public function accountFilter(string $code): ?Closure
    {
        if ($this->db->createCommand('SELECT enabled FROM core.modules WHERE code=:code', [':code' => $code])->queryScalar() !== true) {
            return null;
        }
        return $this->accountPredicate($code);
    }

    public function accountFilters(): array
    {
        $filters = [];
        foreach ($this->db->createCommand('SELECT code FROM core.modules WHERE enabled')->queryColumn() as $code) {
            $filter = $this->accountPredicate((string) $code);
            if ($filter !== null) {
                $filters[(string) $code] = $filter;
            }
        }
        return $filters;
    }

    /** @return (Closure(string, string): bool)|null */
    private function accountPredicate(string $code): ?Closure
    {
        $rule = $this->rule($code);
        if (is_bool($rule)) {
            return $rule ? static fn(string $account, string $organization): bool => true : null;
        }

        return $rule->enabled ? $rule->matches(...) : null;
    }

    private function rule(string $code): bool|FeatureFlag
    {
        if ($code === 'core') {
            return true;
        }
        $key = 'module.' . $code;
        if (!$this->installation->allows($key)) {
            return false;
        }
        $flag = $this->flags->findByCode($key);
        if ($flag === null) {
            return true;
        }
        if ($flag->moduleCode !== null && $flag->moduleCode !== $code) {
            return false;
        }

        return $flag;
    }

    private function available(string $code, ?string $accountId = null, ?string $organizationId = null): bool
    {
        $flag = $this->rule($code);
        if (is_bool($flag)) {
            return $flag;
        }
        if ($accountId !== null) {
            return $flag->matches($accountId, $organizationId);
        }
        try {
            $request = $this->requests->get();
            $identity = $request->getAttribute(\App\Core\Auth\Application\AuthenticatedIdentity::ATTRIBUTE);
            if ($identity instanceof \App\Core\Auth\Application\AuthenticatedIdentity) {
                return $flag->matches($identity->accountId, \App\Api\Shared\OrganizationInput::Request->resolve($request, false));
            }
        } catch (\Yiisoft\RequestProvider\RequestNotSetException) {
            // Background tasks have no account or organization overrides.
        }

        return $flag->matches(null, null);
    }

    public function codes(): array
    {
        /** @var list<string> */
        return $this->db->createCommand('SELECT code FROM core.modules ORDER BY code')->queryColumn();
    }

    public function findAll(): array
    {
        $rows = $this->db->createCommand(
            self::SELECT_COLUMNS . ' FROM core.modules ORDER BY code, id',
        )->queryAll();

        /** @var list<array<array-key, mixed>> $rows */
        return array_map(fn(array $row): ModuleView => self::map($row, $this->available((string) $row['code'])), $rows);
    }

    public function findByCode(string $code, ?string $accountId = null, ?string $organizationId = null): ?ModuleView
    {
        $row = $this->db->createCommand(
            self::SELECT_COLUMNS . ' FROM core.modules WHERE code = :code',
            [':code' => $code],
        )->queryOne();

        return is_array($row) ? self::map($row, $this->available($code, $accountId, $organizationId)) : null;
    }

    public function setEnabled(string $code, bool $enabled): ?ModuleStateChange
    {
        $row = $this->db->createCommand(
            self::SELECT_COLUMNS . ' FROM core.modules WHERE code = :code FOR UPDATE',
            [':code' => $code],
        )->queryOne();
        $before = is_array($row) ? self::map($row) : null;
        if ($before === null) {
            return null;
        }

        if ($before->enabled === $enabled) {
            return new ModuleStateChange($before, $before, false);
        }

        $this->db->createCommand(
            <<<'SQL'
            UPDATE core.modules
            SET
                enabled = :enabled_value,
                enabled_at = CASE WHEN :enabled_at_switch THEN now() ELSE enabled_at END,
                disabled_at = CASE WHEN :disabled_at_switch THEN NULL ELSE now() END
            WHERE code = :code
              AND enabled <> :enabled_filter
            SQL,
            [
                ':code' => $code,
                ':enabled_value' => $enabled,
                ':enabled_at_switch' => $enabled,
                ':disabled_at_switch' => $enabled,
                ':enabled_filter' => $enabled,
            ],
        )->execute();

        $row = $this->db->createCommand(
            self::SELECT_COLUMNS . ' FROM core.modules WHERE code = :code',
            [':code' => $code],
        )->queryOne();
        $after = is_array($row) ? self::map($row) : null;
        if ($after === null) {
            return null;
        }

        return new ModuleStateChange($before, $after, true);
    }

    /** @param array<array-key, mixed> $row */
    private static function map(array $row, bool $available = true): ModuleView
    {
        return new ModuleView(
            id: (string) $row['id'],
            code: (string) $row['code'],
            name: (string) $row['name'],
            description: self::nullableString($row['description']),
            version: (string) $row['version'],
            settingsSchemaVersion: (int) $row['settings_schema_version'],
            enabled: $available && self::boolean($row['enabled']),
            installedAt: (string) $row['installed_at'],
            enabledAt: self::nullableString($row['enabled_at']),
            disabledAt: self::nullableString($row['disabled_at']),
        );
    }

    private static function boolean(mixed $value): bool
    {
        return $value === true || $value === 't' || $value === 1;
    }

    private static function nullableString(mixed $value): ?string
    {
        return $value === null ? null : (string) $value;
    }
}
