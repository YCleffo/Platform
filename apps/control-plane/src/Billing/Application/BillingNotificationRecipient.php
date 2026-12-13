<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use Doctrine\DBAL\Connection;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class BillingNotificationRecipient
{
    public function __construct(private Connection $db, private AccountAuthorization $authorization) {}

    private const ACTIVE = <<<'SQL'
FROM commercial.billing_notification_recipients b
JOIN commercial.deployments d ON d.id = b.deployment_id AND d.archived_at IS NULL AND d.status <> 'decommissioned'
JOIN commercial.commercial_accounts a ON a.id = d.commercial_account_id AND a.archived_at IS NULL AND a.status = 'active'
JOIN commercial.control_users u ON u.id = b.owner_user_id AND u.archived_at IS NULL AND u.status = 'active'
JOIN commercial.commercial_account_memberships m ON m.commercial_account_id = d.commercial_account_id
    AND m.control_user_id = b.owner_user_id AND m.role = 'owner' AND m.revoked_at IS NULL
WHERE b.deployment_id = ? AND b.revoked_at IS NULL
  AND NOT EXISTS (SELECT 1 FROM commercial.deployment_operations o
                  WHERE o.deployment_id = d.id AND o.operation_type = 'deprovision')
SQL;

    /** Wait for existing outbox writes before returning a cursor ordered by id. No network work occurs while locked. */
    public static function lockOutbox(Connection $db): void
    {
        $db->executeStatement("SET LOCAL lock_timeout = '1500ms'");
        // All inserts allocate identity ids under their INSERT's ROW EXCLUSIVE lock. SHARE makes
        // the next statement see every earlier committed insert, irrespective of commit order.
        $db->executeStatement('LOCK TABLE commercial.outbox_events IN SHARE MODE');
    }

    /** @return array<string, mixed>|null */
    public function active(string $deploymentId): ?array
    {
        $row = $this->db->fetchAssociative(<<<'SQL'
SELECT b.id::text AS binding_id, d.id::text AS deployment_id, d.installation_id::text AS installation_id,
       b.core_organization_id::text AS organization_id, b.core_account_id::text AS account_id,
       b.confirmed_after_cursor::text AS start_cursor
SQL
            . "\n" . self::ACTIVE . ' AND b.confirmed_at IS NOT NULL', [$deploymentId]);
        return $row === false ? null : $row;
    }

    /** @return array{items: list<array<string,mixed>>, has_more: bool} */
    public function forOwner(string $owner, string $account, int $offset): array
    {
        self::assertUuids($account);
        if ($offset < 0) {
            throw new \InvalidArgumentException();
        }
        $this->authorization->requirePermission($owner, $account, 'ownership.manage');
        // Recheck ownership in the same snapshot as the returned bindings. A new
        // owner can clear a stale designation but cannot see its addressee.
        $rows = $this->db->fetchAllAssociative(<<<'SQL'
SELECT d.id::text AS deployment_id, d.installation_id::text AS installation_id, d.system_slug,
       b.id::text AS binding_id,
       CASE WHEN b.owner_user_id = u.id THEN b.core_organization_id::text END AS organization_id,
       CASE WHEN b.owner_user_id = u.id THEN b.core_account_id::text END AS account_id,
       CASE WHEN b.id IS NULL THEN 'none' WHEN b.owner_user_id <> u.id THEN 'inactive'
            WHEN b.confirmed_at IS NULL THEN 'pending' ELSE 'confirmed' END AS status
FROM commercial.deployments d
JOIN commercial.commercial_accounts a ON a.id = d.commercial_account_id AND a.archived_at IS NULL AND a.status = 'active'
JOIN commercial.commercial_account_memberships m ON m.commercial_account_id = d.commercial_account_id
  AND m.control_user_id = ? AND m.role = 'owner' AND m.revoked_at IS NULL
JOIN commercial.control_users u ON u.id = m.control_user_id AND u.archived_at IS NULL AND u.status = 'active'
LEFT JOIN commercial.billing_notification_recipients b ON b.deployment_id = d.id AND b.revoked_at IS NULL
WHERE d.commercial_account_id = ? AND d.archived_at IS NULL AND d.status <> 'decommissioned'
  AND NOT EXISTS (SELECT 1 FROM commercial.deployment_operations o
                  WHERE o.deployment_id = d.id AND o.operation_type = 'deprovision')
ORDER BY d.id LIMIT 11 OFFSET ?
SQL, [$owner, $account, $offset]);
        return ['items' => array_slice($rows, 0, 10), 'has_more' => count($rows) > 10];
    }

    /** The caller may only query a specific recipient in its own installation.
     * @return array{binding_id:string,confirmed:bool}|null
     */
    public function proposal(string $deployment, string $installation, string $organization, string $account): ?array
    {
        self::assertUuids($installation, $organization, $account);
        $row = $this->db->fetchAssociative('SELECT b.id, b.confirmed_at ' . self::ACTIVE
            . ' AND d.installation_id = ? AND b.core_organization_id = ? AND b.core_account_id = ?',
            [$deployment, $installation, $organization, $account]);
        return $row === false ? null : ['binding_id' => (string) $row['id'], 'confirmed' => $row['confirmed_at'] !== null];
    }

    public function grant(string $owner, string $account, string $deployment, string $organization, string $recipient, ?string $installation = null): string
    {
        self::assertUuids($account, $deployment, $organization, $recipient);
        return $this->db->transactional(function (Connection $db) use ($owner, $account, $deployment, $organization, $recipient, $installation): string {
            $actual = $this->lockOwner($owner, $account, $deployment);
            if ($installation !== null && $installation !== $actual) {
                throw new \InvalidArgumentException('Recipient belongs to a different installation.');
            }
            $current = $db->fetchOne(<<<'SQL'
SELECT id::text FROM commercial.billing_notification_recipients
WHERE deployment_id = ? AND owner_user_id = ? AND core_organization_id = ? AND core_account_id = ? AND revoked_at IS NULL
SQL, [$deployment, $owner, $organization, $recipient]);
            if (is_string($current)) {
                return $current;
            }
            // Browser grants include the installation from the Core recipient address.
            // Require an explicit revoke before replacing an existing nomination.
            if ($installation !== null && $db->fetchOne('SELECT 1 FROM commercial.billing_notification_recipients WHERE deployment_id = ? AND revoked_at IS NULL', [$deployment])) {
                throw new \DomainException('Billing recipient already exists.');
            }
            $db->executeStatement('UPDATE commercial.billing_notification_recipients SET revoked_at = clock_timestamp() WHERE deployment_id = ? AND revoked_at IS NULL', [$deployment]);
            $id = $db->fetchOne(<<<'SQL'
INSERT INTO commercial.billing_notification_recipients (deployment_id, owner_user_id, core_organization_id, core_account_id)
VALUES (?, ?, ?, ?) RETURNING id::text
SQL, [$deployment, $owner, $organization, $recipient]);
            return is_string($id) ? $id : throw new \RuntimeException('Could not grant billing recipient.');
        });
    }

    public function revokeOwner(string $owner, string $account, string $deployment, string $binding): void
    {
        self::assertUuids($account, $deployment, $binding);
        $this->db->transactional(function (Connection $db) use ($owner, $account, $deployment, $binding): void {
            $this->lockOwner($owner, $account, $deployment);
            $db->executeStatement('UPDATE commercial.billing_notification_recipients SET revoked_at = clock_timestamp() WHERE deployment_id = ? AND id = ? AND revoked_at IS NULL', [$deployment, $binding]);
        });
    }

    public function confirm(string $deployment, string $installation, string $binding, string $organization, string $account): bool
    {
        self::assertUuids($installation, $binding, $organization, $account);
        return $this->db->transactional(function (Connection $db) use ($deployment, $installation, $binding, $organization, $account): bool {
            $row = $db->fetchAssociative('SELECT b.confirmed_at ' . self::ACTIVE . ' AND b.id = ? AND d.installation_id = ? AND b.core_organization_id = ? AND b.core_account_id = ? FOR UPDATE OF b',
                [$deployment, $binding, $installation, $organization, $account]);
            if ($row === false) {
                return false;
            }
            if ($row['confirmed_at'] !== null) {
                return true;
            }
            self::lockOutbox($db);
            return $db->executeStatement(<<<'SQL'
UPDATE commercial.billing_notification_recipients
SET confirmed_at = clock_timestamp(), confirmed_after_cursor = (SELECT COALESCE(MAX(id), 0) FROM commercial.outbox_events)
WHERE id = ? AND revoked_at IS NULL
SQL, [$binding]) === 1;
        });
    }

    public function revokeLocal(string $deployment, string $installation, string $binding, string $organization, string $account): bool
    {
        self::assertUuids($installation, $binding, $organization, $account);
        return $this->db->executeStatement(<<<'SQL'
UPDATE commercial.billing_notification_recipients b SET revoked_at = COALESCE(b.revoked_at, clock_timestamp())
FROM commercial.deployments d
WHERE d.id = b.deployment_id AND d.id = ? AND d.installation_id = ? AND b.id = ?
  AND b.core_organization_id = ? AND b.core_account_id = ? AND b.confirmed_at IS NOT NULL
SQL, [$deployment, $installation, $binding, $organization, $account]) === 1;
    }

    private function lockOwner(string $owner, string $account, string $deployment): string
    {
        $this->authorization->requirePermission($owner, $account, 'ownership.manage');
        $allowed = $this->db->fetchOne(<<<'SQL'
SELECT d.installation_id::text FROM commercial.deployments d
JOIN commercial.commercial_accounts a ON a.id = d.commercial_account_id AND a.archived_at IS NULL AND a.status = 'active'
JOIN commercial.commercial_account_memberships m ON m.commercial_account_id = d.commercial_account_id
  AND m.control_user_id = ? AND m.role = 'owner' AND m.revoked_at IS NULL
JOIN commercial.control_users u ON u.id = m.control_user_id AND u.archived_at IS NULL AND u.status = 'active'
WHERE d.id = ? AND d.commercial_account_id = ? AND d.archived_at IS NULL AND d.status <> 'decommissioned'
  AND NOT EXISTS (SELECT 1 FROM commercial.deployment_operations o
                  WHERE o.deployment_id = d.id AND o.operation_type = 'deprovision')
FOR UPDATE OF d FOR SHARE OF m, u, a
SQL, [$owner, $deployment, $account]);
        if (!is_string($allowed)) {
            throw new AccessDeniedException('Account resource is not available.');
        }
        return $allowed;
    }

    private static function assertUuids(string ...$values): void
    {
        foreach ($values as $value) {
            if (!Uuid::isValid($value)) {
                throw new \InvalidArgumentException('Invalid billing recipient identifier.');
            }
        }
    }
}
