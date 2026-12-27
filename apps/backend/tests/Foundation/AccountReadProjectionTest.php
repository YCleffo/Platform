<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Account\Application\AccountReadProjection;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class AccountReadProjectionTest extends ManagedInstallationFixture
{
    public function testActiveMappingLimitsThePeopleAndOptionalAccountByStatusOnly(): void
    {
        [, $person, $account] = $this->admin();
        [, $other, $neighbor] = $this->admin();
        $ids = function (array $people, ?string $id = null): array {
            $accounts = AccountReadProjection::activeForPeople($people, $id);
            return $this->db->createCommand($accounts->sql, $accounts->params)->queryColumn();
        };
        self::assertSame([], $ids([]));
        self::assertSame([], $ids([$person], $neighbor));
        self::assertSame([$account], $ids([$person, $other], $account));
        self::assertEqualsCanonicalizing([$account, $neighbor], $ids([$person, $other]));
        $this->db->createCommand('UPDATE core.accounts SET disabled_at=now() WHERE id=:id', [':id' => $account])->execute();
        self::assertSame([$account], $ids([$person]));
        $this->db->createCommand("UPDATE core.accounts SET status='disabled' WHERE id=:id", [':id' => $account])->execute();
        self::assertSame([$neighbor], $ids([$person, $other]));
    }

    public function testActiveAccountOnlyMatchesTheRequestedIdAndRequiresCurrentStatus(): void
    {
        [, $person, $account] = $this->admin();
        $this->admin();
        $read = function (?string $id): array {
            $accounts = AccountReadProjection::activeAccount($id);
            return $this->db->createCommand($accounts->sql, $accounts->params)->queryAll();
        };
        self::assertSame([], $read(null));
        self::assertSame([['id' => $account, 'person_id' => $person]], $read($account));
        foreach (['disabled_at = now()', 'archived_at = now()', "status = 'disabled'"] as $mutation) {
            $tx = $this->db->beginTransaction();
            try {
                $this->db->createCommand("UPDATE core.accounts SET {$mutation} WHERE id=:id", [':id' => $account])->execute();
                self::assertSame([], $read($account));
            } finally {
                $tx->rollBack();
            }
        }
    }
}
