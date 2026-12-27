<?php

declare(strict_types=1);

namespace App\Media\Application;

/** A v4 issuer never reads the v3 verification key as its signing key. */
final readonly class PlaybackKeys
{
    private function __construct(public string $current, public ?string $previous) {}

    public static function load(): self
    {
        $encoded = self::value('MEDIA_PLAYBACK_KEY');
        $key = base64_decode($encoded, true);
        $totp = self::value('AUTH_TOTP_ENCRYPTION_KEY');
        if ($key === false || strlen($key) !== SODIUM_CRYPTO_SECRETBOX_KEYBYTES || base64_encode($key) !== $encoded
            || $key === base64_decode($totp, true)) {
            throw new MediaError(503, 'media_signing_unavailable', 'MEDIA_PLAYBACK_KEY requires an independent Base64 key of 32 bytes.');
        }
        $transition = self::value('MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS');
        if (!in_array($transition, ['', 'false', '0', 'true', '1'], true)) {
            throw new MediaError(503, 'media_signing_unavailable', 'MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS must be true or false.');
        }
        $acceptPrevious = in_array($transition, ['true', '1'], true);
        if ($acceptPrevious && $totp === '') {
            throw new MediaError(503, 'media_signing_unavailable', 'AUTH_TOTP_ENCRYPTION_KEY is required for the Media transition.');
        }
        return new self(
            hash_hmac('sha256', 'platform/media/playback/v4', $key, true),
            $acceptPrevious ? hash_hmac('sha256', 'platform/media/playback/v3', $totp, true) : null,
        );
    }

    private static function value(string $name): string
    {
        $value = getenv($name);
        return $value === false ? (string) ($_ENV[$name] ?? '') : $value;
    }
}
