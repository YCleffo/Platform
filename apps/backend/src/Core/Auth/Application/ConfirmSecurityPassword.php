<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Account\Application\AccountSecurityRepository;
use App\Core\Client\Domain\ClientContext;
use App\Core\Security\Application\IdentifierDigestService;
use App\Core\Security\Application\RateLimiterInterface;
use App\Core\Security\Application\SecurityAction;
use App\Core\Security\Application\SecurityAuditCommand;
use App\Core\Security\Application\SecurityAuditService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ConfirmSecurityPassword
{
    public function __construct(
        private RecentAuthenticationPolicy $recent,
        private AuthRuntimePolicy $policy,
        private AuthRateLimitPolicy $limits,
        private AuthChallengeRepository $challenges,
        private PasswordCredentialRepository $credentials,
        private PasswordHasherInterface $hasher,
        private AccountSecurityRepository $accounts,
        private RateLimiterInterface $rateLimiter,
        private IdentifierDigestService $digests,
        private OpaqueTokenService $tokens,
        private ClockInterface $clock,
        private SecurityAuditService $audit,
        private ConnectionInterface $db,
    ) {}

    /** @return array{passwordRequired: bool, confirmedUntil: ?string} */
    public function status(string $accountId, string $sessionId): array
    {
        $session = $this->recent->activeSession($accountId, $sessionId);
        $passwordRequired = $this->credentials->findByAccountId($accountId) !== null;
        $expires = $passwordRequired
            ? $this->recent->passwordConfirmationExpiresAt($session)
            : $this->recent->loginExpiresAt($session);
        return ['passwordRequired' => $passwordRequired, 'confirmedUntil' => $expires?->format(DATE_ATOM)];
    }

    /** @return array{passwordRequired: true, confirmedUntil: string} */
    public function confirm(
        string $accountId,
        string $sessionId,
        #[\SensitiveParameter]
        string $password,
        ClientContext $context,
    ): array {
        $session = $this->recent->activeSession($accountId, $sessionId);
        $byAccount = $this->rateLimiter->consume(
            'security-confirmation:account',
            $this->digests->digest($accountId),
            $this->limits->loginCombinedLimit,
            $this->limits->securityWindowSeconds,
        );
        $byIp = $this->rateLimiter->consume(
            'security-confirmation:ip',
            $this->digests->digest($context->ipAddress ?? 'unknown'),
            $this->limits->loginIpLimit,
            $this->limits->securityWindowSeconds,
        );
        if (!$byAccount || !$byIp) {
            throw new LoginRateLimitedException();
        }

        $account = $this->accounts->findSecurityState($accountId);
        $credential = $this->credentials->findByAccountId($accountId);
        $now = $this->clock->now();
        if ($account === null || !$account->allowsHumanAuthentication($now)
            || $account->securityStamp !== $session->securityStamp
            || $credential === null || $credential->mustChangePassword
            || !$this->hasher->verify($password, $credential->passwordHash)) {
            $this->record($accountId, $sessionId, $context, false);
            throw new PasswordChangeRejectedException();
        }

        $expires = min(
            $now->modify(sprintf('+%d seconds', $this->policy->recentAuthenticationSeconds)),
            new DateTimeImmutable($session->expiresAt),
        )->format(DATE_ATOM);
        $this->db->transaction(function () use ($accountId, $sessionId, $session, $context, $expires): void {
            $this->challenges->storeChallenge(new CreateAuthChallengeCommand(
                accountId: $accountId,
                challengeType: RecentAuthenticationPolicy::PASSWORD_CONFIRMATION,
                secretHashHex: $this->tokens->issue()->hashHex,
                targetNormalized: RecentAuthenticationPolicy::confirmationTarget($session),
                payload: [],
                maxAttempts: 1,
                expiresAt: $expires,
            ));
            $this->record($accountId, $sessionId, $context, true);
        });
        return ['passwordRequired' => true, 'confirmedUntil' => $expires];
    }

    private function record(string $accountId, string $sessionId, ClientContext $context, bool $success): void
    {
        $this->audit->record(new SecurityAuditCommand(
            action: $success ? SecurityAction::PASSWORD_CONFIRMED : SecurityAction::PASSWORD_CONFIRMATION_FAILED,
            actorAccountId: $accountId,
            resourceType: 'core.auth_session',
            resourceId: $sessionId,
            requestId: $context->requestId,
            ipAddress: $context->ipAddress,
            userAgent: $context->userAgent,
            success: $success,
            errorCode: $success ? null : 'verification_failed',
        ));
    }
}
