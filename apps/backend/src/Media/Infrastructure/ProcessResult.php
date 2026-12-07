<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

/** Captured result of a bounded child process. Output is truncated, never logged raw. */
final readonly class ProcessResult
{
    public function __construct(
        public int $exitCode,
        public string $stdout,
        public string $stderr,
        public bool $timedOut,
        public float $durationSeconds,
    ) {}

    public function successful(): bool
    {
        return !$this->timedOut && $this->exitCode === 0;
    }

    public function lastErrorLine(): string
    {
        $lines = preg_split('/\R/', trim($this->stderr)) ?: [];
        $line = trim((string) end($lines));
        return mb_substr(preg_replace('/[^\x20-\x7E]+/', ' ', $line) ?? '', 0, 300);
    }
}
