<?php

declare(strict_types=1);

namespace App\Activity\Application;

use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Participant data for an authorized privacy request. Account IDs on imports may identify an operator. */
final readonly class ActivityPrivacyService
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return list<array<string, mixed>> */
    public function exportParticipant(string $personId, int $limit): array
    {
        // Never include the exercise snapshot, answer keys, review notes or full evaluation.
        /** @var list<array<string,mixed>> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT a.id::text, a.organization_id::text AS "organizationId", i.plugin_code AS "activityCode",
                   a.version_id::text AS "versionId", a.runtime_config AS config, a.answers AS "clientState",
                   a.revision AS "stateVersion", a.state AS status, a.started_at::text AS "startedAt",
                   COALESCE(a.evaluated_at, a.submitted_at)::text AS "finishedAt",
                   CASE WHEN a.state IN ('CANCELLED','INVALIDATED') THEN a.updated_at::text END AS "revokedAt",
                   v.version_number AS version, COALESCE(a.evaluation->'metrics', '{}'::jsonb) AS metrics,
                   COALESCE(a.passed, false) AS passed,
                   COALESCE(a.evaluated_at, a.submitted_at, a.created_at)::text AS "createdAt",
                   a.results_published_at AS "publishedAt"
            FROM activity.attempts a
            JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
            JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
            WHERE a.participant_person_id = CAST(:person AS uuid)
            ORDER BY a.created_at, a.id
            LIMIT :limit
            SQL, [':person' => $personId, ':limit' => $limit + 1])->queryAll();
        if (count($rows) > $limit) {
            throw new DomainException('Activity export requires a dedicated large-export workflow.');
        }

        $records = [];
        foreach ($rows as $row) {
            $result = [
                'type' => 'activity_result',
                'attemptId' => $row['id'],
                'activityType' => $row['activityCode'],
                'version' => $row['version'],
                'metrics' => $row['metrics'],
                'passed' => $row['passed'],
                'createdAt' => $row['createdAt'],
            ];
            $published = $row['publishedAt'] !== null;
            unset($row['version'], $row['metrics'], $row['passed'], $row['createdAt'], $row['publishedAt']);
            $records[] = ['type' => 'activity_attempt', ...$row];
            if (in_array($row['status'], ['EVALUATED', 'COMPLETED', 'EXPIRED'], true)
                && (!in_array($row['activityCode'], ['platform-assessment', 'platform-quiz'], true) || $published)) {
                $records[] = $result;
            }
        }
        return $records;
    }

    /**
     * Called after the workspace has released its homework references.
     * @param list<string> $studentIds
     * @param list<string> $assignmentIds
     */
    public function eraseParticipant(string $personId, array $studentIds, array $assignmentIds): void
    {
        // The FK cascades to attempt events. Removing an assignment detaches other participants' attempts.
        $this->db->createCommand(
            'DELETE FROM activity.attempts WHERE participant_person_id = CAST(:person AS uuid)',
            [':person' => $personId],
        )->execute();
        $this->db->createCommand(<<<'SQL'
            DELETE FROM activity.assignments
            WHERE assigned_by_person_id = CAST(:person AS uuid)
               OR (target_type = 'person' AND target_id = CAST(:person AS uuid))
               OR (target_type IN ('student', 'homework') AND target_id = ANY(CAST(:students AS uuid[])))
               OR id = ANY(CAST(:assignments AS uuid[]))
            SQL, [
            ':person' => $personId,
            ':students' => '{' . implode(',', $studentIds) . '}',
            ':assignments' => '{' . implode(',', $assignmentIds) . '}',
        ])->execute();
    }
}
