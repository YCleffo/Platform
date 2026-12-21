<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

interface ProcessingBlockPolicy
{
    public function isBlocked(string $subjectPersonId, ?string $purposeCode = null, ?string $resourceType = null, ?string $resourceId = null): bool;

    /**
     * @param list<array{subject:string,resource:?string}> $requests
     * @param list<string> $purposeCodes
     * @return list<?string> Blocked resource IDs in this request, including a null subject-only resource.
     */
    public function blockedResources(array $requests, ?string $resourceType, array $purposeCodes): array;

    /**
     * @param list<array{subject:string,resource:?string}> $requests
     * @param list<string> $purposeCodes
     * @return list<array{subject:string,resource:?string}>
     */
    public function blockedPairs(array $requests, ?string $resourceType, array $purposeCodes): array;

    /**
     * @param list<string> $subjects
     * @param list<string> $purposeCodes
     * @return list<string>|null Excluded resource IDs, or null when an entire subject or purpose is restricted.
     */
    public function excludedResources(array $subjects, string $resourceType, array $purposeCodes): ?array;
}
