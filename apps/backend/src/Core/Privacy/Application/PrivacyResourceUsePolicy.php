<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

/** Shared application boundary for purpose and resource scoped processing blocks. */
final readonly class PrivacyResourceUsePolicy
{
    public function __construct(
        private ProcessingBlockPolicy $blocks,
        private ProcessingPurposeRegistry $purposes,
    ) {}

    public function allowed(
        string $subjectPersonId,
        string $resourceType,
        string $resourceId,
        string $category,
    ): bool {
        return $this->allowedResources([$resourceId => $subjectPersonId], $resourceType, $category) !== [];
    }

    /**
     * @param array<string,string> $subjects Resource ID => subject person ID
     * @return array<string,string> Allowed resource ID => subject person ID
     */
    public function allowedResources(array $subjects, string $resourceType, string $category): array
    {
        if ($subjects === []) {
            return [];
        }
        $requests = [];
        foreach ($subjects as $id => $subject) {
            $requests[] = ['subject' => $subject, 'resource' => $id];
        }
        foreach ($this->blocks->blockedResources($requests, $resourceType, $this->purposeCodes($category)) as $blocked) {
            if ($blocked === null || !isset($subjects[$blocked])) {
                throw new \UnexpectedValueException('Invalid processing block resource.');
            }
            unset($subjects[$blocked]);
        }
        return $subjects;
    }

    /**
     * A shared resource can be restricted for just one participant.
     * @param list<array{subject:string,resource:string}> $requests
     * @return array<string,array<string,true>> Blocked people by resource ID.
     */
    public function blockedPairs(array $requests, string $resourceType, string $category): array
    {
        $blocked = [];
        foreach ($this->blocks->blockedPairs($requests, $resourceType, $this->purposeCodes($category)) as $pair) {
            if ($pair['resource'] === null) {
                throw new \UnexpectedValueException('Invalid processing block resource.');
            }
            $blocked[$pair['resource']][$pair['subject']] = true;
        }
        return $blocked;
    }

    /**
     * @param list<string> $subjects
     * @return list<string>|null Excluded resource IDs, or null when the category is unavailable.
     */
    public function excludedResources(array $subjects, string $resourceType, string $category): ?array
    {
        return $this->blocks->excludedResources($subjects, $resourceType, $this->purposeCodes($category));
    }

    /** @return list<string> */
    private function purposeCodes(string $category): array
    {
        $purposes = [];
        foreach ($this->purposes->codes() as $code) {
            if (in_array($category, $this->purposes->get($code)?->dataCategories ?? [], true)) {
                $purposes[] = $code;
            }
        }
        return $purposes;
    }
}
