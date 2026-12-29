<?php

declare(strict_types=1);

namespace ControlPlane\Shared\Domain;

final class ControlLocale
{
    /** Accept language, script and region tags, including old outbox values such as ru_RU. */
    public static function supported(mixed $value): ?string
    {
        if (!is_string($value) || !preg_match('/^(ru|en)(?:[-_][a-z]{4})?(?:[-_](?:[a-z]{2}|[0-9]{3}))?$/iD', trim($value), $matches)) {
            return null;
        }
        return strtolower($matches[1]);
    }

    public static function normalize(mixed $value): string
    {
        return self::supported($value) ?? 'en';
    }
}
