<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Rbac\Application\PermissionService;
use App\PlatformRuntime\InstallationRepository;
use App\PlatformRuntime\RuntimeSecretResolver;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class BillingNotificationRecipientPolicy
{
    public function __construct(
        private ConnectionInterface $db,
        private PermissionService $permissions,
        private InstallationRepository $installations,
        private RuntimeSecretResolver $secrets,
        private BillingNotificationFeedClient $feed,
        private string $controlPlaneUrl,
        private string $credentialReference,
    ) {}

    public function configured(): bool
    {
        return $this->controlPlaneUrl !== '' && $this->credentialReference !== '';
    }

    /** Only expose the current member's own address. Proposals never authorize delivery.
     * @return array<string,string|null>|null */
    public function status(string $organization, string $account): ?array
    {
        if ($this->person($organization, $account) === null) {
            return null;
        }
        if (!$this->configured()) {
            return ['status' => 'disabled'];
        }
        $installation = $this->installations->localId();
        $proposal = $this->feed->proposal($this->controlPlaneUrl, $this->credential(), [
            'installation_id' => $installation, 'organization_id' => $organization, 'account_id' => $account,
        ]);
        $state = ['address' => "$installation:$organization:$account", 'bindingId' => $proposal['binding_id'] ?? null];
        if ($proposal === null) {
            return $state + ['status' => 'none'];
        }
        $local = $this->db->createCommand(<<<'SQL'
SELECT CASE WHEN revoked_at IS NULL THEN 'confirmed' ELSE 'revoking' END
FROM notifications.billing_recipient_consents
WHERE binding_id = CAST(:binding AS uuid) AND installation_id = CAST(:installation AS uuid)
  AND organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid)
SQL, [':binding' => $proposal['binding_id'], ':installation' => $installation, ':org' => $organization, ':account' => $account])->queryScalar();
        // A remote confirmation with no local commit needs an explicit retry.
        // A lost remote revocation must never be offered as a new grant.
        $status = $local === 'revoking' ? 'revoking' : ($proposal['confirmed'] && $local === 'confirmed' ? 'confirmed' : 'pending');
        return $state + ['status' => $status];
    }

    public function current(): ?BillingNotificationBinding
    {
        if (!$this->configured()) {
            return null;
        }
        $binding = $this->feed->recipient($this->controlPlaneUrl, $this->credential());
        if ($binding !== null && $binding->installationId !== $this->installations->localId()) {
            throw new DomainException('Billing recipient does not belong to the local installation.');
        }
        return $binding !== null && $this->consented($binding) ? $binding : null;
    }

    /** @return array<string, mixed> */
    public function pull(int $cursor, int $limit): array
    {
        return $this->feed->pull($this->controlPlaneUrl, $this->credential(), $cursor, $limit);
    }

    public function change(string $binding, string $organization, string $account, bool $revoke): bool
    {
        if (!$this->configured() || !BillingNotificationBinding::isUuid($binding)
            || !BillingNotificationBinding::isUuid($organization) || !BillingNotificationBinding::isUuid($account)
            || (!$revoke && $this->person($organization, $account) === null)) {
            return false;
        }
        $installation = $this->installations->localId();
        $identity = [
            'installation_id' => $installation,
            'binding_id' => $binding,
            'organization_id' => $organization,
            'account_id' => $account,
        ];
        $params = [':binding' => $binding, ':installation' => $installation, ':org' => $organization, ':account' => $account];
        if ($revoke) {
            $revoked = $this->db->createCommand(<<<'SQL'
UPDATE notifications.billing_recipient_consents SET revoked_at = COALESCE(revoked_at, clock_timestamp())
WHERE binding_id = CAST(:binding AS uuid) AND installation_id = CAST(:installation AS uuid)
  AND organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid)
SQL, $params)->execute();
            if ($revoked !== 1) {
                return false;
            }
        }
        if (!$this->feed->changeRecipient($this->controlPlaneUrl, $this->credential(), $identity, $revoke)) {
            // Local revocation already took effect, even if Commercial revoked the same link sooner.
            return $revoke;
        }
        if ($revoke) {
            return true;
        }
        $saved = $this->db->createCommand(<<<'SQL'
INSERT INTO notifications.billing_recipient_consents (binding_id, installation_id, organization_id, account_id)
VALUES (CAST(:binding AS uuid), CAST(:installation AS uuid), CAST(:org AS uuid), CAST(:account AS uuid))
ON CONFLICT (binding_id) DO NOTHING
SQL, $params)->execute();
        return $saved === 1 || $this->hasConsent($params);
    }

    public function consented(BillingNotificationBinding $binding): bool
    {
        return $this->hasConsent([':binding' => $binding->id, ':installation' => $binding->installationId,
            ':org' => $binding->organizationId, ':account' => $binding->accountId]);
    }

    /** @param array<non-empty-string, string> $params */
    private function hasConsent(array $params): bool
    {
        return (bool) $this->db->createCommand(<<<'SQL'
SELECT 1 FROM notifications.billing_recipient_consents
WHERE binding_id = CAST(:binding AS uuid) AND installation_id = CAST(:installation AS uuid)
  AND organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid) AND revoked_at IS NULL
SQL, $params)->queryScalar();
    }

    public function person(string $organization, string $account): ?string
    {
        if (!BillingNotificationBinding::isUuid($organization) || !BillingNotificationBinding::isUuid($account)) {
            return null;
        }
        $person = $this->db->createCommand(<<<'SQL'
SELECT a.person_id::text FROM core.accounts a
JOIN core.persons p ON p.id = a.person_id AND p.status = 'active'
JOIN core.organization_memberships m ON m.person_id = p.id AND m.status = 'active' AND m.left_at IS NULL
JOIN core.organizations o ON o.id = m.organization_id AND o.status = 'active'
WHERE a.id = CAST(:account AS uuid) AND o.id = CAST(:organization AS uuid) AND a.account_type = 'human'
  AND a.status = 'active' AND a.disabled_at IS NULL AND a.archived_at IS NULL
SQL, [':account' => $account, ':organization' => $organization])->queryScalar();
        return is_string($person) && $this->permissions->hasPermission($account, 'notifications.use') ? $person : null;
    }

    public function noticeAllowed(mixed $bindingId, string $organization, string $account, ?string $personId = null): bool
    {
        if (!BillingNotificationBinding::isUuid($bindingId)) {
            return false;
        }
        $current = $this->person($organization, $account);
        if ($current === null || ($personId !== null && $personId !== $current)) {
            return false;
        }
        $binding = $this->current();
        return $binding !== null && $binding->id === $bindingId && $binding->organizationId === $organization && $binding->accountId === $account;
    }

    public function visibleBinding(string $organization, ?string $account): ?string
    {
        if (!$this->configured() || $account === null || !BillingNotificationBinding::isUuid($account)) {
            return null;
        }
        $candidate = $this->db->createCommand(<<<'SQL'
SELECT 1 FROM notifications.items
WHERE organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid)
  AND category = 'billing' AND jsonb_exists(payload, 'billingBindingId') LIMIT 1
SQL, [':org' => $organization, ':account' => $account])->queryScalar();
        if (!$candidate || $this->person($organization, $account) === null) {
            return null;
        }
        try {
            $binding = $this->current();
        } catch (DomainException) {
            // Keep general inbox available while suppressing billing items if we cannot prove current consent.
            return null;
        }
        return $binding !== null && $binding->organizationId === $organization && $binding->accountId === $account
            ? $binding->id : null;
    }

    private function credential(): string
    {
        return 'Service ' . $this->secrets->deploymentCredential($this->credentialReference);
    }
}
