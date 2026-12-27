<?php

declare(strict_types=1);

namespace App\PlatformRuntime;

use Closure;
use LogicException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class InstallationAccess
{
    public function __construct(
        private ConnectionInterface $db,
        private EffectiveRuntimeEntitlements $entitlements,
        private ControlPlaneConnection $controlPlane,
    ) {}

    public function allows(string $code): bool
    {
        $features = $this->features();
        if ($features === null) {
            return true;
        }

        return $features !== [] && ($features[$code] ?? str_starts_with($code, 'feature.')) === true;
    }

    /** @return array<string, int> */
    public function limits(): array
    {
        $result = [];
        foreach ($this->features() ?? [] as $key => $value) {
            if (str_starts_with($key, 'limit.') && is_int($value)) {
                $result[substr($key, 6)] = $value;
            }
        }
        return $result;
    }

    /**
     * @param int|Closure(): int $delta Resolve shared-object credits only after locking the installation.
     * @param Closure(): int $usage Count only after acquiring the same lock as the entitlement applier.
     */
    public function assertGrowth(string $metric, int|Closure $delta, Closure $usage): void
    {
        if (is_int($delta) && $delta <= 0) {
            return;
        }
        $features = $this->features(true);
        if ($features === null || ($features !== [] && !array_key_exists('limit.' . $metric, $features))) {
            return;
        }
        if ($delta instanceof Closure) {
            $delta = $delta();
            if ($delta <= 0) {
                return;
            }
        }
        if ($features === []) {
            throw new PlanLimitExceeded('No active entitlement.');
        }
        $limit = $features['limit.' . $metric];
        if (!is_int($limit) || $delta > $limit || $usage() > $limit - $delta) {
            throw new PlanLimitExceeded('Plan limit reached.');
        }
    }

    /** @return array<string, mixed>|null Null is reserved for standalone Core without a managed installation. */
    private function features(bool $lock = false): ?array
    {
        $expected = trim((string) getenv('PLATFORM_INSTALLATION_ID'));
        $id = $this->db->createCommand(
            'SELECT id::text FROM platform_runtime.installations WHERE singleton_key = 1' . ($lock ? ' FOR UPDATE' : ''),
        )->queryScalar();
        if (!is_string($id)) {
            return $expected === '' && trim((string) getenv('PLATFORM_DEPLOYMENT_MODE')) === ''
                && !$this->controlPlane->configured() ? null : [];
        }
        if ($lock && $this->db->getTransaction() === null) {
            throw new LogicException('Managed quota checks require the resource transaction.');
        }

        return $expected !== '' && strtolower($expected) !== $id ? [] : $this->entitlements->forInstallation($id);
    }
}
