<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

use ControlPlane\Identity\Domain\EmailPolicy;
use ControlPlane\Identity\Domain\PasswordPolicy;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\RateLimitExceeded;
use ControlPlane\Identity\Security\TokenCodec;
use Doctrine\DBAL\Connection;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;

final readonly class AuthService
{
    public function __construct(
        private Connection $connection,
        private UserPasswordHasherInterface $passwordHasher,
        private TokenCodec $tokens,
        private DatabaseRateLimiter $rateLimiter,
        private int $verificationTtlSeconds,
        private int $accessTokenTtlSeconds,
        private int $sessionTtlSeconds,
        private LoggerInterface $logger = new NullLogger(),
    ) {
    }

    /** @return array{user_id: string, verification_token: string} */
    public function register(string $emailInput, string $ip, string $correlationId, ?string $locale = null): array
    {
        $this->rateLimiter->consume('auth.register.ip', $ip, 5, 3600);
        $email = EmailPolicy::normalize($emailInput);
        $userId = Uuid::v7()->toRfc4122();
        $principal = new ControlUserPrincipal($userId, $email['normalized'], '');
        // A per-request random credential keeps hashing costs uniform without accepting a password before verification.
        $passwordHash = $this->passwordHasher->hashPassword($principal, $this->tokens->randomToken());

        $verificationToken = $this->connection->transactional(
            function (Connection $connection) use ($userId, $email, $passwordHash, $correlationId, $locale): ?string {
                $created = $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.control_users
 (id, email, email_normalized, password_hash, status)
VALUES (?, ?, ?, ?, 'pending_verification')
ON CONFLICT (email_normalized) DO NOTHING
SQL, [$userId, $email['email'], $email['normalized'], $passwordHash]);
                if ($created === 0) {
                    return null;
                }
                $verificationId = Uuid::v7()->toRfc4122();
                $verificationToken = $this->tokens->verificationToken($verificationId);
                $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.control_user_email_verifications (id, control_user_id, token_hash, expires_at)
VALUES (?, ?, decode(?, 'hex'), now() + (? * interval '1 second'))
SQL, [$verificationId, $userId, $this->tokens->hash($verificationToken), $this->verificationTtlSeconds]);
                $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.audit_events
 (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome)
VALUES ('control_user', ?, 'control_user.registered', 'control_user', ?, ?, 'success')
SQL, [$userId, $userId, $correlationId]);
                $payload = ['user_id' => $userId, 'verification_id' => $verificationId];
                if ($locale !== null && trim($locale) !== '') {
                    $payload['locale'] = $locale;
                }
                $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload)
VALUES ('control_user.email_verification_requested', 'control_user', ?, ?::jsonb)
SQL, [$userId, json_encode($payload, JSON_THROW_ON_ERROR)]);
                return $verificationToken;
            },
        );
        if ($verificationToken === null) {
            $this->notifyExistingOwner($email['normalized'], $correlationId, $locale);
            // UUIDv7 carries its creation time. An ID created after hashing would reveal an existing account.
            throw new AuthFailure('email_unavailable', 'The email cannot be registered.', $userId);
        }

        return ['user_id' => $userId, 'verification_token' => $verificationToken];
    }

    /** Neither notification failures nor the private mailbox limit may change the public response. */
    private function notifyExistingOwner(string $email, string $correlationId, ?string $locale): void
    {
        try {
            $this->connection->transactional(function (Connection $db) use ($email, $locale): void {
                $owner = $db->fetchOne(
                    "SELECT id FROM commercial.control_users WHERE email_normalized = ?
                     AND status = 'active' AND email_verified_at IS NOT NULL AND archived_at IS NULL FOR SHARE",
                    [$email],
                );
                if (!is_string($owner)) {
                    return;
                }
                $this->rateLimiter->consume('auth.register.notice', $email, 3, 3600);
                $payload = ['user_id' => $owner, 'locale' => str_starts_with(strtolower((string) $locale), 'ru') ? 'ru' : 'en'];
                $db->executeStatement(
                    "INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload)
                     VALUES ('control_user.registration_attempted', 'control_user', ?, ?::jsonb)",
                    [$owner, json_encode($payload, JSON_THROW_ON_ERROR)],
                );
            });
        } catch (RateLimitExceeded) {
            return;
        } catch (\Throwable $failure) {
            try {
                $this->logger->error('Could not queue a registration security notice.', [
                    'correlation_id' => $correlationId,
                    'exception_class' => $failure::class,
                ]);
            } catch (\Throwable) {
                // A logging outage must not turn a duplicate registration into an account oracle.
            }
        }
    }

    public function resendVerification(string $emailInput, string $ip, string $correlationId, ?string $locale = null): ?string
    {
        $email = EmailPolicy::normalize($emailInput);
        $this->rateLimiter->consume('auth.verify_resend.ip', $ip, 5, 3600);
        $this->rateLimiter->consume('auth.verify_resend.identity', $email['normalized'], 3, 3600);

        return $this->connection->transactional(function (Connection $connection) use ($email, $correlationId, $locale): ?string {
            $user = $connection->fetchAssociative('SELECT id, email, status FROM commercial.control_users WHERE email_normalized = ? AND archived_at IS NULL FOR UPDATE', [$email['normalized']]);
            if ($user === false || $user['status'] !== 'pending_verification' || !is_string($user['id']) || !is_string($user['email'])) {
                return null;
            }
            $connection->executeStatement('UPDATE commercial.control_user_email_verifications SET invalidated_at = now() WHERE control_user_id = ? AND consumed_at IS NULL AND invalidated_at IS NULL', [$user['id']]);
            $verificationId = Uuid::v7()->toRfc4122();
            $token = $this->tokens->verificationToken($verificationId);
            $connection->executeStatement("INSERT INTO commercial.control_user_email_verifications (id, control_user_id, token_hash, expires_at) VALUES (?, ?, decode(?, 'hex'), now() + (? * interval '1 second'))", [$verificationId, $user['id'], $this->tokens->hash($token), $this->verificationTtlSeconds]);
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('control_user', ?, 'control_user.email_verification_requested', 'control_user', ?, ?, 'success')", [$user['id'], $user['id'], $correlationId]);
            $payload = ['user_id' => $user['id'], 'verification_id' => $verificationId];
            if ($locale !== null && trim($locale) !== '') {
                $payload['locale'] = $locale;
            }
            $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('control_user.email_verification_requested', 'control_user', ?, ?::jsonb)", [$user['id'], json_encode($payload, JSON_THROW_ON_ERROR)]);

            return $token;
        });
    }

    public function verifyEmail(
        #[\SensitiveParameter] string $token,
        #[\SensitiveParameter] string $password,
        string $correlationId,
    ): string
    {
        try {
            $this->tokens->validateVerificationToken($token);
        } catch (\InvalidArgumentException|\DomainException) {
            throw new AuthFailure('verification_invalid', 'Verification token is invalid, expired, or already used.');
        }

        PasswordPolicy::validate($password);
        /** @var array{status: string, user_id?: string} $result */
        $result = $this->connection->transactional(function (Connection $connection) use ($token, $password, $correlationId): array {
            // Match resend's lock order. Read the current link state only after acquiring the user.
            $hash = $this->tokens->hash($token);
            $user = $connection->fetchAssociative(<<<'SQL'
SELECT u.id, u.status, u.email_normalized
FROM commercial.control_users u
JOIN commercial.control_user_email_verifications v ON v.control_user_id = u.id
WHERE v.token_hash = decode(?, 'hex') AND u.archived_at IS NULL
FOR UPDATE OF u
SQL, [$hash]);
            if ($user === false || !is_string($user['id'])) {
                return ['status' => 'invalid'];
            }
            $userId = $user['id'];
            $verification = $connection->fetchAssociative(<<<'SQL'
SELECT id, (expires_at <= clock_timestamp())::int AS expired, consumed_at, invalidated_at
FROM commercial.control_user_email_verifications
WHERE control_user_id = ? AND token_hash = decode(?, 'hex')
FOR UPDATE
SQL, [$userId, $hash]);
            if ($verification === false) {
                return ['status' => 'invalid'];
            }
            if ($verification['consumed_at'] !== null) {
                return ['status' => 'used'];
            }
            if ($verification['invalidated_at'] !== null) {
                return ['status' => 'invalid'];
            }
            if ((int) $verification['expired'] === 1) {
                return ['status' => 'expired'];
            }
            if ($user['status'] !== 'pending_verification' || !is_string($user['email_normalized'])) {
                return ['status' => 'invalid'];
            }
            // Only the holder of this link can choose the login password, including for pre-upgrade accounts.
            $principal = new ControlUserPrincipal($userId, $user['email_normalized'], '');
            $passwordHash = $this->passwordHasher->hashPassword($principal, $password);
            $consumed = $connection->executeStatement(<<<'SQL'
UPDATE commercial.control_user_email_verifications
SET consumed_at = clock_timestamp()
WHERE id = ? AND expires_at > clock_timestamp()
SQL, [$verification['id']]);
            if ($consumed !== 1) {
                return ['status' => 'expired'];
            }
            $connection->executeStatement(<<<'SQL'
UPDATE commercial.control_users
SET status = 'active', email_verified_at = now(), password_hash = ?, password_changed_at = now(), updated_at = now()
WHERE id = ?
SQL, [$passwordHash, $userId]);
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('control_user', ?, 'control_user.email_verified', 'control_user', ?, ?, 'success')", [$userId, $userId, $correlationId]);
            $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('control_user.email_verified', 'control_user', ?, jsonb_build_object('user_id', ?::text))", [$userId, $userId]);

            return ['status' => 'ok', 'user_id' => $userId];
        });
        if ($result['status'] !== 'ok' || !isset($result['user_id'])) {
            throw new AuthFailure('verification_' . $result['status'], 'Verification token is invalid, expired, or already used.');
        }

        return $result['user_id'];
    }

    /** @return array{access_token: string, refresh_token: string, access_expires_in: int, session_expires_in: int} */
    public function refresh(string $refreshToken, string $ip, string $userAgent, string $correlationId): array
    {
        if ($refreshToken === '' || strlen($refreshToken) > 200) {
            throw new AuthFailure('invalid_refresh_token');
        }
        $this->rateLimiter->consume('auth.refresh.ip', $ip, 60, 300);
        $hash = $this->tokens->hash($refreshToken);

        /** @var array{status: string, access_token?: string, refresh_token?: string, access_expires_in?: int, session_expires_in?: int} $result */
        $result = $this->connection->transactional(function (Connection $connection) use ($hash, $ip, $userAgent, $correlationId): array {
            $session = $connection->fetchAssociative(<<<'SQL'
SELECT s.*, u.email_normalized, u.status AS user_status,
       (s.expires_at <= now())::int AS is_expired
FROM commercial.control_sessions s
JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE s.refresh_token_hash = decode(?, 'hex') AND u.archived_at IS NULL
FOR UPDATE OF s, u
SQL, [$hash]);
            $reused = false;
            if ($session === false) {
                $session = $connection->fetchAssociative(<<<'SQL'
SELECT s.*, u.email_normalized, u.status AS user_status,
       (s.expires_at <= now())::int AS is_expired
FROM commercial.control_session_refresh_history h
JOIN commercial.control_sessions s ON s.id = h.control_session_id
JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE h.token_hash = decode(?, 'hex') AND u.archived_at IS NULL
FOR UPDATE OF s, u
SQL, [$hash]);
                $reused = $session !== false;
            }
            if ($session === false || !is_string($session['id'])) {
                return ['status' => 'invalid'];
            }
            if ($reused) {
                $connection->executeStatement("UPDATE commercial.control_sessions SET revoked_at = COALESCE(revoked_at, now()), revoke_reason = COALESCE(revoke_reason, 'refresh_reuse') WHERE id = ?", [$session['id']]);
                $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('control_user', ?, 'control_session.refresh_reuse', 'control_session', ?, ?, 'denied')", [$session['control_user_id'], $session['id'], $correlationId]);

                return ['status' => 'reused'];
            }
            if ($session['revoked_at'] !== null || $session['user_status'] !== 'active') {
                return ['status' => 'revoked'];
            }
            if ((int) ($session['is_expired'] ?? 0) === 1 || strtotime((string) $session['expires_at']) <= time()) {
                $connection->executeStatement("UPDATE commercial.control_sessions SET revoked_at = now(), revoke_reason = 'expired' WHERE id = ?", [$session['id']]);

                return ['status' => 'expired'];
            }
            $accessToken = $this->tokens->randomToken();
            $newRefreshToken = $this->tokens->randomToken();
            $connection->executeStatement('INSERT INTO commercial.control_session_refresh_history (token_hash, control_session_id) SELECT refresh_token_hash, id FROM commercial.control_sessions WHERE id = ? ON CONFLICT (token_hash) DO NOTHING', [$session['id']]);
            $remaining = $connection->fetchAssociative(<<<'SQL'
UPDATE commercial.control_sessions
SET previous_refresh_token_hash = refresh_token_hash,
    refresh_token_hash = decode(?, 'hex'), access_token_hash = decode(?, 'hex'),
    access_expires_at = LEAST(expires_at, now() + (? * interval '1 second')), generation = generation + 1,
    rotated_at = now(), last_used_at = now(), ip_hash = decode(?, 'hex'), user_agent = ?
WHERE id = ?
RETURNING floor(extract(epoch FROM access_expires_at - now()))::int AS access_seconds,
          floor(extract(epoch FROM expires_at - now()))::int AS session_seconds
SQL, [$this->tokens->hash($newRefreshToken), $this->tokens->hash($accessToken), $this->accessTokenTtlSeconds, $this->tokens->pseudonym($ip), mb_substr($userAgent, 0, 300), $session['id']]);
            if ($remaining === false) {
                throw new \RuntimeException('The locked session could not be refreshed.');
            }

            return [
                'status' => 'ok',
                'access_token' => $accessToken,
                'refresh_token' => $newRefreshToken,
                'access_expires_in' => (int) $remaining['access_seconds'],
                'session_expires_in' => (int) $remaining['session_seconds'],
            ];
        });
        if ($result['status'] !== 'ok' || !isset($result['access_token'], $result['refresh_token'], $result['access_expires_in'], $result['session_expires_in'])) {
            throw new AuthFailure('refresh_' . $result['status'], 'Refresh token is invalid or no longer usable.');
        }

        return [
            'access_token' => $result['access_token'],
            'refresh_token' => $result['refresh_token'],
            'access_expires_in' => $result['access_expires_in'],
            'session_expires_in' => $result['session_expires_in'],
        ];
    }

    /** Returns true only for the request that revoked this credential's session. */
    public function logout(string $accessToken, string $correlationId, bool $browser = false): bool
    {
        if ($accessToken === '' || strlen($accessToken) > 200) {
            return false;
        }
        // A refresh can rotate the bearer after the firewall checked it. Confirm
        // the current hash and lifetime in the same statement as the revocation.
        $revoked = $this->connection->executeStatement(<<<'SQL'
WITH revoked AS (
    UPDATE commercial.control_sessions
    SET revoked_at = now(), revoke_reason = 'logout'
    WHERE revoked_at IS NULL AND access_token_hash = decode(?, 'hex')
      AND (CAST(? AS integer) = 1 OR (access_expires_at > now() AND expires_at > now()))
    RETURNING id, control_user_id
)
INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome)
SELECT 'control_user', control_user_id, 'control_session.logout', 'control_session', id::text, CAST(? AS uuid), 'success' FROM revoked
SQL, [$this->accessHash($accessToken, $browser), (int) $browser, $correlationId]);

        return $revoked === 1;
    }

    /** Issue only a short-lived credential for operator endpoints, retaining the original session and MFA timestamps. */
    public function issueOperatorAccess(ControlUserPrincipal $actor, OperatorAccess $access): string
    {
        $sessionId = $actor->sessionId();
        if ($sessionId === null || !in_array(true, $access->permissions($actor->id()), true)) {
            throw new \Symfony\Component\Security\Core\Exception\AccessDeniedException('Operator authorization required.');
        }
        $this->rateLimiter->consume('auth.operator.access', $actor->id(), 30, 60);
        return $this->tokens->operatorAccessToken($sessionId);
    }

    public function authenticateAccessToken(string $accessToken, bool $browser = false, bool $operatorEndpoint = false): ControlUserPrincipal
    {
        if ($accessToken === '' || strlen($accessToken) > 200) {
            throw new AuthFailure('invalid_access_token');
        }
        if (!$browser && $operatorEndpoint && str_starts_with($accessToken, 'op1.')) {
            $credential = $this->tokens->operatorSessionId($accessToken);
            if ($credential === null) {
                throw new AuthFailure('invalid_access_token');
            }
            $predicate = 's.id = ?';
        } else {
            $credential = $this->accessHash($accessToken, $browser);
            $predicate = "s.access_token_hash = decode(?, 'hex')";
        }
        $user = $this->connection->fetchAssociative(<<<SQL
SELECT u.id, u.email_normalized, u.password_hash, u.status, s.id AS session_id,
       s.primary_authenticated_at, s.mfa_authenticated_at
FROM commercial.control_sessions s
JOIN commercial.control_users u ON u.id = s.control_user_id
WHERE {$predicate} AND s.revoked_at IS NULL
  AND u.email_verified_at IS NOT NULL AND u.archived_at IS NULL
  AND s.access_expires_at > now() AND s.expires_at > now()
SQL, [$credential]);
        if ($user === false || $user['status'] !== 'active' || !is_string($user['id']) || !is_string($user['email_normalized']) || !is_string($user['password_hash'])) {
            throw new AuthFailure('invalid_access_token');
        }
        // Usage is an approximate activity indicator, not an authorization cache.
        // Match the bounded M2M activity update: parallel reads must not serialize
        // on a session-row write/WAL flush for every request. Revocation and both
        // expiry timestamps are still checked above on every authentication.
        $this->connection->executeStatement(<<<'SQL'
UPDATE commercial.control_sessions SET last_used_at = now()
WHERE id = ? AND revoked_at IS NULL
  AND (last_used_at IS NULL OR last_used_at < now() - interval '1 minute')
SQL, [$user['session_id']]);

        return new ControlUserPrincipal($user['id'], $user['email_normalized'], $user['password_hash'],
            is_string($user['session_id'] ?? null) ? $user['session_id'] : null,
            isset($user['primary_authenticated_at']) ? new \DateTimeImmutable((string) $user['primary_authenticated_at']) : null,
            $user['mfa_authenticated_at'] === null ? null : new \DateTimeImmutable((string) $user['mfa_authenticated_at']));
    }

    /** @return array{access_token: string, refresh_token: string, access_expires_in: int, session_expires_in: int} */
    public function issueMfaSession(string $userId, string $emailNormalized, string $ip, string $userAgent, string $correlationId, string $method, bool $browser = false): array
    {
        if (!in_array($method, ['password_totp', 'password_recovery', 'passkey_totp', 'passkey_recovery'], true)) {
            throw new \InvalidArgumentException('Invalid MFA session method.');
        }
        return $this->issueSession($userId, $emailNormalized, $ip, $userAgent, $correlationId, $method, $browser);
    }

    /** Internal application boundary: credentials were already checked and MFA was transactionally decided.
     * @return array{access_token: string, refresh_token: string, access_expires_in: int, session_expires_in: int}
     */
    public function issuePrimarySessionForAuthenticatedUser(string $userId, string $emailNormalized, string $ip, string $userAgent, string $correlationId, bool $browser, bool $passkey): array
    {
        return $this->issueSession($userId, $emailNormalized, $ip, $userAgent, $correlationId, $passkey ? 'passkey' : 'password', $browser);
    }

    /** @return array{access_token: string, refresh_token: string, access_expires_in: int, session_expires_in: int} */
    private function issueSession(string $userId, string $emailNormalized, string $ip, string $userAgent, string $correlationId, string $method = 'password', bool $browser = false): array
    {
        $accessToken = $this->tokens->randomToken();
        $refreshToken = $this->tokens->randomToken();
        $sessionId = Uuid::v7()->toRfc4122();
        $accessTtl = $browser ? $this->sessionTtlSeconds : min($this->accessTokenTtlSeconds, $this->sessionTtlSeconds);
        $refreshHash = $this->tokens->hash($browser ? 'commercial-browser-no-refresh:' . $refreshToken : $refreshToken);
        $this->connection->transactional(function (Connection $connection) use ($userId, $accessToken, $refreshHash, $ip, $userAgent, $sessionId, $correlationId, $method, $browser, $accessTtl): void {
            $connection->executeStatement(<<<'SQL'
INSERT INTO commercial.control_sessions
 (id, control_user_id, access_token_hash, refresh_token_hash, access_expires_at, expires_at, ip_hash, user_agent, authentication_method, mfa_authenticated_at)
VALUES (?, ?, decode(?, 'hex'), decode(?, 'hex'), now() + (? * interval '1 second'), now() + (? * interval '1 second'), decode(?, 'hex'), ?, ?, CASE WHEN ? IN ('password','passkey') THEN NULL ELSE now() END)
SQL, [$sessionId, $userId, $this->accessHash($accessToken, $browser), $refreshHash, $accessTtl, $this->sessionTtlSeconds, $this->tokens->pseudonym($ip), mb_substr($userAgent, 0, 300), $method, $method]);
            $updated = $connection->executeStatement(
                "UPDATE commercial.control_users SET last_login_at = now(), updated_at = now() WHERE id = ? AND status = 'active' AND archived_at IS NULL",
                [$userId],
            );
            if ($updated !== 1) {
                throw new AuthFailure('invalid_credentials', 'Invalid credentials.');
            }
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, action, resource_type, resource_id, correlation_id, outcome) VALUES ('control_user', ?, 'control_session.login', 'control_session', ?, ?, 'success')", [$userId, $sessionId, $correlationId]);
        });

        return ['access_token' => $accessToken, 'refresh_token' => $refreshToken, 'access_expires_in' => $accessTtl, 'session_expires_in' => $this->sessionTtlSeconds];
    }

    private function accessHash(string $token, bool $browser): string
    {
        return $this->tokens->hash($browser ? 'commercial-browser-session:' . $token : $token);
    }

    public function recordLoginFailure(string $emailNormalized, string $correlationId): void
    {
        $this->connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, action, resource_type, resource_id, correlation_id, outcome, metadata) VALUES ('system', 'control_session.login', 'control_user', ?, ?, 'failure', '{\"reason\":\"invalid_credentials\"}'::jsonb)", [substr($this->tokens->pseudonym($emailNormalized), 0, 64), $correlationId]);
    }
}
