<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Identity\Security\DatabaseRateLimiter;
use ControlPlane\Identity\Security\RateLimitExceeded;
use ControlPlane\Identity\Security\TokenCodec;
use ControlPlane\Infrastructure\Http\AuthController;
use ControlPlane\Infrastructure\Http\CorrelationIdSubscriber;
use ControlPlane\Kernel;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\PasswordHasher\Hasher\UserPasswordHasherInterface;
use Symfony\Component\Uid\Uuid;
use Symfony\Component\Uid\UuidV7;
use Symfony\Component\Yaml\Yaml;

final class RegistrationHttpTest extends DatabaseTestCase
{
    public function testRegistrationNeedsOnlyTheAddressAndDoesNotSaveSubmittedCredentials(): void
    {
        $kernel = new Kernel('test', false);
        $ip = '2001:db8::' . bin2hex(random_bytes(2)) . ':' . bin2hex(random_bytes(2));
        $password = 'This value is never a credential';
        try {
            $hashes = [];
            foreach ([[], ['password' => $password]] as $extra) {
                $email = 'address-only-' . bin2hex(random_bytes(8)) . '@example.test';
                $request = Request::create('/api/control/auth/register', 'POST', server: [
                    'CONTENT_TYPE' => 'application/json',
                    'REMOTE_ADDR' => $ip,
                ], content: json_encode(['email' => $email, 'locale' => 'en'] + $extra, JSON_THROW_ON_ERROR));
                $response = $kernel->handle($request);
                self::assertSame(202, $response->getStatusCode());
                self::assertFalse($response->headers->has('Set-Cookie'));
                $body = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
                self::assertSame('verification_required', $body['status']);
                $row = $this->connection->fetchAssociative(
                    'SELECT status, password_changed_at, password_hash FROM commercial.control_users WHERE id = ?', [$body['user_id']],
                );
                self::assertIsArray($row);
                self::assertSame('pending_verification', $row['status']);
                self::assertNull($row['password_changed_at']);
                self::assertIsString($row['password_hash']);
                self::assertFalse(password_verify($password, $row['password_hash']));
                $hashes[] = $row['password_hash'];
                $duplicate = $kernel->handle(clone $request);
                self::assertSame(202, $duplicate->getStatusCode());
                $again = json_decode((string) $duplicate->getContent(), true, 8, JSON_THROW_ON_ERROR);
                self::assertSame(array_keys($body), array_keys($again));
                self::assertSame($body['status'], $again['status']);
                self::assertNotSame($body['user_id'], $again['user_id']);
                self::assertSame(1, (int) $this->connection->fetchOne(
                    "SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id = ?
                     AND event_type = 'control_user.email_verification_requested' AND payload->>'locale' = 'en'",
                    [$body['user_id']],
                ));
            }
            self::assertCount(2, array_unique($hashes));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testHttpRegistrationQueuesVerificationAndMatchesOpenApi(): void
    {
        $kernel = new Kernel('test', false);
        $email = 'registration-' . bin2hex(random_bytes(8)) . '@example.test';
        $request = Request::create('/api/control/auth/register', 'POST', server: [
            'CONTENT_TYPE' => 'application/json',
            'REMOTE_ADDR' => '192.0.2.' . random_int(1, 254),
        ], content: json_encode(['email' => $email, 'password' => 'Registration-http-fixture-9!'], JSON_THROW_ON_ERROR));
        try {
            $response = $kernel->handle($request);
            self::assertSame(202, $response->getStatusCode());
            $body = json_decode((string) $response->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame('verification_required', $body['status']);
            self::assertArrayNotHasKey('verification_token', $body);
            $userId = $body['user_id'];
            self::assertIsString($userId);
            self::assertSame('pending_verification', $this->connection->fetchOne(
                'SELECT status FROM commercial.control_users WHERE id = ?', [$userId],
            ));
            self::assertSame(1, (int) $this->connection->fetchOne(
                "SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id = ? AND event_type = 'control_user.email_verification_requested' AND status = 'pending'",
                [$userId],
            ));
            $path = getenv('CONTROL_OPENAPI_FILE') ?: '/contracts/control-plane.yaml';
            if (!is_file($path)) {
                $path = dirname(__DIR__, 4) . '/contracts/openapi/control-plane.yaml';
            }
            $contract = Yaml::parseFile($path);
            self::assertIsArray($contract);
            self::assertArrayHasKey($response->getStatusCode(), $contract['paths']['/api/control/auth/register']['post']['responses']);
            self::assertSame('#/components/requestBodies/Email', $contract['paths']['/api/control/auth/register']['post']['requestBody']['$ref']);
            self::assertSame(['email'], $contract['components']['requestBodies']['Email']['content']['application/json']['schema']['required']);
            $verify = $contract['paths']['/api/control/auth/verify']['post'];
            self::assertSame('#/components/requestBodies/TokenPassword', $verify['requestBody']['$ref']);
            $schema = $contract['components']['requestBodies']['TokenPassword']['content']['application/json']['schema'];
            self::assertEqualsCanonicalizing(['token', 'password'], $schema['required']);
            self::assertSame('#/components/schemas/NewPassword', $schema['properties']['password']['$ref'] ?? null);
            $newPassword = $contract['components']['schemas']['NewPassword'];
            self::assertSame('password', $newPassword['format']);
            self::assertSame(12, $newPassword['minLength']);
            self::assertSame(4096, $newPassword['x-max-utf8-bytes']);
            $change = $contract['components']['requestBodies']['PasswordChange']['content']['application/json']['schema']['properties'];
            self::assertSame($schema['properties']['password'], $change['password']);
            self::assertSame(['type' => 'string', 'format' => 'password'], $change['current_password']);
            self::assertSame('#/components/requestBodies/TokenPassword', $contract['paths']['/api/control/auth/password/reset/confirm']['post']['requestBody']['$ref']);
            foreach (['EmailPassword', 'Reauthenticate'] as $login) {
                $input = $contract['components']['requestBodies'][$login]['content']['application/json']['schema']['properties']['password'];
                self::assertSame(['type' => 'string', 'format' => 'password'], $input);
            }
            foreach ([200, 400, 422] as $status) {
                self::assertArrayHasKey($status, $verify['responses']);
            }
            $duplicate = $kernel->handle(clone $request);
            self::assertSame($response->getStatusCode(), $duplicate->getStatusCode());
            $repeat = json_decode((string) $duplicate->getContent(), true, 8, JSON_THROW_ON_ERROR);
            self::assertSame(array_keys($body), array_keys($repeat));
            self::assertSame($body['status'], $repeat['status']);
            self::assertTrue(\Symfony\Component\Uid\Uuid::isValid($repeat['user_id']));
            self::assertNotSame($userId, $repeat['user_id']);
            self::assertSame(1, (int) $this->connection->fetchOne(
                "SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id=? AND event_type='control_user.email_verification_requested'",
                [$userId],
            ));
            self::assertSame(1, (int) $this->connection->fetchOne(
                'SELECT count(*) FROM commercial.control_users WHERE email_normalized=?', [$email],
            ));
            self::assertSame(0, $this->notices($userId));
        } finally {
            $kernel->shutdown();
        }
    }

    public function testRegistrationNoticeIsRateLimitedByNormalizedAddressWithoutChangingTheResponseOrCredentials(): void
    {
        $email = 'Existing@example.test';
        $user = $this->user($email);
        $snapshot = fn () => $this->connection->fetchOne(
            'SELECT to_jsonb(u)::text FROM commercial.control_users u WHERE id=?', [$user],
        );
        $before = $snapshot();
        $refs = [];
        foreach (['ru-RU', 'en', 'other', 'ru', 'en'] as $index => $locale) {
            $refs[] = $this->repeat($user, $index % 2 ? strtolower($email) : ' ' . strtoupper($email) . ' ', '192.0.2.' . ($index + 100), $locale);
            self::assertSame(min(3, $index + 1), $this->notices($user));
        }
        self::assertCount(5, array_unique($refs));
        $events = $this->connection->fetchFirstColumn(
            "SELECT payload::text FROM commercial.outbox_events WHERE aggregate_id = ? AND event_type = 'control_user.registration_attempted' ORDER BY id",
            [$user],
        );
        foreach (['ru', 'en', 'en'] as $index => $language) {
            $payload = json_decode($events[$index], true, flags: JSON_THROW_ON_ERROR);
            self::assertCount(2, $payload);
            self::assertSame($user, $payload['user_id']);
            self::assertSame($language, $payload['locale']);
        }
        self::assertSame($before, $snapshot());
        foreach (['control_sessions', 'control_user_email_verifications', 'control_user_password_resets'] as $table) {
            self::assertSame(0, (int) $this->connection->fetchOne(
                "SELECT count(*) FROM commercial.{$table} WHERE control_user_id = ?", [$user],
            ));
        }
    }

    public function testRegistrationNoticeOutboxFailureDoesNotRevealAnAccount(): void
    {
        $email = 'unavailable@example.test';
        $user = $this->user($email);
        // A transaction-local constraint forces a real PostgreSQL write failure for this event alone.
        $this->connection->executeStatement(
            "ALTER TABLE commercial.outbox_events ADD CONSTRAINT synthetic_notice_failure
             CHECK (event_type <> 'control_user.registration_attempted') NOT VALID",
        );
        $this->repeat($user, $email, '192.0.2.108');
        self::assertSame(0, $this->notices($user));
        $this->connection->executeStatement('ALTER TABLE commercial.outbox_events DROP CONSTRAINT synthetic_notice_failure');
        $this->repeat($user, $email, '192.0.2.108');
        self::assertSame(1, $this->notices($user));
    }

    public function testRegistrationKeepsTheIpLimitAndExcludesInactiveRecipients(): void
    {
        foreach (['suspended', 'disabled', 'archived'] as $state) {
            $email = $state . '@example.test';
            $user = $this->user($email);
            if ($state === 'archived') {
                $this->connection->executeStatement('UPDATE commercial.control_users SET archived_at = now() WHERE id=?', [$user]);
            } else {
                $this->connection->executeStatement('UPDATE commercial.control_users SET status = ? WHERE id=?', [$state, $user]);
            }
            $this->repeat($user, $email, '192.0.2.111');
            self::assertSame(0, $this->notices($user));
        }
        $user = $this->user('ip-limit@example.test');
        $this->repeat($user, 'ip-limit@example.test', '192.0.2.111');
        $this->repeat($user, 'ip-limit@example.test', '192.0.2.111');
        self::assertSame(2, $this->notices($user));
        $this->expectException(RateLimitExceeded::class);
        $this->repeat($user, 'ip-limit@example.test', '192.0.2.111');
    }

    public function testReferenceTimestampDoesNotRevealWhetherTheAddressIsTaken(): void
    {
        $this->user('taken-reference@example.test');
        $hashedAt = 0;
        $hasher = $this->createMock(UserPasswordHasherInterface::class);
        $hasher->method('hashPassword')->willReturnCallback(static function () use (&$hashedAt): string {
            usleep(5_000);
            $hashedAt = (int) (microtime(true) * 1000);
            usleep(5_000);
            return '!synthetic-hash!';
        });
        $tokens = new TokenCodec('test-only-control-token-secret-at-least-32-chars');
        $auth = new AuthService($this->connection, $hasher, $tokens, new DatabaseRateLimiter($this->connection, $tokens), 3600, 900, 2592000);
        $controller = new AuthController($auth, $this->authSecurityService());
        foreach (['free-reference@example.test', 'taken-reference@example.test'] as $email) {
            $request = Request::create('/api/control/auth/register', 'POST', server: [
                'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => '192.0.2.112',
            ], content: json_encode(['email' => $email, 'password' => 'Synthetic-Registration-9!'], JSON_THROW_ON_ERROR));
            $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
            $body = json_decode((string) $controller->register($request)->getContent(), true, flags: JSON_THROW_ON_ERROR);
            $reference = Uuid::fromString($body['user_id']);
            self::assertInstanceOf(UuidV7::class, $reference);
            self::assertLessThan($hashedAt, (int) $reference->getDateTime()->format('Uv'), $email);
        }
    }

    private function repeat(string $user, string $email, string $ip, string $locale = 'en'): string
    {
        $controller = new AuthController($this->authService(), $this->authSecurityService());
        $request = Request::create('/api/control/auth/register', 'POST', server: [
            'CONTENT_TYPE' => 'application/json', 'REMOTE_ADDR' => $ip,
        ], content: json_encode(['email' => $email, 'password' => 'Synthetic-Registration-9!', 'locale' => $locale], JSON_THROW_ON_ERROR));
        $request->attributes->set(CorrelationIdSubscriber::ATTRIBUTE, $this->uuid());
        $response = $controller->register($request);
        self::assertSame(202, $response->getStatusCode());
        $body = json_decode((string) $response->getContent(), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(['status', 'user_id'], array_keys($body));
        self::assertSame('verification_required', $body['status']);
        self::assertTrue(Uuid::isValid($body['user_id']));
        self::assertNotSame($user, $body['user_id']);
        return $body['user_id'];
    }

    private function notices(string $user): int
    {
        return (int) $this->connection->fetchOne(
            "SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id=? AND event_type='control_user.registration_attempted'",
            [$user],
        );
    }
}
