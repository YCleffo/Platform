<?php

declare(strict_types=1);

namespace App\Shared\Application;

final class FileName
{
    /** Null means even the directory, suffix and extension alone would exceed the limit. */
    public static function withSuffix(string $name, string $suffix, int $maxLength): ?string
    {
        $info = pathinfo($name);
        $directory = ($info['dirname'] ?? '.') === '.' ? '' : $info['dirname'] . '/';
        $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        $remaining = $maxLength - mb_strlen($directory . $suffix . $extension);
        if ($remaining < 0) {
            return null;
        }
        return $directory . mb_substr($info['filename'], 0, $remaining) . $suffix . $extension;
    }
}
