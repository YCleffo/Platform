<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Account\Application\AccountReadProjection;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class AccountReadProjectionTest extends ManagedInstallationFixture
{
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
