<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Time\Application\ClockInterface;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Whitelisted, bounded lifecycle queries. Never accepts a table name from a caller. */
final readonly class PrivacyCleanupService
{
    private const CATEGORIES = [
        'audit', 'outbox', 'inbox', 'dsar_events', 'dsar_deadlines', 'dsar_executions',
        'processing_blocks', 'legal_holds', 'retention_decisions', 'auth_sessions',
        'destruction_evidence', 'consent_audit',
    ];

    public function __construct(
        private ConnectionInterface $db,
        private ClockInterface $clock,
        private PrivacyCleanupPolicy $policy,
        private ?DestructionEvidencePolicy $evidence = null,
    ) {}

    /** @return list<string> */
    public static function categories(): array
    {
        return self::CATEGORIES;
    }

    /** @return array{category:string,selected:int,deleted:int,dryRun:bool} */
    public function execute(string $category, int $limit = 100, bool $dryRun = true): array
    {
        if (!in_array($category, self::CATEGORIES, true) || $limit < 1 || $limit > 1000) {
            throw new DomainException('Invalid privacy cleanup batch.');
        }
        $days = $this->policy->days($category);
        if ($days === null && $category !== 'destruction_evidence') {
            throw new DomainException('Privacy cleanup retention policy is missing.');
        }
        $now = $this->clock->now();
        $params = [':now' => $now->format(DATE_ATOM), ':limit' => $limit];
        if ($days !== null) {
            $params[':cutoff'] = $now->modify('-' . $days . ' days')->format(DATE_ATOM);
        }
        if ($category === 'consent_audit') {
            $auditDays = $this->policy->days('audit') ?? throw new DomainException('Audit retention policy is missing.');
            $params[':audit_cutoff'] = $now->modify('-' . $auditDays . ' days')->format(DATE_ATOM);
        }
        [$table, $where] = self::definition($category);
        $select = "SELECT e.id FROM core.{$table} e WHERE {$where} ORDER BY e.id LIMIT CAST(:limit AS integer)";
        if ($dryRun) {
            $selected = (int) $this->db->createCommand(
                "SELECT count(*) FROM ({$select}) eligible",
                $params,
            )->queryScalar();
            return ['category' => $category, 'selected' => $selected,
                'deleted' => 0, 'dryRun' => true];
        }
        return $this->db->transaction(function () use ($category, $days, $table, $where, $params): array {
            $sql = <<<SQL
                WITH selected AS (
                    SELECT e.id FROM core.{$table} e WHERE {$where}
                    ORDER BY e.id FOR UPDATE SKIP LOCKED LIMIT CAST(:limit AS integer)
                )
                DELETE FROM core.{$table} d USING selected s WHERE d.id = s.id
                SQL;
            $this->db->createCommand("SET LOCAL app.privacy_lifecycle = 'on'")->execute();
            $deleted = $category === 'destruction_evidence'
                ? $this->retireEvidence($where, $params)
                : $this->db->createCommand($sql, $params)->execute();
            $this->db->createCommand("SET LOCAL app.privacy_lifecycle = 'off'")->execute();
            $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_cleanup_runs (category_code, deleted_count, policy_days)
                VALUES (:category, :count, :days)
                SQL, [':category' => $category, ':count' => $deleted, ':days' => $days])->execute();
            return ['category' => $category, 'selected' => $deleted,
                'deleted' => $deleted, 'dryRun' => false];
        });
    }

    /** @param array<non-empty-string,int|string> $params */
    private function retireEvidence(string $where, array $params): int
    {
        $evidence = $this->evidence ?? throw new DomainException('Destruction evidence policy is missing.');
        $rows = $this->db->createCommand(<<<SQL
            WITH selected AS (
                SELECT e.* FROM core.privacy_destruction_evidence e WHERE {$where}
                ORDER BY e.id FOR UPDATE SKIP LOCKED LIMIT CAST(:limit AS integer)
            )
            UPDATE core.privacy_erasure_items i SET evidence_retired = true
            FROM selected s WHERE i.id = s.item_id
            RETURNING s.id::text, i.resource_type, i.resource_id::text, s.resource_reference_hash, s.reference_key_id
            SQL, $params)->queryAll();
        $ids = [];
        foreach ($rows as $row) {
            if (!$evidence->matchesReference(
                (string) $row['resource_type'],
                (string) $row['resource_id'],
                (string) $row['resource_reference_hash'],
                $row['reference_key_id'] === null ? null : (string) $row['reference_key_id'],
            )) {
                throw new DomainException('Invalid destruction evidence.');
            }
            $ids[] = (string) $row['id'];
        }
        if ($ids === []) {
            return 0;
        }
        $deleted = $this->db->createCommand(
            'DELETE FROM core.privacy_destruction_evidence WHERE id = ANY(CAST(:ids AS uuid[]))',
            [':ids' => '{' . implode(',', $ids) . '}'],
        )->execute();
        if ($deleted !== count($ids)) {
            throw new DomainException('Incomplete destruction evidence cleanup.');
        }
        return $deleted;
    }

    /** @return array{string,string} */
    private static function definition(string $category): array
    {
        $activeHold = "h.released_at IS NULL AND (h.expires_at IS NULL OR h.expires_at > CAST(:now AS timestamptz))";
        $globalHold = "NOT EXISTS (SELECT 1 FROM core.privacy_legal_holds h WHERE {$activeHold})";
        $subjectHold = static fn(string $subject): string =>
            "NOT EXISTS (SELECT 1 FROM core.privacy_legal_holds h WHERE {$activeHold} AND h.subject_person_id = {$subject})";
        $request = '(SELECT r.subject_person_id FROM core.data_subject_requests r WHERE r.id = e.request_id)';
        $terminalRequest = "EXISTS (SELECT 1 FROM core.data_subject_requests r
            WHERE r.id = e.request_id AND r.status IN ('completed','partially_completed','rejected')
                AND r.completed_at < CAST(:cutoff AS timestamptz))";
        return match ($category) {
            'audit' => ['audit_events', "e.occurred_at < CAST(:cutoff AS timestamptz)
                AND COALESCE(e.resource_type,'') NOT IN ('core.account_consent','core.privacy_consent','core.privacy_distribution_consent')
                AND e.action NOT LIKE 'privacy.consent.%'
                AND {$globalHold}"],
            'consent_audit' => ['audit_events', "e.occurred_at < CAST(:audit_cutoff AS timestamptz)
                AND e.success AND e.resource_type='core.privacy_consent'
                AND e.action IN ('privacy.consent.granted','privacy.consent.withdrawn')
                AND EXISTS (SELECT 1 FROM core.privacy_consents c
                    WHERE c.id::text=e.resource_id AND NOT c.legacy_record
                        AND c.withdrawn_at < CAST(:cutoff AS timestamptz)
                        AND (c.retention_until IS NULL OR c.retention_until < CAST(:now AS timestamptz)))
                AND {$globalHold}"],
            'outbox' => ['outbox_events', "e.status IN ('published','dead')
                AND COALESCE(e.published_at,e.occurred_at) < CAST(:cutoff AS timestamptz)
                AND {$globalHold}"],
            'inbox' => ['inbox_events', "e.status IN ('processed','dead')
                AND COALESCE(e.processed_at,e.received_at) < CAST(:cutoff AS timestamptz)
                AND {$globalHold}"],
            'dsar_events' => ['data_subject_request_events',
                "e.occurred_at < CAST(:cutoff AS timestamptz)
                AND {$terminalRequest} AND " . $subjectHold($request)],
            'dsar_deadlines' => ['data_subject_request_deadlines',
                "e.created_at < CAST(:cutoff AS timestamptz)
                AND {$terminalRequest} AND " . $subjectHold($request)],
            'dsar_executions' => ['data_subject_request_executions',
                "e.created_at < CAST(:cutoff AS timestamptz)
                AND {$terminalRequest} AND " . $subjectHold($request)],
            'processing_blocks' => ['privacy_processing_blocks',
                "COALESCE(e.released_at,e.expires_at) < CAST(:cutoff AS timestamptz)
                AND (e.released_at IS NOT NULL OR e.expires_at < CAST(:now AS timestamptz))
                AND " . $subjectHold('e.subject_person_id')],
            'legal_holds' => ['privacy_legal_holds',
                "COALESCE(e.released_at,e.expires_at) < CAST(:cutoff AS timestamptz)
                AND NOT EXISTS (SELECT 1 FROM core.privacy_retention_decisions d WHERE d.legal_hold_id = e.id)
                AND " . $subjectHold('e.subject_person_id')],
            'retention_decisions' => ['privacy_retention_decisions',
                "e.evaluated_at < CAST(:cutoff AS timestamptz)
                AND " . $subjectHold('e.subject_person_id')],
            'auth_sessions' => ['auth_sessions',
                "COALESCE(e.revoked_at,e.expires_at) < CAST(:cutoff AS timestamptz)
                AND " . $subjectHold('(SELECT a.person_id FROM core.accounts a WHERE a.id = e.account_id)')],
            'destruction_evidence' => ['privacy_destruction_evidence',
                "e.evidence_retain_until < CAST(:now AS timestamptz)
                AND e.executed_at + interval '3 years' < CAST(:now AS timestamptz)
                AND NOT EXISTS (SELECT 1 FROM core.privacy_legal_destruction_packages p
                    WHERE p.evidence_id = e.id AND p.retain_until >= CAST(:now AS timestamptz))
                AND " . $subjectHold('(SELECT c.subject_person_id FROM core.privacy_erasure_cases c WHERE c.id = e.case_id)')],
            default => throw new DomainException('Unknown privacy cleanup category.'),
        };
    }
}
