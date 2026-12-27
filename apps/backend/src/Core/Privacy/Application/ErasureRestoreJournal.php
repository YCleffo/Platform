<?php

declare(strict_types=1);

namespace App\Core\Privacy\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * The journal stays outside the snapshot. Compare item identities rather than timestamps:
 * a transaction can have started before the backup snapshot and committed after it.
 */
final readonly class ErasureRestoreJournal
{
    public function __construct(
        private ConnectionInterface $db,
        private DestructionEvidencePolicy $policy,
        private ErasureExecutor $executor,
        private LegalHoldService $holds,
    ) {}

    public function export(string $installationId): string
    {
        $items = $this->db->createCommand(<<<'SQL'
            SELECT i.case_id::text, i.id::text, c.subject_person_id::text, c.reason_code,
                i.status, i.resource_type, i.resource_id::text, i.planned_action, i.policy_code,
                i.evidence_retired, e.resource_reference_hash, e.reference_key_id,
                (SELECT jsonb_agg(to_jsonb(p) - 'item_id' ORDER BY p.purpose_code, p.contributor_code)::text
                 FROM core.privacy_erasure_item_purposes p WHERE p.item_id=i.id) AS purposes
            FROM core.privacy_erasure_items i
            JOIN core.privacy_erasure_cases c ON c.id=i.case_id
            LEFT JOIN core.privacy_destruction_evidence e ON e.item_id=i.id AND e.case_id=i.case_id
                AND e.resource_type=i.resource_type AND e.policy_code=i.policy_code AND e.action=i.planned_action
            WHERE EXISTS (SELECT 1 FROM core.privacy_erasure_items done WHERE done.case_id=i.case_id AND done.status='completed')
            ORDER BY CASE i.resource_type WHEN 'core.person' THEN 2 WHEN 'core.human_account' THEN 1 ELSE 0 END,
                COALESCE((CAST(:referenced AS jsonb) ->> i.resource_type)::int, 0), e.executed_at, i.id
            SQL, [':referenced' => $this->executor->executionOrderJson()])->queryAll();
        foreach ($items as $item) {
            if ($item['status'] !== 'completed') {
                continue;
            }
            if (!is_string($item['purposes']) || !$this->verifiedEvidence($item)) {
                throw new DomainException('Cannot export an incomplete destruction journal.');
            }
        }
        return $this->policy->sealJournal($installationId, json_encode($items, JSON_THROW_ON_ERROR));
    }

    /** @param array<array-key,mixed> $row */
    private function verifiedEvidence(array $row): bool
    {
        if ($row['evidence_retired'] === true) {
            return $row['resource_reference_hash'] === null;
        }
        return is_string($row['resource_reference_hash']) && $this->policy->matchesReference(
            (string) $row['resource_type'],
            (string) $row['resource_id'],
            $row['resource_reference_hash'],
            $row['reference_key_id'] === null ? null : (string) $row['reference_key_id'],
        );
    }

    /** @return list<array<array-key,mixed>> */
    public function verify(string $installationId, string $sealed): array
    {
        $items = json_decode($this->policy->openJournal($installationId, $sealed), true, 8, JSON_THROW_ON_ERROR);
        if (!is_array($items) || !array_is_list($items)) {
            throw new DomainException('Invalid restore journal.');
        }
        $known = [];
        foreach ($items as $item) {
            if (!is_array($item) || !isset($item['id']) || !is_string($item['id'])) {
                throw new DomainException('Invalid restore journal entry.');
            }
            if (self::evidenced($item)) {
                $known[$item['id']] = true;
            }
        }
        $completed = $this->db->createCommand("SELECT id::text FROM core.privacy_erasure_items WHERE status='completed'")->queryAll();
        foreach ($completed as $row) {
            if (!isset($known[(string) $row['id']])) {
                throw new DomainException('Restore journal omits a completed erasure.');
            }
        }
        /** @var list<array<array-key,mixed>> $items */
        return $items;
    }

    /**
     * Every item is committed on its own: one unresolved subject must not bring back the data of all the others.
     */
    public function replay(string $installationId, AuthenticatedIdentity $actor, string $sealed): ErasureReplayResult
    {
        $items = $this->verify($installationId, $sealed);
        $lock = "hashtextextended('privacy.erasure.restore', 0)";
        $this->db->createCommand("SELECT pg_advisory_lock($lock)")->queryScalar();
        try {
            // Unfinished work first, otherwise its case would be completed by the items that are already evidenced.
            foreach ($items as $item) {
                if (!self::evidenced($item) && $this->knowsSubject($item)) {
                    $this->db->transaction(fn() => $this->insert($actor, $item));
                }
            }
            $replayed = $absent = 0;
            $unresolved = $restored = $incomplete = [];
            foreach ($items as $item) {
                if (!self::evidenced($item)) {
                    continue;
                }
                if (!$this->knowsSubject($item)) {
                    $absent++;
                    continue;
                }
                $case = (string) $item['case_id'];
                $type = (string) $item['resource_type'];
                try {
                    // Failed insertions are rolled back and may not yet be visible to the executor.
                    if ($this->executor->hasUnresolvedReference($type, $incomplete[$case] ?? [])) {
                        throw new DomainException('blocked_by_dependency');
                    }
                    $replayed += $this->db->transaction(fn(): int => $this->replayItem($actor, $item));
                    $restored[$case] = true;
                } catch (RestoredResourceAbsent) {
                    $absent++;
                } catch (\Throwable $error) {
                    $incomplete[$case][$type] = true;
                    $unresolved[] = [
                        'case' => (string) $item['case_id'],
                        'resource' => (string) $item['resource_type'],
                        'reason' => $error instanceof DomainException ? $error->getMessage() : 'handler_failed',
                    ];
                }
            }
            // Items absent from the backup are inserted separately. Never close a case
            // while a later item may still be inserted or a legal hold needs resolution.
            foreach (array_diff_key($restored, $incomplete) as $caseId => $_) {
                $this->executor->finishReplay($actor, $caseId);
            }
            return new ErasureReplayResult($replayed, $absent, $unresolved);
        } finally {
            $this->db->createCommand("SELECT pg_advisory_unlock($lock)")->queryScalar();
        }
    }

    /** @param array<array-key,mixed> $item */
    private function replayItem(AuthenticatedIdentity $actor, array $item): int
    {
        if (!$this->prepare($actor, $item)) {
            return 0;
        }
        /** @var list<array{purpose_code: string}> $purposes */
        $purposes = json_decode((string) $item['purposes'], true, 8, JSON_THROW_ON_ERROR);
        foreach ($purposes as $purpose) {
            if ($this->holds->findForResource(
                (string) $item['subject_person_id'],
                (string) $item['resource_type'],
                (string) $item['resource_id'],
                $purpose['purpose_code'],
            ) !== null) {
                throw new DomainException('blocked_by_legal_hold');
            }
        }
        $this->executor->replayItem($actor, (string) $item['case_id'], (string) $item['id']);
        return 1;
    }

    /** Journals sealed by earlier versions contain only completed items and no status. @param array<array-key,mixed> $item */
    private static function evidenced(array $item): bool
    {
        return ($item['status'] ?? 'completed') === 'completed';
    }

    /** @param array<array-key,mixed> $item */
    private function knowsSubject(array $item): bool
    {
        return $this->db->createCommand(
            'SELECT EXISTS (SELECT 1 FROM core.persons WHERE id=CAST(:id AS uuid))',
            [':id' => $item['subject_person_id']],
        )->queryScalar() === true;
    }

    /** @param array<array-key,mixed> $item */
    private function insert(AuthenticatedIdentity $actor, array $item): void
    {
        $ids = [':case' => $item['case_id'], ':subject' => $item['subject_person_id']];
        $this->db->createCommand(<<<'SQL'
            INSERT INTO core.privacy_erasure_cases (id, subject_person_id, reason_code, status,
                created_at, updated_at, created_by_account_id)
            VALUES (CAST(:case AS uuid), CAST(:subject AS uuid), :reason, 'planned', date_trunc('second', now()), now(), CAST(:actor AS uuid))
            ON CONFLICT (id) DO NOTHING
            SQL, $ids + [':reason' => $item['reason_code'], ':actor' => $actor->accountId])->execute();
        $params = [':case' => $item['case_id'], ':id' => $item['id'], ':type' => $item['resource_type'],
            ':resource' => $item['resource_id'], ':policy' => $item['policy_code'], ':action' => $item['planned_action']];
        $inserted = $this->db->createCommand(<<<'SQL'
            INSERT INTO core.privacy_erasure_items (id, case_id, resource_type, resource_id, policy_code,
                planned_action, status, created_at, updated_at)
            VALUES (CAST(:id AS uuid), CAST(:case AS uuid), :type, CAST(:resource AS uuid), :policy, :action,
                'planned', date_trunc('second', now()), now()) ON CONFLICT (id) DO NOTHING
            SQL, $params)->execute();
        if ($inserted > 0) {
            $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_erasure_item_purposes
                    (item_id, purpose_code, policy_code, trigger_code, triggered_at, contributor_code)
                SELECT CAST(:id AS uuid), purpose_code, policy_code, trigger_code, triggered_at, contributor_code
                FROM jsonb_populate_recordset(NULL::core.privacy_erasure_item_purposes, CAST(:purposes AS jsonb))
                SQL, [':id' => $item['id'], ':purposes' => $item['purposes']])->execute();
        }
    }

    /** @param array<array-key,mixed> $item */
    private function prepare(AuthenticatedIdentity $actor, array $item): bool
    {
        $this->insert($actor, $item);
        $params = [':case' => $item['case_id'], ':id' => $item['id'], ':type' => $item['resource_type'],
            ':resource' => $item['resource_id'], ':policy' => $item['policy_code'], ':action' => $item['planned_action']];
        // The snapshot may keep the item as it was before the source had decided on it.
        $this->db->createCommand(<<<'SQL'
            UPDATE core.privacy_erasure_items SET policy_code=:policy, planned_action=:action
            WHERE id=CAST(:id AS uuid) AND case_id=CAST(:case AS uuid) AND status<>'completed'
                AND resource_type=:type AND resource_id=CAST(:resource AS uuid)
            SQL, $params)->execute();
        $row = $this->db->createCommand(<<<'SQL'
            SELECT i.status, i.resource_type, i.resource_id::text, i.evidence_retired,
                e.resource_reference_hash, e.reference_key_id
            FROM core.privacy_erasure_items i
            JOIN core.privacy_erasure_cases c ON c.id=i.case_id
            LEFT JOIN core.privacy_destruction_evidence e ON e.item_id=i.id AND e.case_id=i.case_id
                AND e.resource_type=i.resource_type AND e.policy_code=i.policy_code AND e.action=i.planned_action
            WHERE i.id=CAST(:id AS uuid) AND i.case_id=CAST(:case AS uuid) AND c.subject_person_id=CAST(:subject AS uuid)
                AND i.resource_type=:type AND i.resource_id=CAST(:resource AS uuid)
                AND i.planned_action=:action AND i.policy_code=:policy
            FOR UPDATE OF c,i
            SQL, $params + [':subject' => $item['subject_person_id']])->queryOne();
        if (!is_array($row) || ($row['status'] === 'completed' && !$this->verifiedEvidence($row))) {
            throw new DomainException('evidence_mismatch');
        }
        return $row['status'] !== 'completed';
    }
}
