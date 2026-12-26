<?php

declare(strict_types=1);

namespace App\Shared\Application;

use RuntimeException;

/**
 * Rejects production configurations that are missing critical secrets or still
 * contain documentation placeholders. Values are never included in errors.
 */
final class ProductionConfigGuard
{
    private const PLACEHOLDER_PATTERN = '/(?:^|[^a-z0-9])(?:change[ _-]?me|replace[ _-]?me|todo|example[ _-]?only)(?:[^a-z0-9]|$)/i';

    /** @var list<string> */
    public const REQUIRED = [
        'AUTH_TOTP_ENCRYPTION_KEY',
        'AUTH_IDENTIFIER_HMAC_KEY',
        'DEVICE_FINGERPRINT_KEY',
    ];

    /** Secrets that must never keep documentation placeholders when supplied. */
    private const SENSITIVE = [
        'AUTH_TOTP_ENCRYPTION_KEY',
        'AUTH_IDENTIFIER_HMAC_KEY',
        'DEVICE_FINGERPRINT_KEY',
        'DB_PASSWORD',
        'REDIS_PASSWORD',
        'S3_ACCESS_KEY_ID',
        'S3_SECRET_ACCESS_KEY',
        'SMTP_PASSWORD',
        'WEB_PUSH_VAPID_PRIVATE_KEY',
        'LIVEKIT_API_SECRET',
    ];

    /** @param array<string, mixed> $environment */
    public static function assertSafe(array $environment, bool $debug = false): void
    {
        if ($debug) {
            throw new RuntimeException('APP_DEBUG must be disabled in production.');
        }

        foreach (self::REQUIRED as $name) {
            $value = self::value($environment, $name);
            if ($value === null) {
                throw new RuntimeException(sprintf(
                    'Production configuration is missing required variable: %s.',
                    $name,
                ));
            }
        }

        foreach (self::SENSITIVE as $name) {
            $value = self::value($environment, $name);
            if ($value !== null && preg_match(self::PLACEHOLDER_PATTERN, $value) === 1) {
                throw new RuntimeException(sprintf(
                    'Production variable %s still contains a placeholder value.',
                    $name,
                ));
            }
        }

        if (self::value($environment, 'DB_PASSWORD') === null
            && self::value($environment, 'DB_PASSWORD_FILE') === null) {
            throw new RuntimeException(
                'Production configuration requires DB_PASSWORD or DB_PASSWORD_FILE.',
            );
        }

        if (self::value($environment, 'CALLS_MEDIA_PROVIDER') === 'livekit') {
            foreach (['LIVEKIT_API_KEY', 'LIVEKIT_API_SECRET'] as $name) {
                if (self::value($environment, $name) === null) {
                    throw new RuntimeException(sprintf('Calls require %s.', $name));
                }
            }
        }

        if (self::value($environment, 'WEB_PUSH_ENABLED') === '1') {
            foreach (['WEB_PUSH_VAPID_SUBJECT', 'WEB_PUSH_VAPID_PUBLIC_KEY', 'WEB_PUSH_VAPID_PRIVATE_KEY'] as $name) {
                if (self::value($environment, $name) === null) {
                    throw new RuntimeException(sprintf(
                        'Web Push is enabled but %s is missing.',
                        $name,
                    ));
                }
            }
        }
    }

    /** @param array<string, mixed> $environment */
    private static function value(array $environment, string $name): ?string
    {
        $value = $environment[$name] ?? null;
        if (!is_string($value)) {
            return null;
        }
        $value = trim($value);
        return $value === '' ? null : $value;
    }
}
