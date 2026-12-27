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
    ) {}

    public function export(string $installationId): string
    {
        $items = $this->db->createCommand(<<<'SQL'
            SELECT i.case_id::text, i.id::text, c.subject_person_id::text, c.reason_code,
                i.resource_type, i.resource_id::text, i.planned_action, i.policy_code, e.resource_reference_hash,
                (SELECT jsonb_agg(to_jsonb(p) - 'item_id' ORDER BY p.purpose_code, p.contributor_code)::text
                 FROM core.privacy_erasure_item_purposes p WHERE p.item_id=i.id) AS purposes
            FROM core.privacy_erasure_items i
            JOIN core.privacy_erasure_cases c ON c.id=i.case_id
            LEFT JOIN core.privacy_destruction_evidence e ON e.item_id=i.id AND e.case_id=i.case_id
                AND e.resource_type=i.resource_type AND e.policy_code=i.policy_code AND e.action=i.planned_action
            WHERE i.status='completed'
            ORDER BY CASE i.resource_type WHEN 'core.person' THEN 2 WHEN 'core.human_account' THEN 1 ELSE 0 END,
                e.executed_at, i.id
            SQL)->queryAll();
        foreach ($items as $item) {
            if (!is_string($item['purposes']) || !is_string($item['resource_reference_hash'])
                || !hash_equals(
                    $this->policy->referenceHash((string) $item['resource_type'], (string) $item['resource_id']),
                    $item['resource_reference_hash'],
                )) {
                throw new DomainException('Cannot export an incomplete destruction journal.');
            }
        }
        return $this->policy->sealJournal($installationId, json_encode($items, JSON_THROW_ON_ERROR));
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
            $known[$item['id']] = true;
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

    public function replay(string $installationId, AuthenticatedIdentity $actor, string $sealed): int
    {
        $items = $this->verify($installationId, $sealed);
        return $this->db->transaction(function () use ($items, $actor): int {
            $this->db->createCommand("SELECT pg_advisory_xact_lock(hashtextextended('privacy.erasure.restore', 0))")->queryScalar();
            $pending = [];
            foreach ($items as $item) {
                if ($this->prepare($actor, $item)) {
                    $pending[] = [(string) $item['case_id'], (string) $item['id']];
                }
            }
            foreach ($pending as [$case, $itemId]) {
                $this->executor->replayItem($actor, $case, $itemId);
            }
            return count($pending);
        });
    }

    /** @param array<array-key,mixed> $item */
    private function prepare(AuthenticatedIdentity $actor, array $item): bool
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
        $row = $this->db->createCommand(<<<'SQL'
            SELECT i.status, e.resource_reference_hash FROM core.privacy_erasure_items i
            JOIN core.privacy_erasure_cases c ON c.id=i.case_id
            LEFT JOIN core.privacy_destruction_evidence e ON e.item_id=i.id
            WHERE i.id=CAST(:id AS uuid) AND i.case_id=CAST(:case AS uuid) AND c.subject_person_id=CAST(:subject AS uuid)
                AND i.resource_type=:type AND i.resource_id=CAST(:resource AS uuid)
                AND i.planned_action=:action AND i.policy_code=:policy
            FOR UPDATE OF c,i
            SQL, $params + $ids)->queryOne();
        if (!is_array($row) || ($row['status'] === 'completed' && $row['resource_reference_hash'] !== $item['resource_reference_hash'])) {
            throw new DomainException('Restored resource does not match destruction evidence.');
        }
        return $row['status'] !== 'completed';
    }
}
