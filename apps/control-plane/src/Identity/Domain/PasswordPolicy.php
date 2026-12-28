<?php

declare(strict_types=1);

namespace ControlPlane\Identity\Domain;

final class PasswordPolicy
{
    public const MIN_CHARACTERS = 12;
    public const MAX_BYTES = 4096;

    public static function validate(string $password): void
    {
        if (strlen($password) > self::MAX_BYTES
            || preg_match('/[\x00-\x1F\x7F]/u', $password) !== 0
            || mb_strlen($password, 'UTF-8') < self::MIN_CHARACTERS) {
            throw new \InvalidArgumentException('Password length or characters are invalid.');
        }
    }
}
