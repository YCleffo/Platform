<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

use App\Core\Client\Domain\ClientContext;
use App\Core\Security\Application\SecurityAuditService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;

final readonly class RefreshSession
{
    public function __construct(
        private SessionRepository $sessions,
        private AuthenticationService $authentication,
        private OpaqueTokenService $tokens,
        private AuthRuntimePolicy $policy,
        private ClockInterface $clock,
        private SecurityAuditService $securityAudit,
    ) {}

    public function execute(string $rawRefreshToken, ClientContext $context): ?AuthenticationResult
    {
        $verified = $this->authentication->authenticateForRefresh($rawRefreshToken, $context);
        if ($verified === null) {
            return null;
        }
        [$session, $identity] = $verified;
        $now = $this->clock->now();
        $pair = $this->policy->issuePair($this->tokens);
        $accessExpiresAt = $now->modify(sprintf('+%d seconds', $this->policy->accessTokenTtlSeconds));
        $absoluteExpiry = new DateTimeImmutable($session->expiresAt);
        if ($accessExpiresAt > $absoluteExpiry) {
            $accessExpiresAt = $absoluteExpiry;
        }

        $rotated = $this->sessions->rotateTokens(new RotateSessionTokensCommand(
            currentRefreshTokenHashHex: (string) $session->refreshTokenHashHex,
            newAccessTokenHashHex: $pair->accessToken->hashHex,
            newRefreshTokenHashHex: $pair->refreshToken->hashHex,
            accessExpiresAt: $accessExpiresAt->format('Y-m-d\TH:i:s\Z'),
            expectedSecurityStamp: $session->securityStamp,
        ));
        if ($rotated === null) {
            return null;
        }

        $this->securityAudit->sessionRefreshed($identity->accountId, $rotated->id, $context);

        return new AuthenticationResult(
            accessToken: $pair->accessToken->raw,
            refreshToken: $pair->refreshToken->raw,
            accessExpiresAt: $rotated->accessExpiresAt,
            sessionExpiresAt: $rotated->expiresAt,
            sessionId: $rotated->id,
            identity: $identity,
        );
    }
}
