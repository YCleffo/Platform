<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Centralises last-authentication-method invariant enforcement for concurrent mutations.
 *
 * Pattern (must be used INSIDE an active DB transaction):
 *  1. Caller opens a transaction.
 *  2. Calls assertCanRemoveOneMethod() which:
 *     a. Issues SELECT … FOR UPDATE NOWAIT on the account row — serialises all concurrent
 *        credential mutations for this account at the DB level.
 *     b. Re-counts usable first-factor methods while holding the row lock.
 *     c. Throws if removing one method would leave zero.
 *  3. Caller performs the mutation (revoke passkey / unlink identity / etc.).
 *  4. Transaction commits, lock is released.
 *
 * This eliminates the TOCTOU race between:
 *   - concurrent passkey revoke
 *   - concurrent external identity unlink
 *   - any future credential removal path
 *
 * All callers must share the same ConnectionInterface instance so they all
 * participate in the same PostgreSQL transaction and row-lock scope.
 */
final readonly class CredentialMutationGuard
{
    public function __construct(
        private ConnectionInterface $db,
        private AccountAuthenticationMethodsPolicy $methods,
    ) {}

    /**
     * Acquires a row-level lock on the account and re-counts usable methods.
     * Throws LastAuthenticationMethodException if removing one would leave zero.
     *
     * MUST be called inside an active DB transaction.
     * If no active transaction is present this method throws a RuntimeException.
     */
    public function assertCanRemoveOneMethod(string $accountId, ?string $providerId = null): void
    {
        if (!$this->db->getTransaction()?->isActive()) {
            throw new \RuntimeException('Credential removal requires an active transaction.');
        }

        // Row-level lock: prevents concurrent credential mutations from racing.
        // NOWAIT means if another transaction already holds the lock we fail fast
        // rather than blocking indefinitely.
        $locked = $this->db->createCommand(
            'SELECT id FROM core.accounts WHERE id = CAST(:account_id AS uuid) FOR UPDATE NOWAIT',
            [':account_id' => $accountId],
        )->queryScalar();

        if (!is_string($locked)) {
            throw $providerId === null
                ? new LastAuthenticationMethodException('Credential owner is unavailable.')
                : new ExternalIdentityLastMethodException('Credential owner is unavailable.');
        }
        if ($providerId === null) {
            $this->methods->assertCanRemovePasskey($accountId);
        } else {
            $this->methods->assertCanUnlinkIdentity($accountId, $providerId);
        }
    }
}
