<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthFailure;
use ControlPlane\Identity\Application\PasskeyService;
use ControlPlane\Identity\Security\ControlUserPrincipal;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\PasskeyCeremony;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Privacy\SecurityPersonalDataContributor;
use ControlPlane\Tests\Support\ControlOpenApi;

final class PasskeyTest extends DatabaseTestCase
{
    use GeneratesTotp;

    private const ORIGIN = 'https://customer.example.test';
    private const IP = '192.0.2.96';
    private const AGENT = 'Test browser';
    private const PASSWORD = 'correct horse battery staple';

    private function keys(): PasskeyService
    {
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        return new PasskeyService(
            $this->connection, $this->authSecurityService(), new PasskeyCeremony(self::ORIGIN.'/verify-email'),
            new DatabaseRateLimiter($this->connection, $tokens), $tokens, 300,
        );
    }

    private function principal(): ControlUserPrincipal
    {
        $auth = $this->authService();
        $email = 'passkey-'.$this->uuid().'@example.test';
        $id = $this->uuid();
        $registered = $auth->register($email, self::IP, $id);
        $auth->verifyEmail($registered['verification_token'], self::PASSWORD, $id);
        $session = $this->authSecurityService()->login($email, self::PASSWORD, self::IP, self::AGENT, $id);
        return $auth->authenticateAccessToken($session['access_token']);
    }

    private function failWith(string $code, callable $operation): void
    {
        try {
            $operation();
            self::fail('Unexpected acceptance of an unauthorized operation');
        } catch (AuthFailure $failure) {
            self::assertSame($code, $failure->errorCode);
        }
    }

    public function testAnonymousAndBoundCeremoniesRequireVerificationAndCannotIssueSessionsFromMalformedInput(): void
    {
        $user = $this->principal();
        $keys = $this->keys();
        $before = $this->connection->fetchOne('SELECT count(*) FROM commercial.control_sessions WHERE control_user_id=?', [$user->id()]);
        foreach (['https://other.example.test', self::ORIGIN.':9001', null] as $origin) {
            $this->failWith('passkey_unavailable', fn() => $keys->start(null, $origin, self::IP, self::AGENT));
        }
        $registration = json_decode($keys->start($user, self::ORIGIN, self::IP, self::AGENT), true, 64, JSON_THROW_ON_ERROR);
        $login = json_decode($keys->start(null, self::ORIGIN, self::IP, self::AGENT), true, 64, JSON_THROW_ON_ERROR);
        self::assertSame('customer.example.test', $registration['rp']['id']);
        self::assertSame('required', $registration['authenticatorSelection']['userVerification']);
        self::assertSame('required', $registration['authenticatorSelection']['residentKey']);
        self::assertSame([], $registration['excludeCredentials']);
        self::assertSame('required', $login['userVerification']);
        self::assertSame([], $login['allowCredentials']);
        self::assertNotSame($registration['challenge'], $login['challenge']);
        self::assertStringStartsWith('Commercial ', $registration['user']['name']);
        self::assertNotSame($registration['user']['id'], $user->id());
        self::assertStringNotContainsString($user->getUserIdentifier(), json_encode($registration, JSON_THROW_ON_ERROR));
        $this->failWith('passkey_invalid', fn() => $keys->register($user, self::ORIGIN, self::AGENT, [], null, $this->uuid()));
        $this->failWith('invalid_credentials', fn() => $keys->login(self::ORIGIN, self::IP, self::AGENT, [], $this->uuid()));
        self::assertSame([], $keys->list($user));
        self::assertSame($before, $this->connection->fetchOne('SELECT count(*) FROM commercial.control_sessions WHERE control_user_id=?', [$user->id()]));
    }

    public function testOnlyTheActiveOwnerCanManageMetadataAndSecurityExportContainsNoKeyMaterial(): void
    {
        $owner = $this->principal();
        $other = $this->principal();
        $id = $this->metadata($owner);
        $keys = $this->keys();
        $stale = new ControlUserPrincipal($owner->id(), $owner->getUserIdentifier(), '', $owner->sessionId(), new \DateTimeImmutable('-1 hour'));
        $this->failWith('recent_authentication_required', fn() => $keys->start($stale, self::ORIGIN, self::IP, self::AGENT));
        $this->failWith('recent_authentication_required', fn() => $keys->revoke($stale, $id, $this->uuid()));
        $this->failWith('passkey_not_found', fn() => $keys->rename($other, $id, 'Other', $this->uuid()));
        $this->failWith('passkey_not_found', fn() => $keys->revoke($other, $id, $this->uuid()));
        $this->failWith('passkey_invalid', fn() => $keys->rename($owner, $id, str_repeat('a', 161), $this->uuid()));
        self::assertSame([], $keys->list($other));
        $renamed = $keys->rename($owner, $id, 'Phone', $this->uuid());
        self::assertSame('Phone', $renamed['label']);
        self::assertSame([$renamed], $keys->list($owner));
        self::assertArrayNotHasKey('credential', $renamed);
        $export = (new SecurityPersonalDataContributor($this->connection))->export($owner->id());
        self::assertSame('Phone', $export['passkeys'][0]['label']);
        self::assertArrayNotHasKey('credential', $export['passkeys'][0]);
        $sections = ControlOpenApi::read()['components']['schemas']['PersonalDataExport']['properties']['data']['properties'];
        foreach (['passkeys', 'sessions'] as $name) {
            $item = $sections['control_security']['properties'][$name]['items'];
            self::assertFalse($item['additionalProperties']);
            self::assertEqualsCanonicalizing(array_keys($export[$name][0]), $item['required']);
            self::assertEqualsCanonicalizing($item['required'], array_keys($item['properties']));
        }
        $keys->revoke($owner, $id, $this->uuid());
        self::assertSame([], $keys->list($owner));
        $this->connection->executeStatement('UPDATE commercial.control_sessions SET revoked_at=now(), revoke_reason=? WHERE id=?', ['logout', $owner->sessionId()]);
        $this->failWith('invalid_access_token', fn() => $keys->start($owner, self::ORIGIN, self::IP, self::AGENT));
    }

    public function testRevokingKeyInvalidatesMfaAndBrowserSessionCannotBeIssuedAsBearer(): void
    {
        $owner = $this->principal();
        $id = $this->metadata($owner);
        $security = $this->authSecurityService();
        $this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (control_user_id,secret_ciphertext,key_version,status,confirmed_at) VALUES (?,decode(repeat('ab',64),'hex'),'v1','active',now())", [$owner->id()]);
        $keys = $this->keys();
        $this->failWith('recent_mfa_required', fn() => $keys->start($owner, self::ORIGIN, self::IP, self::AGENT));
        $challenge = $security->finishPrimaryLogin($owner->id(), $owner->getUserIdentifier(), self::IP, self::AGENT, $this->uuid(), true, $id);
        self::assertSame('mfa_required', $challenge['status']);
        self::assertArrayNotHasKey('access_token', $challenge);
        $this->failWith('mfa_challenge_invalid', fn() => $security->verifyMfaLogin($challenge['challenge_token'], '000000', null, self::IP, self::AGENT, $this->uuid(), false));
        $this->connection->executeStatement("UPDATE commercial.control_sessions SET authentication_method='password_totp',mfa_authenticated_at=now() WHERE id=?", [$owner->sessionId()]);
        $verified = new ControlUserPrincipal($owner->id(), $owner->getUserIdentifier(), '', $owner->sessionId(), new \DateTimeImmutable(), new \DateTimeImmutable());
        $keys->revoke($verified, $id, $this->uuid());
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.control_auth_challenges WHERE passkey_id=? AND kind='mfa_login' AND invalidated_at IS NOT NULL AND consumed_at IS NULL",
            [$id],
        ));
        $this->failWith('mfa_challenge_invalid', fn() => $security->verifyMfaLogin($challenge['challenge_token'], '000000', null, self::IP, self::AGENT, $this->uuid(), true));
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.control_sessions WHERE control_user_id=?', [$owner->id()]));
    }

    public function testOperatorMfaChallengeIsBoundToBearerAndRetainsPasskeyProvenance(): void
    {
        $owner = $this->principal();
        $id = $this->metadata($owner);
        $security = $this->authSecurityService();
        $factor = $security->beginTotpSetup($owner, $this->uuid());
        $codes = $security->confirmTotpSetup($owner, $factor['factor_id'], $this->totp($factor['secret'], time()), $this->uuid());
        $challenge = $security->finishPrimaryLogin($owner->id(), $owner->getUserIdentifier(), self::IP, self::AGENT, $this->uuid(), false, $id);
        self::assertSame('mfa_required', $challenge['status']);
        self::assertArrayNotHasKey('access_token', $challenge);
        $verify = fn(bool $browser) => $security->verifyMfaLogin($challenge['challenge_token'], null, $codes[0], self::IP, self::AGENT, $this->uuid(), $browser);
        $this->failWith('mfa_challenge_invalid', fn() => $verify(true));
        $session = $verify(false);
        self::assertArrayHasKey('refresh_token', $session);
        $principal = $this->authService()->authenticateAccessToken($session['access_token']);
        self::assertSame($owner->id(), $principal->id());
        self::assertSame('passkey_recovery', $this->connection->fetchOne('SELECT authentication_method FROM commercial.control_sessions WHERE id=?', [$principal->sessionId()]));
        $this->failWith('mfa_challenge_invalid', fn() => $verify(false));
    }

    public function testRecoveryInvalidatesRegisteredCredentialsAndPendingRegistrations(): void
    {
        $principal = $this->principal();
        $keys = $this->keys();
        $id = $this->metadata($principal);
        $keys->start($principal, self::ORIGIN, self::IP, self::AGENT);
        $security = $this->authSecurityService();
        $security->requestPasswordReset($principal->getUserIdentifier(), self::IP, $this->uuid());
        $reset = $this->connection->fetchOne('SELECT id FROM commercial.control_user_password_resets WHERE control_user_id=?', [$principal->id()]);
        self::assertIsString($reset);
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $security->confirmPasswordReset($tokens->passwordResetToken($reset), 'updated correct horse battery staple', $this->uuid());
        self::assertSame(1, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.control_user_passkeys WHERE id=? AND revoked_at IS NOT NULL', [$id]));
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.control_auth_challenges WHERE control_user_id=? AND kind='passkey_register' AND invalidated_at IS NOT NULL",
            [$principal->id()],
        ));
    }

    public function testDatabaseProtectsCredentialIdentityAndSessionEvidence(): void
    {
        $owner = $this->principal();
        $id = $this->metadata($owner);
        $this->keys()->revoke($owner, $id, $this->uuid());
        $other = $this->user();
        $this->expectDatabaseRejection(fn() => $this->connection->executeStatement(
            'INSERT INTO commercial.control_user_passkeys(control_user_id, credential) SELECT ?, credential FROM commercial.control_user_passkeys WHERE id=?',
            [$other, $id],
        ));
        foreach (['', 'invalid id', str_repeat('x', 1365)] as $value) {
            $this->expectDatabaseRejection(fn() => $this->connection->executeStatement(
                "UPDATE commercial.control_user_passkeys SET credential = jsonb_set(credential, '{publicKeyCredentialId}', to_jsonb(?::text)) WHERE id=?",
                [$value, $id],
            ));
        }
        $this->expectDatabaseRejection(fn() => $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET authentication_method='passkey_totp' WHERE id=?",
            [$owner->sessionId()],
        ));
        $this->expectDatabaseRejection(fn() => $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET authentication_method='passkey',mfa_authenticated_at=now() WHERE id=?",
            [$owner->sessionId()],
        ));
    }

    /** An existing row for ownership/retention tests only. Never used as proof of authentication. */
    private function metadata(ControlUserPrincipal $owner): string
    {
        $record = json_encode([
            'publicKeyCredentialId' => bin2hex(random_bytes(32)), 'credentialPublicKey' => 'fixture',
            'userHandle' => 'fixture', 'transports' => ['internal'], 'type' => 'public-key', 'counter' => 0,
        ], JSON_THROW_ON_ERROR);
        return (string) $this->connection->fetchOne(
            'INSERT INTO commercial.control_user_passkeys(control_user_id, credential) VALUES (?,?::jsonb) RETURNING id',
            [$owner->id(), $record],
        );
    }
}
