<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Account;

use App\Core\Account\Application\AccountRepository;
use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Account\Application\AccountSecurityState;
use App\Core\Account\Application\GetAccount;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class GetAccountTest extends TestCase
{
    public function testOnlyNonEmptyPersonIdsReadSecurityStateOncePerCheck(): void
    {
        $active = new AccountSecurityState(
            accountId: 'account',
            personId: 'person',
            accountType: 'human',
            status: 'active',
            securityStamp: 'stamp',
            lockedUntil: null,
            locale: null,
            timezone: null,
            disabledAt: null,
            archivedAt: null,
            personStatus: 'active',
            personArchivedAt: null,
        );
        $security = $this->createMock(AccountSecurityRepository::class);
        $security->expects(self::exactly(3))->method('findSecurityState')
            ->with('account')->willReturn($active, $active, null);
        $clock = $this->createStub(ClockInterface::class);
        $clock->method('now')->willReturn(new DateTimeImmutable('2026-01-01T00:00:00Z'));
        $accounts = new GetAccount($this->createStub(AccountRepository::class), $security, $clock);

        self::assertFalse($accounts->matchesActivePerson('account', null));
        self::assertFalse($accounts->matchesActivePerson('account', ''));
        self::assertFalse($accounts->matchesActivePerson('account', 'Person'));
        self::assertTrue($accounts->matchesActivePerson('account', 'person'));
        self::assertFalse($accounts->matchesActivePerson('account', 'person'));
    }
}
