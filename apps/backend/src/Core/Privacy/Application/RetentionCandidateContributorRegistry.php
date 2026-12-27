<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\MachineCode;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use DomainException;

final readonly class RetentionCandidateContributorRegistry
{
    /** @var array<string, RetentionCandidateContributor> */
    private array $contributors;

    /** @param iterable<RetentionCandidateContributor> $contributors */
    public function __construct(iterable $contributors = [])
    {
        $found = [];
        foreach ($contributors as $contributor) {
            MachineCode::assert($contributor->code());
            if (isset($found[$contributor->code()])) {
                throw new DomainException('Duplicate retention candidate contributor.');
            }
            $found[$contributor->code()] = $contributor;
        }
        $this->contributors = $found;
    }

    /** @return list<RetentionCandidate> */
    public function collect(int $limit, ?string $subjectPersonId = null): array
    {
        return $this->enumerate($limit, $subjectPersonId, false, null);
    }

    /** @return list<RetentionCandidate> */
    public function page(int $limit, string $subjectPersonId, ?RetentionCursor $after): array
    {
        return $this->enumerate($limit, $subjectPersonId, true, $after);
    }

    /** @return list<RetentionCandidate> */
    private function enumerate(int $limit, ?string $subjectPersonId, bool $paged, ?RetentionCursor $after): array
    {
        if ($limit < 1 || $limit > 1001) {
            throw new DomainException('Retention batch must be between 1 and 1001.');
        }
        $result = [];
        $contributors = $this->contributors;
        if ($paged) {
            ksort($contributors, SORT_STRING);
        }
        foreach ($contributors as $contributor) {
            if ($after !== null && strcmp($contributor->code(), $after->contributorCode) < 0) {
                continue;
            }
            $position = $contributor->code() === $after?->contributorCode ? $after : null;
            $remaining = $limit - count($result);
            if ($paged) {
                if (!$contributor instanceof PagedRetentionCandidateContributor) {
                    throw new DomainException('Scheduled retention requires ordered contributors.');
                }
                $items = $contributor->candidates($remaining, $subjectPersonId, $position);
            } else {
                $items = $contributor->candidates($remaining, $subjectPersonId);
            }
            foreach ($items as $candidate) {
                /** @var mixed $candidate */
                if (!$candidate instanceof RetentionCandidate || $candidate->contributorCode !== $contributor->code()
                    || !$contributor->supportsPurpose($candidate->purposeCode)
                    || ($subjectPersonId !== null && $candidate->subjectPersonId !== $subjectPersonId)) {
                    throw new DomainException('Invalid retention candidate contributor output.');
                }
                if ($paged) {
                    if ($position?->covers($candidate->resourceId, $candidate->purposeCode)) {
                        throw new DomainException('Unordered retention candidates.');
                    }
                    $position = new RetentionCursor($candidate->contributorCode, $candidate->resourceId, $candidate->purposeCode);
                }
                $result[] = $candidate;
                if (count($result) === $limit) {
                    return $result;
                }
            }
        }
        return $result;
    }

    /**
     * Readiness and case planning require the same complete set, independent of the scheduled scan.
     * @param list<string> $purposeCodes
     * @return non-empty-list<RetentionCandidate>
     */
    public function forErasure(string $subjectPersonId, array $purposeCodes, ?CorePrivacyContributorCoverage $coverage): array
    {
        if (!$this->available() || !$this->coversAll($purposeCodes)
            || $purposeCodes === []) {
            throw new DomainException('Erasure candidate coverage is incomplete.');
        }
        $all = $this->collect(1001, $subjectPersonId);
        if ($all === [] || count($all) > 1000) {
            throw new DomainException('Erasure candidate set is missing or exceeds safe batch.');
        }
        if ($coverage !== null
            && $coverage->missingForSubject($subjectPersonId, $all) !== []) {
            throw new DomainException('Erasure contributor coverage is incomplete for subject.');
        }
        return $all;
    }

    /** @return iterable<RetentionResourceInventory> */
    public function inventories(): iterable
    {
        foreach ($this->contributors as $contributor) {
            if ($contributor instanceof RetentionResourceInventory) {
                yield $contributor;
            }
        }
    }

    public function available(): bool
    {
        return $this->contributors !== [];
    }

    public function coversResourcePurpose(string $resourceType, string $purposeCode): bool
    {
        foreach ($this->contributors as $contributor) {
            try {
                if (method_exists($contributor, 'resourceType')
                    && $contributor->resourceType() === $resourceType
                    && $contributor->supportsPurpose($purposeCode)) {
                    return true;
                }
            } catch (\Throwable) {
                return false;
            }
        }
        return false;
    }

    /** @param list<string> $purposeCodes */
    public function coversAll(array $purposeCodes): bool
    {
        foreach ($purposeCodes as $purposeCode) {
            $covered = false;
            foreach ($this->contributors as $contributor) {
                try {
                    $supports = $contributor->supportsPurpose($purposeCode);
                } catch (\Throwable) {
                    return false;
                }
                if ($supports) {
                    $covered = true;
                    break;
                }
            }
            if (!$covered) {
                return false;
            }
        }
        return true;
    }
}
