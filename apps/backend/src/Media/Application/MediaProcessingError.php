<?php

declare(strict_types=1);

namespace App\Media\Application;

use RuntimeException;

/** Deterministic failure for one media operation. Permanent failures are not retried. */
final class MediaProcessingError extends RuntimeException
{
    public function __construct(
        public readonly string $reasonCode,
        public readonly bool $permanent = false,
        ?string $detail = null,
    ) {
        parent::__construct($detail ?? $reasonCode);
    }

    public static function transient(string $reasonCode, ?string $detail = null): self
    {
        return new self($reasonCode, false, $detail);
    }

    public static function permanent(string $reasonCode, ?string $detail = null): self
    {
        return new self($reasonCode, true, $detail);
    }
}
