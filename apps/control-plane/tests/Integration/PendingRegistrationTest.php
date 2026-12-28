<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Kernel;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception\DriverException;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpFoundation\Response;

final class PendingRegistrationTest extends DatabaseTestCase
{
    /** @return iterable<string, array{bool}> */
    public static function links(): iterable
    {
        yield 'first link' => [false];
        yield 'replacement link' => [true];
    }

    #[DataProvider('links')]
    public function testAnEmailLinkAloneCannotActivateTheOriginalRegistrantsPassword(bool $resend): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $auth = $kernel->getContainer()->get(AuthService::class);
            self::assertInstanceOf(AuthService::class, $auth);
            $email = 'pending-' . bin2hex(random_bytes(8)) . '@example.test';
            $ip = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
            $initialPassword = 'Synthetic registration phrase ' . bin2hex(random_bytes(8));
            $pending = $auth->register($email, $ip, $this->uuid());
            // Reproduce a committed account from before v4, when registration set the password.
            $legacy = DriverManager::getConnection($this->connection->getParams());
            try {
                self::assertSame(1, $legacy->executeStatement(
                    "UPDATE commercial.control_users SET password_hash = ?, password_changed_at = now()
                     WHERE id = ? AND status = 'pending_verification'",
                    [password_hash($initialPassword, PASSWORD_BCRYPT), $pending['user_id']],
                ));
            } finally {
                $legacy->close();
            }
            $otherPassword = 'The repeated registration is not proof of ownership';
            $duplicate = $this->post($kernel, 'register', [
                'email' => strtoupper($email),
                'password' => $otherPassword,
            ], $ip);
            self::assertSame(Response::HTTP_ACCEPTED, $duplicate->getStatusCode());
            $existing = $this->verificationState($pending['user_id']);
            self::assertIsString($existing['password_hash']);
            self::assertTrue(password_verify($initialPassword, $existing['password_hash']));

            $link = $resend ? $auth->resendVerification($email, $ip, $this->uuid()) : $pending['verification_token'];
            self::assertIsString($link);
            $verification = $this->post($kernel, 'verify', ['token' => $link], $ip);
            $login = $this->post($kernel, 'login', ['email' => $email, 'password' => $initialPassword], $ip);

            self::assertSame(Response::HTTP_UNAUTHORIZED, $login->getStatusCode());
            self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $verification->getStatusCode());
            self::assertFalse($verification->headers->has('Set-Cookie'));
            self::assertSame('pending_verification', $this->connection->fetchOne(
                'SELECT status FROM commercial.control_users WHERE id = ?', [$pending['user_id']],
            ));
            self::assertSame(1, (int) $this->connection->fetchOne(
                'SELECT count(*) FROM commercial.control_user_email_verifications
                 WHERE control_user_id = ? AND consumed_at IS NULL AND invalidated_at IS NULL',
                [$pending['user_id']],
            ));
            $ownerPassword = 'Mailbox holder chooses this ' . bin2hex(random_bytes(8));
            $accepted = $this->post($kernel, 'verify', ['token' => $link, 'password' => $ownerPassword], $ip);
            self::assertSame(Response::HTTP_OK, $accepted->getStatusCode());
            self::assertSame(['status' => 'verified'], json_decode((string) $accepted->getContent(), true, 8, JSON_THROW_ON_ERROR));
            self::assertFalse($accepted->headers->has('Set-Cookie'));
            self::assertSame(0, (int) $this->connection->fetchOne(
                'SELECT count(*) FROM commercial.control_sessions WHERE control_user_id = ?', [$pending['user_id']],
            ));
            $replay = $this->post($kernel, 'verify', ['token' => $link, 'password' => $initialPassword], $ip);
            self::assertSame(Response::HTTP_BAD_REQUEST, $replay->getStatusCode());
            foreach ([$initialPassword, $otherPassword] as $unconfirmedPassword) {
                $rejected = $this->post($kernel, 'login', ['email' => $email, 'password' => $unconfirmedPassword], $ip);
                self::assertSame(Response::HTTP_UNAUTHORIZED, $rejected->getStatusCode());
            }
            $ownerLogin = $this->post($kernel, 'login', ['email' => $email, 'password' => $ownerPassword], $ip);
            self::assertSame(Response::HTTP_OK, $ownerLogin->getStatusCode());
            self::assertSame(1, (int) $this->connection->fetchOne(
                "SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id = ? AND event_type = 'control_user.email_verified'",
                [$pending['user_id']],
            ));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testAnInvalidPasswordDoesNotConsumeTheLinkOrActivateTheAccount(): void
    {
        $kernel = new Kernel('test', false);
        $kernel->boot();
        try {
            $auth = $kernel->getContainer()->get(AuthService::class);
            self::assertInstanceOf(AuthService::class, $auth);
            $email = 'invalid-' . bin2hex(random_bytes(8)) . '@example.test';
            $ip = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
            $pending = $auth->register($email, $ip, $this->uuid());
            $token = $pending['verification_token'];
            foreach (['short', "fixture with a newline\n", str_repeat('a', 4097), str_repeat('я', 2048) . 'x', str_repeat('я', 6), str_repeat('🦔', 11)] as $password) {
                $invalid = $this->post($kernel, 'verify', ['token' => $token, 'password' => $password], $ip);
                self::assertSame(Response::HTTP_UNPROCESSABLE_ENTITY, $invalid->getStatusCode());
            }
            self::assertSame('pending_verification', $this->connection->fetchOne(
                'SELECT status FROM commercial.control_users WHERE id = ?', [$pending['user_id']],
            ));
            $ok = $this->post($kernel, 'verify', ['token' => $token, 'password' => 'A valid owner password'], $ip);
            self::assertSame(Response::HTTP_OK, $ok->getStatusCode());
        } finally {
            $kernel->shutdown();
        }
    }

    public function testVerificationOutboxFailureRollsBackPasswordAndSingleUseLink(): void
    {
        $auth = $this->authService();
        $email = 'rollback@example.test';
        $ip = '192.0.2.134';
        $pending = $auth->register($email, $ip, $this->uuid());
        $before = $this->verificationState($pending['user_id']);
        $this->connection->executeStatement(
            "ALTER TABLE commercial.outbox_events ADD CONSTRAINT synthetic_verification_failure
             CHECK (event_type <> 'control_user.email_verified') NOT VALID",
        );
        try {
            $auth->verifyEmail($pending['verification_token'], 'A valid owner password', $this->uuid());
            self::fail('The failed outbox write must abort verification.');
        } catch (DriverException $error) {
            self::assertSame('23514', $error->getSQLState());
        }
        self::assertSame($before, $this->verificationState($pending['user_id']));
        self::assertSame(0, (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.audit_events WHERE resource_id = ? AND action = 'control_user.email_verified'",
            [$pending['user_id']],
        ));
        $this->connection->executeStatement('ALTER TABLE commercial.outbox_events DROP CONSTRAINT synthetic_verification_failure');
        self::assertSame($pending['user_id'], $auth->verifyEmail($pending['verification_token'], 'A valid owner password', $this->uuid()));
        $after = $this->verificationState($pending['user_id']);
        self::assertNotSame($before['password_hash'], $after['password_hash']);
        self::assertNotNull($after['consumed_at']);
    }

    /** @return array<string, mixed> */
    private function verificationState(string $userId): array
    {
        $state = $this->connection->fetchAssociative(<<<'SQL'
SELECT u.status, u.password_hash, u.password_changed_at, u.email_verified_at, v.consumed_at
FROM commercial.control_users u
JOIN commercial.control_user_email_verifications v ON v.control_user_id = u.id
WHERE u.id = ?
SQL, [$userId]);
        self::assertIsArray($state);

        return $state;
    }

    /** @param array<string, string> $fields */
    private function post(Kernel $kernel, string $action, array $fields, string $ip): Response
    {
        return $kernel->handle(Request::create('/api/control/auth/' . $action, 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => $ip,
        ], content: json_encode($fields, JSON_THROW_ON_ERROR)));
    }
}
