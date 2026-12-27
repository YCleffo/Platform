<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use DomainException;

/** Covers dependent rows inside an approved subject erasure item. */
final readonly class ErasureResourceGuard
{
    public function __construct(
        private LegalHoldService $holds,
        private ProcessingBlockPolicy $blocks,
        private ProcessingPurposeRegistry $purposes,
    ) {}

    /** @param list<string> $ids */
    public function assertReleased(string $category, string $subject, string $type, array $ids): void
    {
        if ($ids === []) {
            return;
        }
        $codes = array_values(array_filter($this->purposes->codes(), fn(string $code): bool =>
            in_array($category, $this->purposes->get($code)?->dataCategories ?? [], true)));
        $blocked = $this->blocks->excludedResources([$subject], $type, $codes);
        if ($blocked === null || array_intersect($ids, $blocked) !== []) {
            throw new DomainException('Processing a dependent resource is blocked.');
        }
        foreach ($codes ?: [null] as $purpose) {
            if ($this->holds->findForResources($subject, $type, $ids, $purpose) !== null) {
                throw new DomainException('A dependent resource is protected.');
            }
        }
    }
}
