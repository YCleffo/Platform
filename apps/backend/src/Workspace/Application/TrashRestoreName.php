<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Core\Internationalization\Application\TranslationService;
use App\Shared\Application\FileName;
use App\Shared\Application\HttpError;

/** Providers own their conflict queries. The trash owns naming and the HTTP conflict response. */
final readonly class TrashRestoreName
{
    public function __construct(
        private TranslationService $translations,
        private ?string $locale,
        private bool $renameOnConflict,
    ) {}

    /**
     * @param 'title'|'originalName'|'path' $field
     * @param callable(string): mixed $conflictId
     */
    public function resolve(
        string $original,
        string $field,
        int $maxLength,
        string $message,
        callable $conflictId,
    ): string {
        $existing = $conflictId($original);
        if (!is_string($existing) || $existing === '') {
            return $original;
        }

        $metadata = ['conflictField' => $field, 'existingId' => $existing];
        for ($i = 1; $i <= 51; ++$i) {
            $suffix = match ($i) {
                1 => ' (' . $this->translations->forAccount('workspace.trash.restored', $this->locale) . ')',
                51 => '-' . substr(bin2hex(random_bytes(4)), 0, 6),
                default => ' (' . $this->translations->forAccount('workspace.trash.restored_number', $this->locale, ['number' => $i]) . ')',
            };
            $remaining = $maxLength - mb_strlen($suffix);
            if ($remaining < 0) {
                continue;
            }
            $candidate = $field === 'title'
                ? mb_substr($original, 0, $remaining) . $suffix
                : FileName::withSuffix($original, $suffix, $maxLength);
            if ($candidate === null || $conflictId($candidate) !== false) {
                continue;
            }
            if ($this->renameOnConflict) {
                return $candidate;
            }
            $metadata['suggestedName'] = $candidate;
            break;
        }

        throw new HttpError(409, 'restore_conflict', $message, $metadata);
    }
}
