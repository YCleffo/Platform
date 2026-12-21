<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\TokenCodec;
use Doctrine\DBAL\Connection;

final readonly class WorkspaceLogin
{
    public const TTL_SECONDS = 60;
    private const REQUEST_ID = '/\A[0-9a-f]{8}-[0-9a-f]{4}-4[0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}\z/D';

    public function __construct(
        private Connection $connection,
        private TokenCodec $tokens,
        private DatabaseRateLimiter $limiter,
    ) {
    }

    public function issue(ControlUserPrincipal $user, string $requestId, bool $native = false): string
    {
        if (preg_match(self::REQUEST_ID, $requestId) !== 1) {
            throw new \InvalidArgumentException('A UUIDv4 workspace login request identifier is required.');
        }
        $this->limiter->consume('workspace_login', $user->id(), 30, 60);
        $code = $this->tokens->randomToken();
        $written = $this->connection->executeStatement(<<<'SQL'
INSERT INTO commercial.control_auth_challenges (control_user_id, control_session_id, token_hash, kind, expires_at)
SELECT u.id, s.id, decode(?, 'hex'), 'workspace_login', now() + (? * interval '1 second')
FROM commercial.control_sessions s
JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE s.id = ? AND u.id = ? AND s.revoked_at IS NULL AND s.expires_at > now() AND s.access_expires_at > now()
  AND u.status = 'active' AND u.archived_at IS NULL AND u.email_verified_at IS NOT NULL
SQL, [$this->digest($requestId, $code, $native ? $user->id() : null), self::TTL_SECONDS, $user->sessionId(), $user->id()]);
        if ($written !== 1) {
            throw new AuthFailure('authentication_required');
        }

        return $code;
    }

    /** @return array{subject:string,reference:string}|null */
    public function redeem(string $requestId, string $code, ?string $nativeSubject = null): ?array
    {
        if (preg_match(self::REQUEST_ID, $requestId) !== 1 || !preg_match('/\A[A-Za-z0-9_-]{43}\z/D', $code)) {
            return null;
        }
        // The issuing session must still be valid at redemption, including after logout
        // or a password reset between the two requests. Only one caller can win.
        $identity = $this->connection->fetchAssociative(<<<'SQL'
UPDATE commercial.control_auth_challenges c SET consumed_at = now()
FROM commercial.control_sessions s JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE c.kind = 'workspace_login' AND c.token_hash = decode(?, 'hex')
  AND c.control_session_id = s.id AND c.control_user_id = u.id
  AND c.consumed_at IS NULL AND c.invalidated_at IS NULL AND c.expires_at > now()
  AND s.revoked_at IS NULL AND s.expires_at > now() AND s.access_expires_at > now()
  AND u.status = 'active' AND u.archived_at IS NULL AND u.email_verified_at IS NOT NULL
RETURNING u.id AS subject, s.id AS session_id
SQL, [$this->digest($requestId, $code, $nativeSubject)]);

        return $identity === false ? null : [
            'subject' => $identity['subject'],
            'reference' => $this->tokens->workspaceSessionReference($identity['session_id'], $nativeSubject !== null),
        ];
    }

    public function activeSubject(string $reference): ?string
    {
        $session = $this->tokens->workspaceSession($reference);
        if ($session === null) {
            return null;
        }
        // A native client rotates its short-lived bearer independently. The linked
        // session remains bounded by the original login's absolute lifetime and revocation.
        $subject = $this->connection->fetchOne(<<<'SQL'
SELECT u.id FROM commercial.control_sessions s
JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE s.id = ? AND s.revoked_at IS NULL AND s.expires_at > now()
  AND (s.access_expires_at > now() OR CAST(? AS integer) = 1)
  AND u.status = 'active' AND u.archived_at IS NULL AND u.email_verified_at IS NOT NULL
SQL, [$session['id'], (int) $session['native']]);

        return is_string($subject) ? $subject : null;
    }

    private function digest(string $requestId, string $code, ?string $nativeSubject): string
    {
        $purpose = $nativeSubject === null ? 'workspace-login' : 'workspace-login-native:' . $nativeSubject;
        return $this->tokens->hash($purpose . ':' . $requestId . ':' . $code);
    }
}
