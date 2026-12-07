<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingError;
use FilesystemIterator;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;

/** Short-lived private workspace for one media job. */
final class MediaTempDirectory
{
    private string $path;
    private bool $removed = false;

    private function __construct(string $path)
    {
        $this->path = $path;
    }

    public static function create(): self
    {
        $base = rtrim(sys_get_temp_dir(), DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR
            . 'platform-media-' . bin2hex(random_bytes(12));
        if (!mkdir($base, 0700, true) && !is_dir($base)) {
            throw MediaProcessingError::transient('temporary_storage_unavailable');
        }
        return new self($base);
    }

    public function path(): string
    {
        return $this->path;
    }

    public function file(string $name): string
    {
        if (preg_match('/\A[a-z0-9][a-z0-9._-]{0,80}\z/', $name) !== 1) {
            throw MediaProcessingError::permanent('temporary_path_invalid');
        }
        return $this->path . DIRECTORY_SEPARATOR . $name;
    }

    public function cleanup(): void
    {
        if ($this->removed) {
            return;
        }
        $this->removed = true;
        if (!is_dir($this->path)) {
            return;
        }
        $iterator = new RecursiveIteratorIterator(
            new RecursiveDirectoryIterator($this->path, FilesystemIterator::SKIP_DOTS),
            RecursiveIteratorIterator::CHILD_FIRST,
        );
        foreach ($iterator as $entry) {
            if (!$entry instanceof \SplFileInfo) {
                continue;
            }
            if ($entry->isLink() || $entry->isFile()) {
                @unlink($entry->getPathname());
            } elseif ($entry->isDir()) {
                @rmdir($entry->getPathname());
            }
        }
        @rmdir($this->path);
    }
}
