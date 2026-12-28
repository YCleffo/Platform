<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthFailure;

final class ControlAuthTest extends DatabaseTestCase
{
    public function testActivityWritesAreBoundedWhileFirstAndStaleUsageAreRecorded(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $registered = $auth->register('activity@example.test', 'correct horse battery staple', '192.0.2.40', $correlation);
        $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
        $session = $this->authSecurityService()->login('activity@example.test', 'correct horse battery staple', '192.0.2.40', 'PHPUnit', $correlation);
        $version = fn () => $this->connection->fetchOne('SELECT ctid::text FROM commercial.control_sessions WHERE control_user_id = ?', [$registered['user_id']]);
        $initial = $version();
        self::assertIsString($initial);
        $auth->authenticateAccessToken($session['access_token']);
        $firstUse = $version();
        self::assertNotSame($initial, $firstUse);
        self::assertNotNull($this->connection->fetchOne('SELECT last_used_at FROM commercial.control_sessions WHERE control_user_id = ?', [$registered['user_id']]));
        $auth->authenticateAccessToken($session['access_token']);
        self::assertSame($firstUse, $version(), 'A fresh usage timestamp must not create another PostgreSQL row version.');
        $this->connection->executeStatement("UPDATE commercial.control_sessions SET issued_at=now()-interval '2 minutes', primary_authenticated_at=now()-interval '2 minutes', last_used_at=now()-interval '61 seconds' WHERE control_user_id=?", [$registered['user_id']]);
        $stale = $version();
        $auth->authenticateAccessToken($session['access_token']);
        self::assertNotSame($stale, $version(), 'Stale activity must be refreshed.');
        self::assertTrue($this->connection->fetchOne("SELECT last_used_at > now()-interval '1 minute' FROM commercial.control_sessions WHERE control_user_id=?", [$registered['user_id']]));
    }

    public function testRecentActivityDoesNotCacheAuthorizationAfterLogout(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $registered = $auth->register('activity-revoked@example.test', 'correct horse battery staple', '192.0.2.41', $correlation);
        $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
        $session = $this->authSecurityService()->login('activity-revoked@example.test', 'correct horse battery staple', '192.0.2.41', 'PHPUnit', $correlation);
        $auth->authenticateAccessToken($session['access_token']);
        $auth->authenticateAccessToken($session['access_token']);
        $auth->logout($session['access_token'], $correlation);
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($session['access_token']), 'invalid_access_token');
    }

    public function testRegistrationVerificationLoginRefreshAndLogoutLifecycle(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $registered = $auth->register(' User@Example.com ', 'correct horse battery staple', '192.0.2.1', $correlation);
        $row = $this->connection->fetchAssociative('SELECT email, email_normalized, password_hash, status FROM commercial.control_users WHERE id = ?', [$registered['user_id']]);
        self::assertIsArray($row);
        self::assertSame('User@Example.com', $row['email']);
        self::assertSame('user@example.com', $row['email_normalized']);
        self::assertSame('pending_verification', $row['status']);
        self::assertNotSame('correct horse battery staple', $row['password_hash']);
        self::assertSame(0, (int) $this->connection->fetchOne('SELECT count(*) FROM commercial.control_user_email_verifications WHERE encode(token_hash, \'hex\') = ?', [bin2hex($registered['verification_token'])]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE payload::text LIKE '%' || ? || '%'", [$registered['verification_token']]));

        $this->expectAuthFailure(fn () => $this->authSecurityService()->login('user@example.com', 'correct horse battery staple', '192.0.2.2', 'PHPUnit', $correlation), 'invalid_credentials');
        self::assertSame($registered['user_id'], $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation));
        $this->expectAuthFailure(fn () => $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation), 'verification_used');

        $session = $this->authSecurityService()->login('USER@example.com', 'correct horse battery staple', '192.0.2.2', 'PHPUnit', $correlation);
        self::assertSame($registered['user_id'], $auth->authenticateAccessToken($session['access_token'])->id());
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.control_sessions WHERE encode(access_token_hash, 'hex') = ? OR encode(refresh_token_hash, 'hex') = ?", [bin2hex($session['access_token']), bin2hex($session['refresh_token'])]));

        $rotated = $auth->refresh($session['refresh_token'], '192.0.2.2', 'PHPUnit', $correlation);
        self::assertNotSame($session['refresh_token'], $rotated['refresh_token']);
        $this->expectAuthFailure(fn () => $auth->refresh($session['refresh_token'], '192.0.2.2', 'PHPUnit', $correlation), 'refresh_reused');
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($rotated['access_token']), 'invalid_access_token');

        $second = $this->authSecurityService()->login('user@example.com', 'correct horse battery staple', '192.0.2.2', 'PHPUnit', $correlation);
        self::assertTrue($auth->logout($second['access_token'], $correlation));
        self::assertFalse($auth->logout($second['access_token'], $correlation));
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($second['access_token']), 'invalid_access_token');
        $this->expectAuthFailure(fn () => $auth->refresh($second['refresh_token'], '192.0.2.2', 'PHPUnit', $correlation), 'refresh_revoked');
    }

    public function testBearerLogoutRechecksRotationAndExpirationAfterAuthentication(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $ip = '192.0.2.46';
        $email = 'logout-rotation@example.test';
        $password = 'correct horse battery staple';
        $registered = $auth->register($email, $password, $ip, $correlation);
        $auth->verifyEmail($registered['verification_token'], $password, $correlation);
        $session = $this->authSecurityService()->login($email, $password, $ip, 'PHPUnit', $correlation);
        $principal = $auth->authenticateAccessToken($session['access_token']);
        $events = fn (): int => (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.audit_events WHERE resource_id = ? AND action = 'control_session.logout'",
            [$principal->sessionId()],
        );

        $rotated = $auth->refresh($session['refresh_token'], $ip, 'PHPUnit', $correlation);
        self::assertFalse($auth->logout($session['access_token'], $correlation));
        self::assertSame($principal->sessionId(), $auth->authenticateAccessToken($rotated['access_token'])->sessionId());
        $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET issued_at = now() - interval '2 minutes', access_expires_at = now() - interval '1 second' WHERE id = ?",
            [$principal->sessionId()],
        );
        self::assertFalse($auth->logout($rotated['access_token'], $correlation));
        self::assertSame(0, $events());

        $fresh = $auth->refresh($rotated['refresh_token'], $ip, 'PHPUnit', $correlation);
        self::assertTrue($auth->logout($fresh['access_token'], $correlation));
        self::assertSame(1, $events());
        $this->expectAuthFailure(fn () => $auth->refresh($fresh['refresh_token'], $ip, 'PHPUnit', $correlation), 'refresh_revoked');
    }

    public function testCaseInsensitiveDuplicateAndWrongPasswordAreRejected(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $registered = $auth->register('Mixed@Example.com', 'correct horse battery staple', '192.0.2.10', $correlation);
        $this->expectAuthFailure(fn () => $auth->register('mixed@example.com', 'another correct horse battery', '192.0.2.11', $correlation), 'email_unavailable');
        $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation);
        $this->expectAuthFailure(
            fn () => $this->authSecurityService()->login('mixed@example.com', 'incorrect login phrase', '192.0.2.11', 'PHPUnit', $correlation),
            'invalid_credentials',
        );
    }

    public function testRejectedLoginsCostOnePasswordOperationForAnyAccountState(): void
    {
        $operations = 0;
        $hasher = $this->createMock(\Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturnCallback(static function () use (&$operations): string {
            ++$operations;
            return '!synthetic-hash!';
        });
        $hasher->method('isPasswordValid')->willReturnCallback(static function ($user, string $password) use (&$operations): bool {
            ++$operations;
            return $password === 'valid password';
        });
        $tokens = new \ControlPlane\Identity\Security\TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $security = new \ControlPlane\Identity\Application\AuthSecurityService(
            $this->connection, $hasher, $tokens,
            new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA='),
            new \ControlPlane\Identity\Security\DatabaseRateLimiter($this->connection, $tokens), $this->authService(), 3600, 300, 600, 900,
        );
        $this->user('active-login@example.test');
        $this->authService()->register('pending-login@example.test', 'correct horse battery staple', '192.0.2.12', $this->uuid());
        foreach (['active-login' => 'wrong password', 'pending-login' => 'valid password', 'unknown-login' => 'wrong password'] as $name => $password) {
            $operations = 0;
            $this->expectAuthFailure(fn () => $security->login($name . '@example.test', $password, '192.0.2.12', 'test', $this->uuid()), 'invalid_credentials');
            self::assertSame(1, $operations, $name);
        }
    }

    public function testRefreshReportsTheRemainingLifetimeOfTheSameSession(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $ip = '192.0.2.42';
        $email = 'remaining@example.test';
        $password = 'correct horse battery staple';
        $registered = $auth->register($email, $password, $ip, $correlation);
        $auth->verifyEmail($registered['verification_token'], $password, $correlation);
        $session = $this->authSecurityService()->login($email, $password, $ip, 'PHPUnit', $correlation);
        $this->connection->executeStatement(
            "UPDATE commercial.control_sessions SET access_expires_at = now() + interval '30 seconds', expires_at = now() + interval '90 seconds' WHERE control_user_id = ?",
            [$registered['user_id']],
        );
        $refreshed = $auth->refresh($session['refresh_token'], $ip, 'PHPUnit', $correlation);
        self::assertSame(90, $refreshed['access_expires_in']);
        self::assertSame(90, $refreshed['session_expires_in']);
        self::assertSame($registered['user_id'], $auth->authenticateAccessToken($refreshed['access_token'])->id());
    }

    public function testArchivedUserCannotStartRestoreOrRotateAnySession(): void
    {
        $auth = $this->authService();
        $security = $this->authSecurityService();
        $correlation = $this->uuid();
        $ip = '192.0.2.43';
        $email = 'archived@example.test';
        $password = 'correct horse battery staple';
        $registered = $auth->register($email, $password, $ip, $correlation);
        $auth->verifyEmail($registered['verification_token'], $password, $correlation);
        $browser = $security->login($email, $password, $ip, 'PHPUnit', $correlation, true);
        $native = $security->login($email, $password, $ip, 'PHPUnit', $correlation);
        $this->connection->executeStatement('UPDATE commercial.control_users SET archived_at = now() WHERE id = ?', [$registered['user_id']]);
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($browser['access_token'], true), 'invalid_access_token');
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($native['access_token']), 'invalid_access_token');
        $this->expectAuthFailure(fn () => $auth->refresh($native['refresh_token'], $ip, 'PHPUnit', $correlation), 'refresh_invalid');
        foreach ([false, true] as $browserMode) {
            $this->expectAuthFailure(fn () => $security->login($email, $password, $ip, 'PHPUnit', $correlation, $browserMode), 'invalid_credentials');
        }
    }

    public function testBrowserSessionIsVerifiedAndRevokedSeparatelyFromBearerSessions(): void
    {
        $auth = $this->authService();
        $security = $this->authSecurityService();
        $correlation = $this->uuid();
        $email = 'browser-session@example.test';
        $password = 'correct horse battery staple';
        $ip = '192.0.2.45';
        $registered = $auth->register($email, $password, $ip, $correlation);
        $auth->verifyEmail($registered['verification_token'], $password, $correlation);
        $browser = $security->login($email, $password, $ip, 'PHPUnit', $correlation, true);
        $native = $security->login($email, $password, $ip, 'PHPUnit', $correlation);
        $principal = $auth->authenticateAccessToken($browser['access_token'], true);
        self::assertSame($registered['user_id'], $principal->id());
        self::assertSame($browser['session_expires_in'], $browser['access_expires_in']);
        self::assertLessThan($native['session_expires_in'], $native['access_expires_in']);
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($browser['access_token']), 'invalid_access_token');
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($native['access_token'], true), 'invalid_access_token');
        $this->expectAuthFailure(fn () => $auth->refresh($browser['refresh_token'], $ip, 'PHPUnit', $correlation), 'refresh_invalid');

        $auth->logout($browser['access_token'], $correlation, true);
        $auth->logout($browser['access_token'], $correlation, true);
        $this->expectAuthFailure(fn () => $auth->authenticateAccessToken($browser['access_token'], true), 'invalid_access_token');
        self::assertSame($registered['user_id'], $auth->authenticateAccessToken($native['access_token'])->id());
        self::assertSame(1, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.audit_events WHERE resource_id = ? AND action = 'control_session.logout'",
            [$principal->sessionId()],
        ));
    }

    public function testMalformedVerificationTokenIsRejectedAsAnAuthFailure(): void
    {
        $this->expectAuthFailure(
            fn () => $this->authService()->verifyEmail('not-a-verification-token', 'correct horse battery staple', $this->uuid()),
            'verification_invalid',
        );
    }

    public function testExpiredVerificationAndRefreshAreRejected(): void
    {
        $auth = $this->authService();
        $correlation = $this->uuid();
        $registered = $auth->register('expired@example.com', 'correct horse battery staple', '192.0.2.20', $correlation);
        $this->connection->executeStatement("UPDATE commercial.control_user_email_verifications SET created_at = now() - interval '2 hours', expires_at = now() - interval '1 hour' WHERE control_user_id = ?", [$registered['user_id']]);
        $this->expectAuthFailure(fn () => $auth->verifyEmail($registered['verification_token'], 'correct horse battery staple', $correlation), 'verification_expired');

        $fresh = $auth->register('session@example.com', 'correct horse battery staple', '192.0.2.21', $correlation);
        $auth->verifyEmail($fresh['verification_token'], 'correct horse battery staple', $correlation);
        $session = $this->authSecurityService()->login('session@example.com', 'correct horse battery staple', '192.0.2.21', 'PHPUnit', $correlation);
        $this->connection->executeStatement("UPDATE commercial.control_sessions SET issued_at = now() - interval '2 hours', expires_at = now() - interval '1 hour', access_expires_at = now() - interval '1 hour 1 second' WHERE control_user_id = ?", [$fresh['user_id']]);
        $this->expectAuthFailure(fn () => $auth->refresh($session['refresh_token'], '192.0.2.21', 'PHPUnit', $correlation), 'refresh_expired');
    }

    private function expectAuthFailure(callable $operation, string $code): void
    {
        try {
            $operation();
            self::fail('Expected authentication failure.');
        } catch (AuthFailure $failure) {
            self::assertSame($code, $failure->errorCode);
        }
    }
}
