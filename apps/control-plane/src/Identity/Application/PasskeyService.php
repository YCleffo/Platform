<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Application;

use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\PasskeyCeremony;
use ControlPlane\Identity\Security\TokenCodec;
use Doctrine\DBAL\Connection;
use ParagonIE\ConstantTime\Base64UrlSafe;
use Symfony\Component\Uid\Uuid;

final readonly class PasskeyService
{
    private const REGISTER = 'passkey_register';
    private const LOGIN = 'passkey_login';

    public function __construct(
        private Connection $db,
        private AuthSecurityService $auth,
        private PasskeyCeremony $ceremony,
        private DatabaseRateLimiter $limits,
        private TokenCodec $tokens,
        private int $ttl,
    ) {}

    /** @return list<array<string,mixed>> */
    public function list(ControlUserPrincipal $user): array
    {
        $rows = $this->db->fetchAllAssociative('SELECT id, label, credential, created_at, last_used_at FROM commercial.control_user_passkeys WHERE control_user_id=? AND revoked_at IS NULL ORDER BY created_at DESC, id', [$user->id()]);
        return array_map($this->summary(...), $rows);
    }

    public function start(?ControlUserPrincipal $user, ?string $origin, string $ip, string $agent, bool $browser = true): string
    {
        $this->ceremony->requireOrigin($origin);
        $kind = $user === null ? self::LOGIN : self::REGISTER;
        $this->limits->consume('auth.'.$kind.'.start', $user?->id() ?? $ip, 30, 300);
        return $this->db->transactional(function (Connection $db) use ($user, $agent, $kind, $browser): string {
            $excluded = [];
            if ($user !== null) {
                $this->requireMutation($user);
                $ids = $db->fetchFirstColumn("SELECT credential->>'publicKeyCredentialId' FROM commercial.control_user_passkeys WHERE control_user_id=? AND revoked_at IS NULL", [$user->id()]);
                foreach ($ids as $id) {
                    $excluded[] = (string) $id;
                }
            }
            $challenge = random_bytes(32);
            $db->executeStatement(<<<'SQL'
INSERT INTO commercial.control_auth_challenges (control_user_id, token_hash, kind, expires_at)
VALUES (?, decode(?, 'hex'), ?, now() + (? * interval '1 second'))
SQL, [$user?->id(), $this->digest($challenge, $user, $agent, $browser), $kind, $this->ttl]);
            return $this->ceremony->options($challenge, $this->ttl, $user?->id(), $excluded);
        });
    }

    /** @param array<string,mixed> $credential
     * @return array<string,mixed>
     */
    public function register(ControlUserPrincipal $user, ?string $origin, string $agent, array $credential, ?string $label, string $correlation, string $locale = 'en'): array
    {
        $this->ceremony->requireOrigin($origin);
        $this->limits->consume('auth.passkey.register', $user->id(), 15, 300);
        $label = $this->label($label);
        $key = $this->ceremony->parse($credential, true);
        return $this->db->transactional(function (Connection $db) use ($user, $agent, $key, $label, $correlation, $locale): array {
            $this->requireMutation($user);
            $this->consume($key->response->clientDataJSON->challenge, $user, $agent);
            $record = $this->ceremony->register($key, $user->id(), $this->ttl);
            $row = $db->fetchAssociative(<<<'SQL'
INSERT INTO commercial.control_user_passkeys (control_user_id, label, credential)
VALUES (?, ?, ?::jsonb) ON CONFLICT DO NOTHING RETURNING *
SQL, [$user->id(), $label, $record]);
            if (!$row) {
                throw new AuthFailure('passkey_exists');
            }
            $this->auth->recordPasskeyEvent($user->id(), (string) $row['id'], 'registered', $correlation, $locale);
            return $this->summary($row);
        });
    }

    /** @param array<string,mixed> $credential
     * @return array<string,mixed>
     */
    public function login(?string $origin, string $ip, string $agent, array $credential, string $correlation, bool $browser = true): array
    {
        $this->ceremony->requireOrigin($origin);
        $this->limits->consume('auth.login.ip', $ip, 30, 300);
        $key = $this->ceremony->parse($credential, false);
        return $this->db->transactional(function (Connection $db) use ($key, $ip, $agent, $correlation, $browser): array {
            $this->consume($key->response->clientDataJSON->challenge, null, $agent, $browser);
            // Take the account lock first, just as in revocation and password login.
            $owner = $db->fetchAssociative(<<<'SQL'
SELECT u.id, u.email_normalized, k.id AS passkey_id
FROM commercial.control_user_passkeys k JOIN commercial.control_users u ON u.id=k.control_user_id
WHERE k.credential->>'publicKeyCredentialId'=? AND k.revoked_at IS NULL AND u.status='active' AND u.archived_at IS NULL
FOR UPDATE OF u
SQL, [Base64UrlSafe::encodeUnpadded($key->rawId)]);
            if ($owner === false) {
                throw new AuthFailure('invalid_credentials');
            }
            $userId = (string) $owner['id'];
            $id = (string) $owner['passkey_id'];
            $stored = $db->fetchOne('SELECT credential FROM commercial.control_user_passkeys WHERE id=? AND control_user_id=? AND revoked_at IS NULL FOR UPDATE', [$id, $userId]);
            if (!is_string($stored)) {
                throw new AuthFailure('invalid_credentials');
            }
            $updated = $this->ceremony->authenticate($key, $userId, $stored, $this->ttl);
            $db->executeStatement('UPDATE commercial.control_user_passkeys SET credential=?::jsonb, last_used_at=now() WHERE id=?', [$updated, $id]);
            $this->auth->recordPasskeyEvent($userId, $id, 'verified', $correlation);
            return $this->auth->finishPrimaryLogin($userId, (string) $owner['email_normalized'], $ip, $agent, $correlation, $browser, $id);
        });
    }

    /** @return array<string,mixed> */
    public function rename(ControlUserPrincipal $user, string $id, ?string $label, string $correlation): array
    {
        $this->limits->consume('auth.passkey.manage', $user->id(), 30, 300);
        return $this->db->transactional(function (Connection $db) use ($user, $id, $label, $correlation): array {
            $this->requireMutation($user);
            $row = Uuid::isValid($id) ? $db->fetchAssociative(
                'UPDATE commercial.control_user_passkeys SET label=? WHERE control_user_id=? AND id=? AND revoked_at IS NULL RETURNING *',
                [$this->label($label), $user->id(), $id],
            ) : false;
            if ($row === false) {
                throw new AuthFailure('passkey_not_found');
            }
            $this->auth->recordPasskeyEvent($user->id(), $id, 'renamed', $correlation);
            return $this->summary($row);
        });
    }

    public function revoke(ControlUserPrincipal $user, string $id, string $correlation, string $locale = 'en'): void
    {
        $this->limits->consume('auth.passkey.manage', $user->id(), 30, 300);
        $this->db->transactional(function (Connection $db) use ($user, $id, $correlation, $locale): void {
            $this->requireMutation($user);
            if (!Uuid::isValid($id) || $db->executeStatement(
                'UPDATE commercial.control_user_passkeys SET revoked_at=now() WHERE control_user_id=? AND id=? AND revoked_at IS NULL',
                [$user->id(), $id],
            ) !== 1) {
                throw new AuthFailure('passkey_not_found');
            }
            $db->executeStatement('UPDATE commercial.control_auth_challenges SET invalidated_at=now() WHERE passkey_id=? AND consumed_at IS NULL AND invalidated_at IS NULL', [$id]);
            $this->auth->recordPasskeyEvent($user->id(), $id, 'revoked', $correlation, $locale);
        });
    }

    private function requireMutation(ControlUserPrincipal $user): void
    {
        $active = $this->db->fetchOne("SELECT 1 FROM commercial.control_users WHERE id=? AND status='active' AND archived_at IS NULL FOR UPDATE", [$user->id()]);
        if (!$active || !$this->db->fetchOne(<<<'SQL'
SELECT 1 FROM commercial.control_sessions WHERE id=? AND control_user_id=? AND revoked_at IS NULL
 AND access_expires_at > clock_timestamp() AND expires_at > clock_timestamp() FOR UPDATE
SQL, [$user->sessionId(), $user->id()])) {
            throw new AuthFailure('invalid_access_token');
        }
        if ($this->auth->mfaStatus($user)['enabled']) {
            $this->auth->requireSensitiveMfa($user);
        } else {
            $this->auth->requireRecentPrimary($user);
        }
    }

    private function digest(string $challenge, ?ControlUserPrincipal $user, string $agent, bool $browser): string
    {
        $binding = $user === null ? ($browser ? 'browser' : 'bearer') : 'register:'.$user->sessionId();
        return $this->tokens->hash('webauthn:'.$binding.':'.hash('sha256', $agent).':'.$challenge);
    }

    private function consume(string $challenge, ?ControlUserPrincipal $user, string $agent, bool $browser = true): void
    {
        $count = $this->db->executeStatement(<<<'SQL'
UPDATE commercial.control_auth_challenges SET consumed_at=clock_timestamp()
WHERE kind=? AND token_hash=decode(?, 'hex') AND control_user_id IS NOT DISTINCT FROM ?::uuid
 AND expires_at > clock_timestamp() AND consumed_at IS NULL AND invalidated_at IS NULL
SQL, [$user === null ? self::LOGIN : self::REGISTER, $this->digest($challenge, $user, $agent, $browser), $user?->id()]);
        if ($count !== 1) {
            throw new AuthFailure($user === null ? 'invalid_credentials' : 'passkey_invalid');
        }
    }

    private function label(?string $label): ?string
    {
        $label = trim($label ?? '');
        if (mb_strlen($label) > 160 || preg_match('/[[:cntrl:]]/u', $label)) {
            throw new AuthFailure('passkey_invalid');
        }
        return $label === '' ? null : $label;
    }

    /** @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private function summary(array $row): array
    {
        $record = json_decode((string) $row['credential'], true, 64, JSON_THROW_ON_ERROR);
        return [
            'id' => $row['id'], 'label' => $row['label'],
            'createdAt' => (new \DateTimeImmutable((string) $row['created_at']))->format(DATE_RFC3339),
            'lastUsedAt' => $row['last_used_at'] === null ? null : (new \DateTimeImmutable((string) $row['last_used_at']))->format(DATE_RFC3339),
            'transports' => $record['transports'], 'backupEligible' => (bool) ($record['backupEligible'] ?? false),
            'backupState' => (bool) ($record['backupStatus'] ?? false),
        ];
    }
}
