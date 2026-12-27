<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Shared\Application\HttpError;

/** Providers own their conflict queries. The trash owns naming and the HTTP conflict response. */
final class TrashRestoreName
{
    /**
     * @param 'title'|'originalName'|'path' $field
     * @param callable(string): mixed $conflictId
     */
    public static function resolve(
        string $original,
        string $field,
        int $maxLength,
        bool $renameOnConflict,
        string $message,
        callable $conflictId,
    ): string {
        $existing = $conflictId($original);
        if (!is_string($existing) || $existing === '') {
            return $original;
        }

        $directory = '';
        $base = $original;
        $extension = '';
        if ($field !== 'title') {
            $info = pathinfo($original);
            $directory = $field === 'path' && ($info['dirname'] ?? '.') !== '.' ? $info['dirname'] . '/' : '';
            $base = $info['filename'];
            $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        }

        $metadata = ['conflictField' => $field, 'existingId' => $existing];
        $available = $maxLength - mb_strlen($directory) - mb_strlen($extension);
        for ($i = 1; $i <= 51; ++$i) {
            $suffix = match ($i) {
                1 => ' (restored)',
                51 => '-' . substr(bin2hex(random_bytes(4)), 0, 6),
                default => " (restored {$i})",
            };
            $remaining = $available - strlen($suffix);
            if ($remaining < 0) {
                continue;
            }
            $candidate = $directory . mb_substr($base, 0, $remaining) . $suffix . $extension;
            if ($conflictId($candidate) !== false) {
                continue;
            }
            if ($renameOnConflict) {
                return $candidate;
            }
            $metadata['suggestedName'] = $candidate;
            break;
        }

        throw new HttpError(409, 'restore_conflict', $message, $metadata);
    }
}
