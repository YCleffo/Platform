<?php

declare(strict_types=1);

namespace ControlPlane\Entitlement\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Entitlement\Domain\EntitlementComposition;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

final readonly class EffectiveEntitlements
{
    /**
     * The next period is charged after the current one ends, and Core learns about it on its next synchronization.
     * Rights of a renewing subscription stay valid for both delays. This is not the customer grace period.
     */
    public function __construct(
        private Connection $connection,
        private AccountAuthorization $authorization,
        private int $settlementGraceSeconds,
        private int $coreSyncSeconds,
    ) {
        if ($settlementGraceSeconds < 0 || $settlementGraceSeconds > 604800 || $coreSyncSeconds < 0 || $coreSyncSeconds > 86400) {
            throw new \InvalidArgumentException('Invalid renewal settlement window.');
        }
    }

    /** @return array{commercial_account_id: string, subscription: array<string, mixed>|null, features: array<string, mixed>|\stdClass} */
    public function forAccount(string $userId, string $accountId): array
    {
        if (!Uuid::isValid($userId) || !Uuid::isValid($accountId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $this->authorization->requirePermission($userId, $accountId, 'account.read');
        $state = $this->forDeploymentAccount($accountId);
        unset($state['valid_until']);

        return $state;
    }

    /** Internal server-side composition. Callers must already hold a trusted deployment boundary.
     * @return array{commercial_account_id: string, subscription: array<string, mixed>|null, features: array<string, mixed>|\stdClass, valid_until: ?string}
     */
    public function forDeploymentAccount(string $accountId): array
    {
        if (!Uuid::isValid($accountId)) {
            throw new \InvalidArgumentException('Invalid commercial account identifier.');
        }
        $subscription = $this->connection->fetchAssociative(<<<'SQL'
SELECT id, current_period_start, current_period_end, billing_status, past_due_since, grace_until, valid_until
FROM (
  SELECT s.*, CASE
    WHEN billing_status = 'past_due' THEN grace_until
    WHEN auto_renew_enabled THEN current_period_end + make_interval(secs => ?)
    ELSE current_period_end END AS valid_until
  FROM commercial.subscriptions s
  WHERE commercial_account_id = ? AND status = 'active'
) active
WHERE now() < valid_until
  AND ((billing_status = 'current' AND current_period_start <= now())
    OR (billing_status = 'past_due' AND now() >= current_period_end))
SQL, [$this->settlementGraceSeconds + $this->coreSyncSeconds, $accountId], [ParameterType::INTEGER, ParameterType::STRING]);
        if ($subscription === false) {
            return [
                'commercial_account_id' => $accountId,
                'subscription' => null,
                'features' => new \stdClass(),
                'valid_until' => null,
            ];
        }
        $validUntil = $subscription['valid_until'];
        unset($subscription['valid_until']);

        $rows = $this->connection->fetchAllAssociative(<<<'SQL'
SELECT f.code AS feature_code, pf.value::text AS feature_value
FROM commercial.subscription_items si
JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
JOIN commercial.plan_features pf ON pf.plan_id = pp.plan_id
JOIN commercial.features f ON f.id = pf.feature_id
WHERE si.subscription_id = ?
  AND si.valid_from <= now()
  AND (si.valid_until IS NULL OR now() < si.valid_until)
ORDER BY f.code, si.id
SQL, [$subscription['id']]);
        $features = EntitlementComposition::fromRows($rows);

        return [
            'commercial_account_id' => $accountId,
            'subscription' => $subscription,
            'features' => $features === [] ? new \stdClass() : $features,
            'valid_until' => is_string($validUntil) ? $validUntil : null,
        ];
    }
}
