<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Account\Application\AccountRepository;
use App\Core\Account\Application\CreateAccountCommand;
use App\Core\Auth\Application\AccountSecurityNotifier;
use App\Core\Notification\Application\NotificationPreferenceResolver;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Security\Application\SecurityAction;
use App\Core\Security\Application\SecurityAuditCommand;
use App\Core\Security\Application\SecurityAuditService;
use App\Notifications\Application\NotificationsAvailability;
use App\PlatformRuntime\PlanLimitExceeded;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class ManagedInstallationAccessTest extends ManagedInstallationFixture
{
    public function testProvisionedInstallationWithoutEntitlementsKeepsAuditAndSecurityEmailOnly(): void
    {
        [, $person, $account] = $this->admin();
        $this->db->createCommand(<<<'SQL'
            INSERT INTO core.auth_identifiers (account_id, identifier_type, value, normalized_value, is_primary, can_recover, verified_at)
            VALUES (CAST(:account AS uuid), 'email', 'security@example.test', 'security@example.test', true, true, now())
            SQL, [':account' => $account])->execute();

        self::assertFalse($this->container->get(NotificationsAvailability::class)->enabled());
        self::assertTrue($this->container->get(NotificationPreferenceResolver::class)->allows($account, 'security', 'email'));
        $this->container->get(SecurityAuditService::class)->record(new SecurityAuditCommand(
            action: SecurityAction::PASSWORD_CHANGED,
            actorAccountId: $account,
            resourceType: 'core.account',
            resourceId: $account,
        ));
        $this->container->get(AccountSecurityNotifier::class)->notify($account, 'auth.password.changed');

        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE action = 'auth.password.changed' AND actor_account_id = :account",
            [':account' => $account],
        )->queryScalar());
        self::assertSame(['security@example.test'], $this->db->createCommand(<<<'SQL'
            SELECT payload->'recipient'->>'address' FROM core.outbox_events
            WHERE producer_module = 'core.auth' AND aggregate_id = :account AND payload->>'templateCode' = 'auth.password.changed'
            SQL, [':account' => $account])->queryColumn());
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM notifications.items WHERE person_id = :person',
            [':person' => $person],
        )->queryScalar());
    }

    public function testRepositoriesApplySignedQuotasAndAllowGrowthAfterIncrease(): void
    {
        $organizations = $this->container->get(OrganizationRepository::class);
        $accounts = $this->container->get(AccountRepository::class);
        $orgCount = fn(): int => (int) $this->db->createCommand(
            'SELECT count(*) FROM core.organizations WHERE archived_at IS NULL',
        )->queryScalar();
        $userCount = fn(): int => (int) $this->db->createCommand(
            "SELECT count(*) FROM core.accounts WHERE account_type = 'human' AND archived_at IS NULL",
        )->queryScalar();
        $orgLimit = $orgCount() + 1;
        $userLimit = $userCount() + 1;
        $first = $this->newAccount();
        $second = $this->newAccount();

        $this->assertDenied(fn() => $organizations->create('quota-first', 'First'), 'No active entitlement.');
        $this->assertDenied(fn() => $accounts->create($first), 'No active entitlement.');
        self::assertSame($orgLimit - 1, $orgCount());
        self::assertSame($userLimit - 1, $userCount());

        $this->applyEntitlements(['limit.organizations' => $orgLimit, 'limit.users' => $userLimit, 'module.notifications' => true]);
        self::assertTrue($this->container->get(NotificationsAvailability::class)->enabled());
        self::assertSame('quota-first', $organizations->create('quota-first', 'First')?->code);
        self::assertSame($first->personId, $accounts->create($first)->personId);
        $this->assertDenied(fn() => $organizations->create('quota-second', 'Second'), 'Plan limit reached.');
        $this->assertDenied(fn() => $accounts->create($second), 'Plan limit reached.');
        self::assertSame($orgLimit, $orgCount());
        self::assertSame($userLimit, $userCount());

        $this->applyEntitlements(['limit.organizations' => $orgLimit + 1, 'limit.users' => $userLimit + 1, 'module.notifications' => false]);
        self::assertFalse($this->container->get(NotificationsAvailability::class)->enabled());
        self::assertSame('quota-second', $organizations->create('quota-second', 'Second')?->code);
        self::assertSame($second->personId, $accounts->create($second)->personId);
        self::assertSame($orgLimit + 1, $orgCount());
        self::assertSame($userLimit + 1, $userCount());
    }

    private function newAccount(): CreateAccountCommand
    {
        $personId = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name) VALUES ('Quota', 'Fixture') RETURNING id::text",
        )->queryScalar();
        return new CreateAccountCommand('human', $personId, 'Quota user', externallyVerified: true);
    }

    private function assertDenied(callable $create, string $reason): void
    {
        try {
            $create();
            self::fail('Resource created without available quota.');
        } catch (PlanLimitExceeded $e) {
            self::assertSame($reason, $e->getMessage());
        }
    }
}
