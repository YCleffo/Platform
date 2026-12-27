<?php

declare(strict_types=1);

namespace App\Core\AccountSettings\Application;

/** A module that must react at once when a person changes a setting it interprets. */
interface AccountSettingsObserver
{
    /**
     * Called after the change is stored. Failures must not reach the caller.
     *
     * @param non-empty-list<string> $changedPaths
     */
    public function accountSettingsChanged(string $accountId, array $changedPaths): void;
}
