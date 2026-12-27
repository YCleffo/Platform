<?php

declare(strict_types=1);

namespace ControlPlane\Shared\Application;

/** Raised after a whole batch was processed, so that the failed items stay visible to operators. */
final class BatchIncomplete extends \RuntimeException
{
    public function __construct(public readonly string $operation, public readonly int $failed)
    {
        parent::__construct(sprintf('Batch "%s" finished with %d failed item(s).', $operation, $failed));
    }
}
