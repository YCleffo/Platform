<?php

declare(strict_types=1);

namespace App\Tests\Unit\Shared\Application;

use App\Shared\Application\ProductionConfigGuard;
use PHPUnit\Framework\TestCase;
use RuntimeException;

final class ProductionConfigGuardTest extends TestCase
{
    public function testAcceptsCompleteProductionConfiguration(): void
    {
        ProductionConfigGuard::assertSafe($this->validEnvironment());
        $this->addToAssertionCount(1);
    }

    public function testRejectsMissingRequiredSecretWithoutLeakingValues(): void
    {
        $environment = $this->validEnvironment();
        unset($environment['AUTH_IDENTIFIER_HMAC_KEY']);

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('AUTH_IDENTIFIER_HMAC_KEY');
        ProductionConfigGuard::assertSafe($environment);
    }

    public function testRejectsDocumentationPlaceholders(): void
    {
        $environment = $this->validEnvironment();
        $environment['S3_SECRET_ACCESS_KEY'] = 'CHANGE_ME_S3_SECRET_KEY';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('S3_SECRET_ACCESS_KEY');
        ProductionConfigGuard::assertSafe($environment);
    }

    public function testAcceptsPasswordFileInsteadOfInlineDatabasePassword(): void
    {
        $environment = $this->validEnvironment();
        unset($environment['DB_PASSWORD']);
        $environment['DB_PASSWORD_FILE'] = '/run/provisioning-secrets/db_password';

        ProductionConfigGuard::assertSafe($environment);
        $this->addToAssertionCount(1);
    }

    public function testRejectsDebugModeInProduction(): void
    {
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('APP_DEBUG');
        ProductionConfigGuard::assertSafe($this->validEnvironment(), true);
    }

    public function testRequiresCompleteVapidCredentialsWhenWebPushIsEnabled(): void
    {
        $environment = $this->validEnvironment();
        $environment['WEB_PUSH_ENABLED'] = '1';
        $environment['WEB_PUSH_VAPID_SUBJECT'] = 'mailto:ops@example.com';
        $environment['WEB_PUSH_VAPID_PUBLIC_KEY'] = 'production-public-key';

        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('WEB_PUSH_VAPID_PRIVATE_KEY');
        ProductionConfigGuard::assertSafe($environment);
    }

    public function testCallsRequireProviderCredentialsOnlyWhenEnabled(): void
    {
        $environment = $this->validEnvironment();
        ProductionConfigGuard::assertSafe(['CALLS_MEDIA_PROVIDER' => 'disabled'] + $environment);
        $environment['CALLS_MEDIA_PROVIDER'] = 'livekit';
        $environment['LIVEKIT_API_KEY'] = 'test-key-id';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('LIVEKIT_API_SECRET');
        ProductionConfigGuard::assertSafe($environment);
    }

    /** @return array<string, string> */
    private function validEnvironment(): array
    {
        return [
            'AUTH_TOTP_ENCRYPTION_KEY' => 'production-totp-key-material',
            'AUTH_IDENTIFIER_HMAC_KEY' => 'production-identifier-key',
            'DEVICE_FINGERPRINT_KEY' => 'production-device-key',
            'REALTIME_ALLOWED_ORIGINS' => 'https://app.example.com',
            'REDIS_PASSWORD' => 'production-redis-password',
            'S3_ACCESS_KEY_ID' => 'production-s3-access',
            'S3_SECRET_ACCESS_KEY' => 'production-s3-secret',
            'DB_PASSWORD' => 'production-database-password',
            'TRUSTED_PROXIES' => '127.0.0.1/32',
            'AUTH_PUBLIC_BASE_URL' => 'https://app.example.com',
        ];
    }
}
