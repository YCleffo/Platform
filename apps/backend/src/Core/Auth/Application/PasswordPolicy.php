<?php

declare(strict_types=1);

namespace App\Core\Auth\Application;

/** This policy applies to newly chosen passwords only. */
final class PasswordPolicy
{
    public const int MIN_LENGTH = 12;
    public const int MAX_LENGTH = 1024;

    public static function accepts(string $password): bool
    {
        $length = mb_strlen($password);
        return $length >= self::MIN_LENGTH && $length <= self::MAX_LENGTH;
    }
}
