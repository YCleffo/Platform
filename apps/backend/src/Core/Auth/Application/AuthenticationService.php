<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Account\Application\AccountSecurityState;
use App\Core\Client\Domain\ClientContext;
use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Application\LocaleResolver;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;

final readonly class AuthenticationService
{
    public function __construct(
        private SessionRepository $sessions,
        private AccountSecurityRepository $accounts,
        private PermissionService $permissions,
        private SessionActivityService $activity,
        private OpaqueTokenService $tokens,
        private ClockInterface $clock,
        private LocaleResolver $localeResolver,
        private ExternalSessionVerifier $externalSessions,
    ) {}

    public function authenticateBearer(string $authorization, ClientContext $context): ?AuthenticatedIdentity
    {
        return preg_match('/\ABearer ([A-Za-z0-9_-]+)\z/', $authorization, $matches) === 1
            ? $this->authenticate($matches[1], $context)
            : null;
    }

    public function authenticate(string $rawAccessToken, ClientContext $context): ?AuthenticatedIdentity
    {
        if (!$this->tokens->hasValidFormat($rawAccessToken)) {
            return null;
        }

        $session = $this->sessions->findByTokenHashHex($this->tokens->hashHex($rawAccessToken));
        $now = $this->clock->now();
        if ($session === null || new DateTimeImmutable($session->accessExpiresAt) <= $now) {
            return null;
        }
        return $this->identity($session, $context, $now);
    }

    /**
     * Resolve the user before rotating either token. If the external issuer is
     * unavailable the existing cookie must remain usable for a retry.
     * @return array{AuthSession, AuthenticatedIdentity}|null
     */
    public function authenticateForRefresh(string $rawToken, ClientContext $context): ?array
    {
        if (!$this->tokens->hasValidFormat($rawToken)) {
            return null;
        }
        $session = $this->sessions->findByRefreshTokenHashHex($this->tokens->hashHex($rawToken));
        if ($session === null || $session->refreshTokenHashHex === null) {
            return null;
        }
        $identity = $this->identity($session, $context, $this->clock->now());
        return $identity !== null ? [$session, $identity] : null;
    }

    /** Recheck a long-lived connection without rotating tokens or recording a new HTTP visit. */
    public function sessionIsActiveFor(string $accountId, string $personId, string $sessionId): bool
    {
        return $this->validatedSessionFor($accountId, $personId, $sessionId) !== null;
    }

    /** Resolve a trusted ticket without touching the session on every byte-range request. */
    public function sessionIdentityFor(string $accountId, string $personId, string $sessionId): ?AuthenticatedIdentity
    {
        $verified = $this->validatedSessionFor($accountId, $personId, $sessionId);
        return $verified === null ? null : $this->accountIdentity($sessionId, $verified[0], $verified[1]);
    }

    /** @return array{AccountSecurityState, ?string}|null */
    private function validatedSessionFor(string $accountId, string $personId, string $sessionId): ?array
    {
        if ($accountId === '' || $personId === '' || $sessionId === '') {
            return null;
        }
        $session = $this->sessions->findForAccount($sessionId, $accountId);
        return $session === null ? null : $this->validateSession($session, $this->clock->now(), $personId);
    }

    /** @return array{AccountSecurityState, ?string}|null */
    private function validateSession(AuthSession $session, DateTimeImmutable $now, ?string $expectedPerson = null): ?array
    {
        if ($session->revokedAt !== null || new DateTimeImmutable($session->expiresAt) <= $now) {
            return null;
        }

        $account = $this->accounts->findSecurityState($session->accountId);
        if ($account === null
            || !$account->allowsHumanAuthentication($now)
            || ($expectedPerson !== null && $account->personId !== $expectedPerson)
            || !hash_equals($account->securityStamp, $session->securityStamp)
        ) {
            return null;
        }

        $subject = null;
        if ($session->externalSessionRef !== null) {
            $subject = $this->externalSessions->activeSubject($session->externalSessionRef);
            if ($subject === null) {
                return null;
            }
        }

        return [$account, $subject];
    }

    private function identity(AuthSession $session, ClientContext $context, DateTimeImmutable $now): ?AuthenticatedIdentity
    {
        $verified = $this->validateSession($session, $now);
        if ($verified === null) {
            return null;
        }
        [$account, $subject] = $verified;
        $localizedContext = $context->withLocale(LocaleContext::fromResolved(
            $this->localeResolver->resolveAuthenticated(
                $context->locale,
                $account->locale,
                $context->acceptLanguage,
            ),
        ));
        $activity = $this->activity->touch($session->id, $account->accountId, $localizedContext);
        if ($activity === null) {
            return null;
        }

        return $this->accountIdentity($session->id, $account, $subject);
    }

    private function accountIdentity(string $sessionId, AccountSecurityState $account, ?string $subject): AuthenticatedIdentity
    {
        return new AuthenticatedIdentity(
            accountId: $account->accountId,
            personId: $account->personId,
            sessionId: $sessionId,
            roles: array_map(
                static fn(object $role): string => $role->code,
                $this->permissions->getRoles($account->accountId),
            ),
            permissions: array_map(
                static fn(object $permission): string => $permission->code,
                $this->permissions->getPermissions($account->accountId),
            ),
            locale: $account->locale,
            timezone: $account->timezone,
            platformUserId: $subject,
        );
    }
}
