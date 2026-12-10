<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;

final readonly class RecentAuthenticationPolicy
{
    public const string PASSWORD_CONFIRMATION = 'security_password_confirmation';

    public function __construct(
        private SessionRepository $sessions,
        private AuthRuntimePolicy $policy,
        private ClockInterface $clock,
        private AuthChallengeRepository $challenges,
    ) {}

    public function require(string $accountId, string $sessionId, bool $requireMfa = false): AuthSession
    {
        $session = $this->activeSession($accountId, $sessionId);
        if ($this->loginExpiresAt($session, $requireMfa) === null
            && ($requireMfa || $this->passwordConfirmationExpiresAt($session) === null)) {
            throw new RecentAuthenticationRequiredException();
        }
        return $session;
    }

    /** The caller must additionally verify and consume a fresh OTP in the mutation. */
    public function requireForTotpMutation(string $accountId, string $sessionId): AuthSession
    {
        $session = $this->activeSession($accountId, $sessionId);
        if ($this->loginExpiresAt($session, true) === null
            && $this->passwordConfirmationExpiresAt($session) === null) {
            throw new RecentAuthenticationRequiredException();
        }
        return $session;
    }

    public function activeSession(string $accountId, string $sessionId): AuthSession
    {
        $session = $this->sessions->findForAccount($sessionId, $accountId);
        if ($session === null || $session->revokedAt !== null
            || new DateTimeImmutable($session->expiresAt) <= $this->clock->now()) {
            throw new RecentAuthenticationRequiredException();
        }
        return $session;
    }

    public function loginExpiresAt(AuthSession $session, bool $requireMfa = false): ?DateTimeImmutable
    {
        $authenticatedAt = $requireMfa ? $session->mfaVerifiedAt : $session->createdAt;
        if ($authenticatedAt === null) {
            return null;
        }
        $expiry = (new DateTimeImmutable($authenticatedAt))->modify(sprintf('+%d seconds', $this->policy->recentAuthenticationSeconds));
        $sessionExpiry = new DateTimeImmutable($session->expiresAt);
        $expiresAt = min($expiry, $sessionExpiry);
        return $expiresAt > $this->clock->now() ? $expiresAt : null;
    }

    public function passwordConfirmationExpiresAt(AuthSession $session): ?DateTimeImmutable
    {
        $proof = $this->challenges->findActiveForTarget(
            self::PASSWORD_CONFIRMATION,
            $session->accountId,
            self::confirmationTarget($session),
        );
        if ($proof === null) {
            return null;
        }
        $expiresAt = min(new DateTimeImmutable($proof->expiresAt), new DateTimeImmutable($session->expiresAt));
        return $expiresAt > $this->clock->now() ? $expiresAt : null;
    }

    public static function confirmationTarget(AuthSession $session): string
    {
        return $session->id . ':' . $session->securityStamp;
    }
}
