<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Audit\Application\ListAccountAuditEvents;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class AccountAuditEventsTest extends DatabaseTestCase
{
    public function testLiteralPrefixAndOutcomeAreScopedToTheAccountAcrossPages(): void
    {
        $account = $this->account('audit-filter');
        $other = $this->account('audit-other');
        $admin = $this->user();
        $this->connection->executeStatement(
            "INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role)
             VALUES (?, ?, 'admin')",
            [$admin, $account],
        );
        foreach ([
            [$account, 'commercial_account.created', 'success'],
            [$account, 'commercial_account.updated', 'success'],
            [$account, 'commercial.account.updated', 'success'],
            [$account, 'commercial_account.updated', 'denied'],
            [$other, 'commercial_account.other', 'success'],
        ] as $event) {
            $this->connection->executeStatement(
                "INSERT INTO commercial.audit_events (actor_type, resource_type, resource_id, commercial_account_id, action, outcome)
                 VALUES ('system', 'test', '1', ?, ?, ?)",
                $event,
            );
        }
        $events = new ListAccountAuditEvents($this->connection, new AccountAuthorization($this->connection));
        $page = $events->forUser($admin, $account, 1, null, 'commercial_', 'success');
        self::assertSame(['commercial_account.updated'], array_column($page['items'], 'action'));
        self::assertNotNull($page['next_cursor']);
        $page = $events->forUser($admin, $account, 1, $page['next_cursor'], 'commercial_', 'success');
        self::assertSame(['commercial_account.created'], array_column($page['items'], 'action'));
        self::assertNull($page['next_cursor']);
        self::assertSame([], $events->forUser($admin, $account, action: 'commercial%')['items']);
        $this->expectException(AccessDeniedException::class);
        $events->forUser($admin, $other, action: 'commercial_');
    }
}
