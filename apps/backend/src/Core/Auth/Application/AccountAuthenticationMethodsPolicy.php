<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

final readonly class AccountAuthenticationMethodsPolicy
{
    public function __construct(
        private PasswordCredentialRepository $passwords,
        private ExternalIdentityRepository $identities,
        private PasskeyRepository $passkeys,
    ) {}

    public function countUsableMethods(string $accountId, ?string $exceptProviderId = null): int
    {
        $count = 0;
        if ($this->passwords->findByAccountId($accountId) !== null) {
            ++$count;
        }
        $count += $this->identities->countByAccount($accountId, $exceptProviderId);
        $count += $this->passkeys->countActiveByAccountId($accountId);

        return $count;
    }

    public function canRemoveMethod(string $accountId, ?string $providerId = null): bool
    {
        // Exclude the provider being unlinked. A passkey about to be revoked still counts.
        return $this->countUsableMethods($accountId, $providerId) > ($providerId === null ? 1 : 0);
    }

    public function assertCanRemovePasskey(string $accountId): void
    {
        if (!$this->canRemoveMethod($accountId)) {
            throw new LastAuthenticationMethodException('Cannot revoke the last usable authentication method.');
        }
    }

    public function assertCanUnlinkIdentity(string $accountId, string $providerId): void
    {
        if (!$this->canRemoveMethod($accountId, $providerId)) {
            throw new ExternalIdentityLastMethodException('Cannot unlink the last usable authentication method.');
        }
    }
}
