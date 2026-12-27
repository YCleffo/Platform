<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Privacy\Domain\RetentionCandidate;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Static Core resource matrix, checked against the actual container registrations. */
final readonly class CorePrivacyContributorCoverage
{
    private const RESOURCE_CATEGORIES = [
        'core.person' => 'identity',
        'core.human_account' => 'identity',
        'core.person_contact' => 'identity',
        'core.account_settings' => 'preferences',
        'core.organization_membership' => 'identity',
    ];

    public function __construct(
        private ProcessingPurposeRegistry $purposes,
        private RetentionPolicyRegistry $policies,
        private RetentionCandidateContributorRegistry $candidates,
        private LawfulProcessingBasisContributorRegistry $bases,
        private RetentionDependencyContributorRegistry $dependencies,
        private ProcessingRestrictionContributorRegistry $restrictions,
        private PersonalDataErasureHandlerRegistry $handlers,
        private ?ConnectionInterface $db = null,
    ) {}

    /** @return array<string, string> */
    private function categories(): array
    {
        $categories = self::RESOURCE_CATEGORIES;
        foreach ($this->candidates->inventories() as $inventory) {
            $categories[$inventory->resourceType()] = $inventory->category();
        }
        return $categories;
    }

    /** @return list<string> Machine codes only; no subject data. */
    public function missing(bool $destructive): array
    {
        $missing = [];
        $categories = $this->categories();
        // Readiness must account for installed inventories even before their first subject exists.
        $rootPurpose = false;
        $resourceCovered = [];
        foreach ($this->purposes->codes() as $purposeCode) {
            $purpose = $this->purposes->get($purposeCode);
            /** @var \App\Core\Privacy\Domain\ProcessingPurposeDefinition $purpose */
            $policy = $this->policies->get($purpose->retentionPolicyCode);
            if ($policy?->action === 'anonymize'
                && in_array('identity', $purpose->dataCategories, true)) {
                $rootPurpose = true;
            }
            foreach ($categories as $resourceType => $category) {
                if (!in_array($category, $purpose->dataCategories, true)) {
                    continue;
                }
                $root = in_array($resourceType, ['core.person', 'core.human_account'], true);
                if (($policy?->action === 'anonymize') !== $root) {
                    continue;
                }
                if ($root || in_array($policy?->action, ['delete', 'archive_then_delete'], true)) {
                    $resourceCovered[$resourceType] = true;
                }
                $prefix = $purposeCode . ':' . $resourceType . ':';
                if (!$this->candidates->coversResourcePurpose($resourceType, $purposeCode)) {
                    $missing[] = $prefix . 'retention';
                }
                // The built-in resolver proves consent from runtime rows; all other bases need a contributor.
                if (!$purpose->requiresConsent && !$this->bases->supports($purposeCode, $resourceType)) {
                    $missing[] = $prefix . 'lawful_basis';
                }
                if ($this->restrictions->forScope('purpose', $purposeCode, null) === []) {
                    $missing[] = $prefix . 'restriction';
                }
                if (in_array($resourceType, ['core.person', 'core.human_account',
                    'core.organization_membership'], true) && !$this->dependencies->supports($resourceType)) {
                    $missing[] = $prefix . 'dependency';
                }
                if ($destructive && $policy !== null) {
                    $action = match ($policy->action) {
                        'delete', 'archive_then_delete' => 'delete',
                        'anonymize' => 'anonymize',
                        'pseudonymize' => 'pseudonymize',
                        default => 'custom',
                    };
                    if ($this->handlers->forAction($resourceType, $action) === null) {
                        $missing[] = $prefix . 'erasure_handler';
                    }
                }
            }
        }
        if ($destructive && !$rootPurpose) {
            $missing[] = 'core.person:anonymization_policy';
            $missing[] = 'core.human_account:anonymization_policy';
        }
        if ($destructive) {
            foreach (array_keys($categories) as $resourceType) {
                if (!isset($resourceCovered[$resourceType])) {
                    $missing[] = $resourceType . ':retention_policy';
                }
            }
        }
        sort($missing);
        return array_values(array_unique($missing));
    }

    /**
     * Read-only review of previously completed cases. Anonymized identities are retained by design.
     * An inventory hit needs review: data may have been added after the original case.
     * @param \Closure(string):bool $subjectCoverage
     * @return array{checked:int, findings:array<string,array{resources:list<string>,covered:bool}>, next:?string}
     */
    public function completedCaseResiduals(?string $after, int $limit, \Closure $subjectCoverage): array
    {
        if ($this->db === null || $limit < 1 || $limit > 1000) {
            throw new \DomainException('Erasure inventory unavailable or invalid batch size.');
        }
        $cases = $this->db->createCommand(<<<'SQL'
            SELECT id::text, subject_person_id::text FROM core.privacy_erasure_cases
            WHERE status = 'completed' AND (CAST(:after AS uuid) IS NULL OR id > CAST(:after AS uuid))
            ORDER BY core.privacy_erasure_cases.id LIMIT :limit
            SQL, [':after' => $after, ':limit' => $limit + 1])->queryAll();
        $more = count($cases) > $limit;
        $findings = [];
        $last = null;
        foreach (array_slice($cases, 0, $limit) as $case) {
            $last = (string) $case['id'];
            $types = [];
            foreach ($this->inventory($this->db, (string) $case['subject_person_id']) as $row) {
                $type = (string) $row['resource_type'];
                if (!in_array($type, ['core.person', 'core.human_account'], true)) {
                    $types[$type] = true;
                }
            }
            if ($types !== []) {
                ksort($types);
                $findings[$last] = [
                    'resources' => array_keys($types),
                    'covered' => $subjectCoverage((string) $case['subject_person_id']),
                ];
            }
        }

        return ['checked' => min($limit, count($cases)), 'findings' => $findings, 'next' => $more ? $last : null];
    }

    /** @return list<array<array-key,mixed>> */
    private function inventory(ConnectionInterface $db, string $subjectPersonId): array
    {
        $rows = $db->createCommand(<<<'SQL'
            SELECT 'core.person' AS resource_type, p.id::text AS resource_id
                FROM core.persons p WHERE p.id = CAST(:subject AS uuid)
            UNION ALL SELECT 'core.human_account', a.id::text FROM core.accounts a
                WHERE a.person_id = CAST(:subject AS uuid) AND a.account_type = 'human'
            UNION ALL SELECT 'core.person_contact', c.id::text FROM core.person_contacts c
                WHERE c.person_id = CAST(:subject AS uuid)
            UNION ALL SELECT 'core.account_settings', s.account_id::text
                FROM core.account_settings s JOIN core.accounts a ON a.id = s.account_id
                WHERE a.person_id = CAST(:subject AS uuid) AND a.account_type = 'human'
            UNION ALL SELECT 'core.organization_membership', m.id::text
                FROM core.organization_memberships m WHERE m.person_id = CAST(:subject AS uuid)
            SQL, [':subject' => $subjectPersonId])->queryAll();
        foreach ($this->candidates->inventories() as $inventory) {
            foreach ($inventory->resourceIds($subjectPersonId) as $id) {
                $rows[] = ['resource_type' => $inventory->resourceType(), 'resource_id' => $id];
            }
        }
        return $rows;
    }

    /** @param list<RetentionCandidate> $candidates @return list<string> */
    public function missingForSubject(string $subjectPersonId, array $candidates): array
    {
        if ($this->db === null) {
            return ['coverage_unavailable'];
        }
        $rows = $this->inventory($this->db, $subjectPersonId);
        $categories = $this->categories();
        $byResource = [];
        foreach ($candidates as $candidate) {
            $byResource[$candidate->resourceType . ':' . $candidate->resourceId][] = $candidate;
        }
        $missing = [];
        foreach ($rows as $row) {
            $type = (string) $row['resource_type'];
            $key = $type . ':' . (string) $row['resource_id'];
            $group = $byResource[$key] ?? [];
            if ($group === []) {
                $missing[] = $type . ':retention';
                continue;
            }
            $action = in_array($type, ['core.person', 'core.human_account'], true)
                ? 'anonymize' : 'delete';
            if ($this->handlers->forAction($type, $action) === null) {
                $missing[] = $type . ':erasure_handler';
            }
            if (in_array($type, ['core.person', 'core.human_account',
                'core.organization_membership'], true) && !$this->dependencies->supports($type)) {
                $missing[] = $type . ':dependency';
            }
            foreach ($group as $candidate) {
                $purpose = $this->purposes->get($candidate->purposeCode);
                $policy = $this->policies->get($candidate->retentionPolicyCode);
                if ($purpose === null || $policy === null
                    || ($policy->action !== $action && !($action === 'delete'
                        && $policy->action === 'archive_then_delete'))
                    || (!$purpose->requiresConsent
                        && !$this->bases->supports($candidate->purposeCode, $type))) {
                    $missing[] = $type . ':policy_or_basis';
                }
            }
            $candidatePurposes = array_map(static fn(RetentionCandidate $candidate): string =>
                $candidate->purposeCode, $group);
            foreach ($this->purposes->codes() as $purposeCode) {
                $purpose = $this->purposes->get($purposeCode);
                /** @var \App\Core\Privacy\Domain\ProcessingPurposeDefinition $purpose */
                $policy = $this->policies->get($purpose->retentionPolicyCode);
                $root = $action === 'anonymize';
                if (in_array($categories[$type], $purpose->dataCategories, true)
                    && (($policy?->action === 'anonymize') === $root)
                    && !in_array($purposeCode, $candidatePurposes, true)) {
                    $missing[] = $type . ':purpose_coverage';
                }
            }
        }
        sort($missing);
        return array_values(array_unique($missing));
    }
}
