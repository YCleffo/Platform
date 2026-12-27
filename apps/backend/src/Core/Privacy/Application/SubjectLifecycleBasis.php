<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\RetentionCandidate;

abstract readonly class SubjectLifecycleBasis implements LawfulProcessingBasisContributor
{
    protected function __construct(
        private SubjectLifecycle $subjects,
        private ProcessingPurposeRegistry $purposes,
        private string $resourceType,
        private string $category,
    ) {}

    final public function code(): string
    {
        return $this->resourceType . '_basis';
    }

    final public function supports(string $purposeCode, string $resourceType): bool
    {
        if ($resourceType !== $this->resourceType) {
            return false;
        }
        $purpose = $this->purposes->get($purposeCode);
        return $purpose !== null
            && !$purpose->requiresConsent
            && in_array($this->category, $purpose->dataCategories, true);
    }

    final public function resolve(RetentionCandidate $candidate): string
    {
        if (!$this->supports($candidate->purposeCode, $candidate->resourceType)) {
            return 'unknown';
        }
        return $this->subjects->accountOrMembershipBasis($candidate->subjectPersonId);
    }
}
