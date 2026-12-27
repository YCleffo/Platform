<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionCursor;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Shared bounded entry point for manual and scheduled retention evaluation. */
final readonly class RetentionBatchEvaluator
{
    public function __construct(
        private RetentionCandidateContributorRegistry $candidates,
        private RetentionDecisionService $decisions,
        private ConnectionInterface $db,
    ) {}

    /** @return array{candidates:int, groups:int, counts:array<string,int>, complete:bool} */
    public function evaluate(int $limit): array
    {
        if ($limit < 1 || $limit > 1000) {
            throw new \InvalidArgumentException('Invalid retention limit.');
        }
        return $this->db->transaction(function () use ($limit): array {
            $scan = $this->db->createCommand(
                'SELECT through_id, subject_id, contributor_code, resource_id, purpose_code
                 FROM core.privacy_retention_scan WHERE singleton FOR UPDATE',
            )->queryOne();
            if (!is_array($scan)) {
                throw new DomainException('Missing retention scan checkpoint.');
            }
            $through = $scan['through_id'] ?? $this->db->createCommand(
                'SELECT id FROM core.persons ORDER BY id DESC LIMIT 1',
            )->queryScalar();
            if (!is_string($through)) {
                return $this->report([], true);
            }

            $subject = $scan['subject_id'];
            $after = $scan['contributor_code'] === null ? null : new RetentionCursor(
                (string) $scan['contributor_code'],
                (string) $scan['resource_id'],
                (string) $scan['purpose_code'],
            );
            // Bound both work and empty subject scans. A new pass revisits late commits behind the cursor.
            $people = $this->db->createCommand(
                'SELECT id FROM core.persons WHERE id <= CAST(:through AS uuid)
                 AND (CAST(:subject AS uuid) IS NULL OR id ' . ($after === null ? '>' : '>=') . ' CAST(:subject AS uuid))
                 ORDER BY id LIMIT :limit',
                [':subject' => $subject, ':through' => $through, ':limit' => $limit + 1],
            )->queryAll();
            $items = [];
            $position = null;
            $complete = true;
            foreach ($people as $index => $person) {
                $remaining = $limit - count($items);
                if ($index === $limit || $remaining < 1) {
                    $complete = false;
                    break;
                }
                $id = (string) $person['id'];
                $page = $this->candidates->page($remaining + 1, $id, $id === $subject ? $after : null);
                $subject = $id;
                if (count($page) > $remaining) {
                    $complete = false;
                    array_pop($page);
                    $position = $page[$remaining - 1];
                }
                array_push($items, ...$page);
                if (!$complete) {
                    break;
                }
            }
            $report = $this->report($items, $complete);
            $this->db->createCommand(<<<'SQL'
                UPDATE core.privacy_retention_scan SET through_id = :through, subject_id = :subject,
                    contributor_code = :contributor, resource_id = :resource, purpose_code = :purpose
                WHERE singleton
                SQL, [':through' => $complete ? null : $through, ':subject' => $complete ? null : $subject,
                ':contributor' => $position?->contributorCode, ':resource' => $position?->resourceId,
                ':purpose' => $position?->purposeCode])->execute();
            return $report;
        });
    }

    /**
     * @param list<RetentionCandidate> $candidates
     * @return array{candidates:int, groups:int, counts:array<string,int>, complete:bool}
     */
    private function report(array $candidates, bool $complete): array
    {
        $groups = [];
        foreach ($candidates as $candidate) {
            $groups[implode(':', [$candidate->subjectPersonId, $candidate->resourceType,
                $candidate->resourceId])][] = $candidate;
        }
        $counts = [];
        foreach ($groups as $group) {
            $evaluation = $this->decisions->evaluateResource($group);
            /** @var array{decisions: list<\App\Core\Privacy\Domain\RetentionDecision>, aggregate: string} $evaluation */
            foreach ($evaluation['decisions'] as $decision) {
                $counts[$decision->code] = ($counts[$decision->code] ?? 0) + 1;
            }
        }
        ksort($counts);
        return ['candidates' => count($candidates), 'groups' => count($groups), 'counts' => $counts, 'complete' => $complete];
    }
}
