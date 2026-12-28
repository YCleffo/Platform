<?php

declare(strict_types=1);

namespace App\Education\Application;

interface StudentStorageAccess
{
    /** Hold the roster link during space or classroom session creation. @return array{personId:string,ownerAccountId:string}|null */
    public function lockOwner(string $organizationId, string $studentId): ?array;

    /** A device has its own assignment check. A personal transfer also requires an active account binding. */
    public function allowsTransfer(string $organizationId, string $studentId, ?string $accountId): bool;
}
