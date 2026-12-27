<?php

declare(strict_types=1);

namespace App\Api\Shared;

use App\Shared\Application\HttpError;

final class Uuid
{
    public const string SHAPE = '[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}';

    /** Accept hexadecimal UUIDs without imposing an RFC version or variant. */
    public static function isAny(string $value): bool
    {
        return preg_match('/\A' . self::SHAPE . '\z/i', $value) === 1;
    }

    public static function assertAny(string $value, string $field = 'id'): string
    {
        if (!self::isAny($value)) {
            throw new HttpError(422, 'invalid_uuid', "Invalid {$field}");
        }
        return strtolower($value);
    }

    /** The existing passkey, device and Storage inputs accept one final newline. */
    public static function isAnyLine(string $value): bool
    {
        return preg_match('/^' . self::SHAPE . '$/i', $value) === 1;
    }

    public static function isAnyLowercase(string $value): bool
    {
        return preg_match('/\A' . self::SHAPE . '\z/', $value) === 1;
    }

    public static function isCanonicalV4(string $value): bool
    {
        return self::isValid($value) && $value[14] === '4' && strtolower($value) === $value;
    }

    public static function isValid(string $value): bool
    {
        return preg_match(
            '/^[0-9a-f]{8}-[0-9a-f]{4}-[1-8][0-9a-f]{3}-[89ab][0-9a-f]{3}-[0-9a-f]{12}$/Di',
            $value,
        ) === 1;
    }
}
