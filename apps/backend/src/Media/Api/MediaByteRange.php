<?php

declare(strict_types=1);

namespace App\Media\Api;

use RangeException;

final class MediaByteRange
{
    /** @return array{int, int}|null */
    public static function parse(string $header, int $size): ?array
    {
        $header = trim($header);
        // Unknown range units and multi-range requests use the full representation.
        if (strncasecmp($header, 'bytes=', 6) !== 0 || str_contains($header, ',')) {
            return null;
        }
        if ($size <= 0 || preg_match('/\Abytes=(\d*)-(\d*)\z/i', $header, $parts) !== 1) {
            throw new RangeException();
        }

        $last = $size - 1;
        if ($parts[1] === '') {
            $suffix = (int) $parts[2];
            if ($suffix <= 0) {
                throw new RangeException();
            }
            return [max(0, $size - $suffix), $last];
        }

        $start = (int) $parts[1];
        $end = $parts[2] === '' ? $last : min((int) $parts[2], $last);
        if ($start > $end) {
            throw new RangeException();
        }
        return [$start, $end];
    }
}
