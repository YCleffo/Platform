<?php

declare(strict_types=1);

namespace App\Chat\Application;

use Normalizer;

final class ChatContactSearch
{
    public static function normalize(string $query): string
    {
        $normalized = (string) preg_replace('/\s+/u', ' ', trim($query));
        if ($normalized === '' || !class_exists(Normalizer::class)) {
            return $normalized;
        }
        $nfc = Normalizer::normalize($normalized, Normalizer::FORM_C);
        return is_string($nfc) ? $nfc : $normalized;
    }

    public static function likePattern(string $normalized): string
    {
        return '%' . str_replace(['!', '%', '_'], ['!!', '!%', '!_'], $normalized) . '%';
    }
}
