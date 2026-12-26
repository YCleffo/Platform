<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Identity\Application\AuthService;
use ControlPlane\Identity\Application\AuthSecurityService;
use ControlPlane\Tests\Support\IdentityServices;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Tools\DsnParser;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Uid\Uuid;

abstract class DatabaseTestCase extends TestCase
{
    protected Connection $connection;

    protected function setUp(): void
    {
        parent::setUp();
        $url = getenv('CONTROL_DATABASE_URL');
        if (getenv('APP_ENV') !== 'test' || getenv('CONTROL_TEST_ISOLATED') !== '1' || !is_string($url)) {
            throw new \RuntimeException('Commercial integration tests require APP_ENV=test and CONTROL_TEST_ISOLATED=1.');
        }
        $parts = parse_url($url);
        if (!is_array($parts) || ($parts['host'] ?? '') !== 'control-postgres-test' || ($parts['path'] ?? '') !== '/platform_commercial_test') {
            throw new \RuntimeException('Refusing Commercial integration tests against a non-isolated database.');
        }
        $this->connection = DriverManager::getConnection((new DsnParser(['postgresql' => 'pdo_pgsql']))->parse($url));
        $this->connection->beginTransaction();
    }

    protected function tearDown(): void
    {
        if (isset($this->connection)) {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
            $this->connection->close();
        }
        parent::tearDown();
    }

    protected function account(string $code = 'test-account'): string
    {
        $user = $this->user();
        $id = $this->connection->fetchOne("INSERT INTO commercial.commercial_accounts (code, display_name) VALUES (?, 'Test Account') RETURNING id", [$code]);
        self::assertIsString($id);
        $this->connection->executeStatement("INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, 'owner')", [$user, $id]);

        return $id;
    }

    protected function user(?string $email = null): string
    {
        $id = Uuid::v7()->toRfc4122();
        $email ??= 'user-' . str_replace('-', '', $id) . '@example.test';
        $this->connection->executeStatement("INSERT INTO commercial.control_users (id, email, email_normalized, password_hash, status, email_verified_at, password_changed_at) VALUES (?, ?, lower(?), '!test-hash!', 'active', now(), now())", [$id, $email, $email]);

        return $id;
    }

    protected function uuid(): string
    {
        return Uuid::v7()->toRfc4122();
    }

    protected function authService(): AuthService
    {
        return (new IdentityServices($this->connection))->sessions;
    }

    protected function authSecurityService(): AuthSecurityService
    {
        return (new IdentityServices($this->connection))->security;
    }

    protected function integrationOperator(string $role): \ControlPlane\Identity\Security\ControlUserPrincipal
    {
        $email = $this->uuid() . '@example.test';
        $user = $this->user($email);
        $table = match ($role) {
            'payment' => 'financial_operators',
            'analytics' => 'privacy_operators',
            default => throw new \LogicException('Invalid integration role.'),
        };
        $this->connection->executeStatement("INSERT INTO commercial.$table (control_user_id, authorization_reference) VALUES (?, 'urn:test:integration')", [$user]);
        $cipher = new \ControlPlane\Identity\Security\TotpSecretCipher('AAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAAA=');
        $this->connection->executeStatement("INSERT INTO commercial.control_user_totp_factors (control_user_id, secret_ciphertext, key_version, status, confirmed_at) VALUES (?, decode(?, 'hex'), 'v1', 'active', now())", [$user, bin2hex($cipher->encrypt('GEZDGNBVGY3TQOJQGEZDGNBVGY3TQOJQ'))]);
        $auth = $this->authService();
        $session = $auth->issueMfaSession($user, $email, '192.0.2.77', 'integration test', $this->uuid(), 'password_totp');

        return $auth->authenticateAccessToken($session['access_token']);
    }

    protected function expectDatabaseRejection(callable $operation): void
    {
        $this->connection->beginTransaction();
        try {
            $operation();
            self::fail('Expected PostgreSQL to reject the write.');
        } catch (\Doctrine\DBAL\Exception $exception) {
            self::assertNotSame('', $exception->getMessage());
        } finally {
            if ($this->connection->isTransactionActive()) {
                $this->connection->rollBack();
            }
        }
    }
}
