<?php

declare(strict_types=1);

namespace App\Core\Account\Application;

interface AccountRepository
{
    public function findPage(int $limit, int $offset, string $search = '', bool $includeStatusCounts = false): AccountPage;

    public function findById(string $id): ?AccountView;

    /** Lock the person in the current transaction and reject any previously created account. */
    public function lockForFirstAccount(string $personId): bool;

    public function create(CreateAccountCommand $command): AccountView;
}
