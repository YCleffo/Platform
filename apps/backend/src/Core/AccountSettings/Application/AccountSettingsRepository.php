<?php

declare(strict_types=1);

namespace App\Core\AccountSettings\Application;

interface AccountSettingsRepository
{
    public function find(string $accountId): ?StoredAccountSettings;

    /**
     * @param list<string> $personIds
     * @return array<string,StoredAccountSettings> Settings that people have changed, by person ID.
     */
    public function findForPeople(array $personIds): array;

    /** Locks the owning account row so lazy creation is race-safe. */
    public function findForUpdate(string $accountId): ?StoredAccountSettings;

    /** @param array<string, mixed> $settings */
    public function save(string $accountId, array $settings, int $schemaVersion): void;
}
