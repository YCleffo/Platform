<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** Optional read-only diagnostic for an erasure handler. Never include identifiers or free text. */
interface ErasurePreflight
{
    /** @return list<string> Fixed machine codes for current obstacles. */
    public function erasureBlockers(string $subjectPersonId): array;
}
