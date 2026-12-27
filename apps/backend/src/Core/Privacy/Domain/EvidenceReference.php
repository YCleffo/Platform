<?php

declare(strict_types=1);

namespace App\Core\Privacy\Domain;

final class EvidenceReference
{
    public static function isValid(string $value): bool
    {
        return strlen($value) <= 500
            && preg_match('/\A(?:vault|document|case|paper|email|signed):\/\/[^\s]+\z/D', $value) === 1;
    }
}
