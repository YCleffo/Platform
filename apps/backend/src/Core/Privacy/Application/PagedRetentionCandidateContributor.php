<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;

interface PagedRetentionCandidateContributor extends RetentionCandidateContributor
{
    /**
     * For a given subject return candidates in ascending (resource UUID, purpose code) order,
     * excluding the supplied position, even if the corresponding resource has since disappeared.
     * @return iterable<RetentionCandidate>
     */
    public function candidates(int $limit, ?string $subjectPersonId = null, ?RetentionCursor $after = null): iterable;
}
