<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

/** Narrow account reads for authorized consumers joining their own rows in the same snapshot. */
final readonly class AccountReadProjection
{
    private const string ACTIVE = "a.status = 'active' AND a.archived_at IS NULL AND a.disabled_at IS NULL";

    /** @param array<non-empty-string,string|null> $params */
    private function __construct(public string $sql, public array $params) {}

    /** Null selects no account. A login lock does not change the account status. */
    public static function activeAccount(?string $accountId): self
    {
        return new self(
            'SELECT a.id, a.person_id FROM core.accounts a
             WHERE a.id = CAST(:activeAccountId AS uuid) AND ' . self::ACTIVE,
            [':activeAccountId' => $accountId],
        );
    }
}
