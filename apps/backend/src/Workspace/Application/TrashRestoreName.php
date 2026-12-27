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

        $base = $original;
        $extension = '';
        if ($field !== 'title') {
            $info = pathinfo($original);
            $directory = $field === 'path' && ($info['dirname'] ?? '.') !== '.' ? $info['dirname'] . '/' : '';
            $base = $directory . $info['filename'];
            $extension = isset($info['extension']) && $info['extension'] !== '' ? '.' . $info['extension'] : '';
        }

        for ($i = 1; $i <= 51; ++$i) {
            $suffix = match ($i) {
                1 => ' (restored)',
                51 => '-' . substr(bin2hex(random_bytes(4)), 0, 6),
                default => " (restored {$i})",
            };
            $candidate = $field === 'title'
                ? mb_substr($base, 0, $maxLength - strlen($suffix)) . $suffix
                : mb_substr($base . $suffix . $extension, 0, $maxLength);
            if ($i === 51 || $conflictId($candidate) === false) {
                break;
            }
        }

        if (!$renameOnConflict) {
            throw new HttpError(409, 'restore_conflict', $message, [
                'conflictField' => $field,
                'existingId' => $existing,
                'suggestedName' => $candidate,
            ]);
        }

        return $candidate;
    }
}
