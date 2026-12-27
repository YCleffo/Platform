<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\AccountRepository;
use App\Core\Account\Application\RegisterPersonalAccount;
use App\Core\Client\Domain\ClientContext;
use App\Core\Security\Application\SecurityAction;
use App\Core\Security\Application\SecurityAuditCommand;
use App\Core\Security\Application\SecurityAuditService;
use App\Core\Shared\Application\ConflictException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Provider-neutral Core use cases for adapters that already verified identity.
 */
final readonly class VerifiedExternalIdentityService
{
    public function __construct(
        private AccountRepository $accounts,
        private AuthProviderRepository $providers,
        private ExternalIdentityRepository $identities,
        private AuthenticationFlowService $authenticationFlow,
        private CredentialMutationGuard $mutationGuard,
        private ExternalIdentityMutationPolicy $mutationPolicy,
        private SecurityAuditService $audit,
        private ConnectionInterface $db,
    ) {}

    public function findAccountByExternalIdentity(VerifiedExternalIdentity $verified): ?string
    {
        $provider = $this->provider($verified, false);
        return $this->identities->findByProviderSubject($provider->id, $verified->externalUserId)?->accountId;
    }

    public function linkExternalIdentity(string $accountId, VerifiedExternalIdentity $verified, string $sessionId, ClientContext $context): ExternalIdentity
    {
        if ($this->accounts->findById($accountId) === null) {
            throw new ExternalAuthenticationException('Account does not exist.');
        }
        $provider = $this->mutableProvider($verified);
        $this->mutationPolicy->requireRecent($accountId, $sessionId, $context);

        return $this->db->transaction(function () use ($accountId, $verified, $provider, $context): ExternalIdentity {
            $existing = $this->identities->findByProviderSubject($provider->id, $verified->externalUserId);
            if ($existing !== null) {
                if ($existing->accountId !== $accountId) {
                    throw new ConflictException('External identity is already linked to another account.');
                }
                return $existing;
            }
            if ($this->identities->findByAccountProvider($accountId, $provider->id) !== null) {
                throw new ConflictException('An identity for this provider is already linked to this account.');
            }

            // The existing storage also supports legacy OIDC profile snapshots.
            // Mini-app identities persist only the verified stable subject.
            try {
                $identity = $this->storeBinding($accountId, $provider, $verified, $context);
            } catch (ConflictException $exception) {
                // The unique index is authoritative under concurrent linking. A
                // second caller that requested the same owner observes success.
                $identity = $this->identities->findByProviderSubject($provider->id, $verified->externalUserId);
                if ($identity === null || $identity->accountId !== $accountId) {
                    if ($identity === null && $this->identities->findByAccountProvider($accountId, $provider->id) !== null) {
                        throw new ConflictException('An identity for this provider is already linked to this account.', previous: $exception);
                    }
                    throw new ConflictException('External identity is already linked to another account.', previous: $exception);
                }
                return $identity;
            }
            $this->mutationPolicy->notifyLinked($accountId, $context);
            return $identity;
        });
    }

    public function unlinkExternalIdentity(string $accountId, VerifiedExternalIdentity $verified, string $sessionId, ClientContext $context): void
    {
        $provider = $this->mutableProvider($verified);
        $this->mutationPolicy->requireRecent($accountId, $sessionId, $context);
        $identity = $this->identities->findByProviderSubject($provider->id, $verified->externalUserId);
        if ($identity === null || $identity->accountId !== $accountId) {
            throw new ExternalAuthenticationException('External identity is not linked to this account.');
        }

        $this->db->transaction(function () use ($accountId, $provider, $identity, $context): void {
            try {
                $this->mutationGuard->assertCanRemoveOneMethod($accountId, $provider->id);
            } catch (LastAuthenticationMethodException $exception) {
                throw new ExternalIdentityLastMethodException(
                    'Cannot unlink the last usable authentication method.',
                    $exception->getCode(),
                    $exception,
                );
            }
            if ($this->identities->unlink($accountId, $provider->id, $identity->id) === null) {
                throw new ExternalAuthenticationException('External identity could not be unlinked.');
            }
            $this->audit->record(new SecurityAuditCommand(
                action: SecurityAction::EXTERNAL_IDENTITY_UNLINKED,
                actorAccountId: $accountId,
                resourceType: 'core.auth_external_identity',
                resourceId: $identity->id,
                requestId: $context->requestId,
                ipAddress: $context->ipAddress,
                userAgent: $context->userAgent,
                metadata: ['provider' => $provider->code],
            ));
            $this->mutationPolicy->notifyUnlinked($accountId, $context);
        });
    }

    private function storeBinding(
        string $accountId,
        AuthProvider $provider,
        VerifiedExternalIdentity $verified,
        ClientContext $context,
    ): ExternalIdentity {
        $identity = $this->identities->link(
            $accountId,
            $provider->id,
            new ExternalIdentityProfile($verified->externalUserId, null, false, null, null, []),
        );
        $this->audit->record(new SecurityAuditCommand(
            action: SecurityAction::EXTERNAL_IDENTITY_LINKED,
            actorAccountId: $accountId,
            resourceType: 'core.auth_external_identity',
            resourceId: $identity->id,
            requestId: $context->requestId,
            ipAddress: $context->ipAddress,
            userAgent: $context->userAgent,
            metadata: ['provider' => $provider->code],
        ));
        return $identity;
    }

    public function signInOrRegister(
        VerifiedExternalIdentity $verified,
        ClientContext $context,
        RegisterPersonalAccount $registration,
        string $sessionReference,
    ): AuthenticationFlowResult {
        $provider = $this->provider($verified, true);
        if ($provider->protocol !== 'workspace' || $verified->provider !== 'platform' || $sessionReference === '') {
            throw new ExternalAuthenticationException();
        }
        return $this->db->transaction(function () use ($provider, $verified, $context, $registration, $sessionReference): AuthenticationFlowResult {
            // Serialize simultaneous first visits from different tabs before creating a Person or membership.
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:binding, 0))',
                [':binding' => $provider->id . ':' . $verified->externalUserId],
            )->queryScalar();
            if ($this->identities->findByProviderSubject($provider->id, $verified->externalUserId) === null) {
                if (!$provider->allowRegistration) {
                    throw new ExternalAuthenticationException();
                }
                $accountId = $registration->create($context);
                $this->storeBinding($accountId, $provider, $verified, $context);
            }
            return $this->authenticateVerified($verified, $provider, $context, $sessionReference);
        });
    }

    public function authenticate(VerifiedExternalIdentity $verified, ClientContext $context): AuthenticationFlowResult
    {
        $provider = $this->provider($verified, true);
        if ($provider->protocol === 'workspace') {
            throw new ExternalAuthenticationException();
        }
        return $this->authenticateVerified($verified, $provider, $context, null);
    }

    private function authenticateVerified(
        VerifiedExternalIdentity $verified,
        AuthProvider $provider,
        ClientContext $context,
        ?string $sessionReference,
    ): AuthenticationFlowResult {
        $identity = $this->identities->findByProviderSubject($provider->id, $verified->externalUserId);
        if ($identity === null) {
            $this->audit->record(new SecurityAuditCommand(
                action: SecurityAction::EXTERNAL_LOGIN_FAILED,
                actorAccountId: null,
                requestId: $context->requestId,
                ipAddress: $context->ipAddress,
                userAgent: $context->userAgent,
                success: false,
                errorCode: 'external_identity_not_linked',
                metadata: ['provider' => $provider->code],
            ));
            throw new ExternalAuthenticationException();
        }

        return $this->db->transaction(function () use ($identity, $provider, $context, $sessionReference): AuthenticationFlowResult {
            $updated = $this->identities->markUsed($identity->id) ?? $identity;
            $result = $this->authenticationFlow->completeFirstFactor(
                $updated->accountId,
                $sessionReference === null ? AuthenticationMethod::EXTERNAL : AuthenticationMethod::WORKSPACE,
                $context,
                $sessionReference,
            );
            $this->audit->record(new SecurityAuditCommand(
                action: SecurityAction::EXTERNAL_LOGIN_SUCCEEDED,
                actorAccountId: $updated->accountId,
                resourceType: 'core.auth_external_identity',
                resourceId: $updated->id,
                requestId: $context->requestId,
                ipAddress: $context->ipAddress,
                userAgent: $context->userAgent,
                metadata: ['provider' => $provider->code],
            ));
            return $result;
        });
    }

    private function mutableProvider(VerifiedExternalIdentity $verified): AuthProvider
    {
        $provider = $this->provider($verified, false);
        if ($provider->protocol === 'workspace') {
            throw new ExternalAuthenticationException('Workspace identities are bound during verified sign-in.');
        }
        return $provider;
    }

    private function provider(VerifiedExternalIdentity $verified, bool $forLogin): AuthProvider
    {
        $provider = $this->providers->findByCode($verified->provider);
        if ($provider === null || !$provider->enabled || ($forLogin && !$provider->allowLogin)) {
            throw new ExternalAuthenticationException('External provider is unavailable.');
        }
        return $provider;
    }
}
