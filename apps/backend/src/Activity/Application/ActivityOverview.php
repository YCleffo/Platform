<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ActivityOverview
{
    private const PUBLISHED_RESULT = "a.results_published_at IS NOT NULL AND (
        a.state IN ('EVALUATED','COMPLETED') OR (a.state='EXPIRED' AND a.evaluated_at IS NOT NULL)
    )";

    public function __construct(private ConnectionInterface $db, private ActivityAccess $access) {}

    /**
     * Authorized consumers use only grading data. The caller verifies access to the assignment or participant.
     * @return array<string,mixed>|null
     */
    public function attemptResult(string $organizationId, string $attemptId, bool $publishedOnly): ?array
    {
        $engine = $this->db->createCommand(
            'SELECT a.id::text AS "attemptId", i.plugin_code AS "pluginCode",
                    a.raw_score AS "rawScore", a.max_score AS "maxScore",
                    a.percentage, a.passed, a.state, ' . ActivityReadProjection::RESULT_METRICS . ' AS metrics,
                    CASE WHEN i.plugin_code=\'platform-logic\' THEN a.evaluation->\'breakdown\' END AS rounds,
                    a.results_published_at::text AS "resultsPublishedAt"
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
               AND a.state IN (\'EVALUATED\', \'COMPLETED\', \'EXPIRED\')',
            [':id' => $attemptId, ':org' => $organizationId],
        )->queryOne();
        /** @var array<string,mixed>|false $engine */
        if (!is_array($engine) || ($publishedOnly && $engine['resultsPublishedAt'] === null)
            || !$this->access->availability->isEnabled($organizationId, (string) $engine['pluginCode'])) {
            return null;
        }
        $engine['metrics'] = ActivityPayload::decodeObject((string) ($engine['metrics'] ?? '{}'));
        if (is_string($engine['rounds'])) {
            $engine['rounds'] = json_decode($engine['rounds'], true, flags: JSON_THROW_ON_ERROR);
        }
        return $engine;
    }

    public function assignmentAttemptCount(string $organizationId, string $assignmentId): int
    {
        return (int) $this->db->createCommand(
            "SELECT count(*) FROM activity.attempts
             WHERE organization_id=CAST(:org AS uuid) AND assignment_id=CAST(:id AS uuid)
               AND state NOT IN ('CANCELLED', 'INVALIDATED')",
            [':org' => $organizationId, ':id' => $assignmentId],
        )->queryScalar();
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function pending(AuthenticatedIdentity $identity, string $organizationId): \Generator
    {
        $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $allowed = $this->access->availability->enabledCodes($organizationId);
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT a.id::text AS "attemptId", a.activity_id::text AS "activityId", i.title AS "activityTitle",
                   i.plugin_code AS "pluginCode", a.participant_person_id::text AS "participantPersonId",
                   a.submitted_at::text AS "submittedAt", a.assignment_id::text AS "assignmentId",
                   i.author_person_id::text AS "authorPersonId", i.status, i.visibility, v.config::text AS config
            FROM activity.attempts a
            JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
            JOIN activity.versions v ON v.id=a.version_id AND v.activity_id=i.id
            WHERE a.organization_id=CAST(:org AS uuid) AND a.state='PENDING_REVIEW'
            ORDER BY a.submitted_at ASC NULLS LAST, a.created_at, a.id
            SQL, [':org' => $organizationId])->query();
        $policy = $this->access->policy();
        /** @var iterable<array<string, mixed>> $rows */
        foreach ($this->access->reviewableAttempts($identity, $organizationId, $rows) as $row) {
            if (!in_array($row['pluginCode'], $allowed, true)) {
                continue;
            }
            if (!$policy->canAccessActivity($identity, $organizationId, [
                'id' => $row['activityId'],
                'authorPersonId' => $row['authorPersonId'],
                'status' => $row['status'],
                'visibility' => $row['visibility'],
                'config' => ActivityPayload::decodeObject((string) $row['config']),
            ])) {
                continue;
            }
            $row['studentName'] = $row['participantName'];
            unset($row['participantName'], $row['authorPersonId'], $row['assignmentId'], $row['status'], $row['visibility'], $row['config']);
            yield $row;
        }
    }

    /**
     * @param list<string> $groups
     * @return list<array<string, mixed>>
     */
    public function upcoming(string $organizationId, string $studentId, string $personId, array $groups): array
    {
        /** @var list<array<string, mixed>> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT a.id::text, i.id::text AS "activityId", i.title, i.plugin_code AS "pluginCode",
                   a.due_at::text AS "dueAt", a.opens_at::text AS "opensAt", a.status
            FROM activity.assignments a
            JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
            WHERE a.organization_id=CAST(:org AS uuid)
              AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb)))
              AND i.deleted_at IS NULL AND i.status='PUBLISHED' AND a.status='ACTIVE' AND a.revoked_at IS NULL
              AND (a.due_at IS NULL OR a.due_at>=now())
              AND ((a.target_type='student' AND a.target_id=CAST(:student AS uuid))
                OR (a.target_type='person' AND a.target_id=CAST(:person AS uuid))
                OR (a.target_type='group' AND a.target_id IN (SELECT jsonb_array_elements_text(CAST(:groups AS jsonb))::uuid)))
            ORDER BY a.due_at ASC NULLS LAST, a.id LIMIT 5
            SQL, [
            ':org' => $organizationId, ':student' => $studentId, ':person' => $personId,
            ':groups' => json_encode($groups, JSON_THROW_ON_ERROR),
            ':plugins' => json_encode($this->access->availability->enabledCodes($organizationId), JSON_THROW_ON_ERROR),
        ])->queryAll();
        return $rows;
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function publishedMetrics(
        string $organizationId,
        string $personId,
        ?string $from,
        ?string $to,
        ?string $activity,
    ): \Generator {
        $params = [':org' => $organizationId, ':person' => $personId];
        $params[':plugins'] = json_encode($this->access->availability->enabledCodes($organizationId), JSON_THROW_ON_ERROR);
        $where = 'a.organization_id=CAST(:org AS uuid) AND a.participant_person_id=CAST(:person AS uuid)
            AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb)))
            AND ' . self::PUBLISHED_RESULT;
        if ($from !== null) {
            $where .= ' AND COALESCE(a.evaluated_at,a.submitted_at,a.updated_at)>=CAST(:from AS timestamptz)';
            $params[':from'] = $from;
        }
        if ($to !== null) {
            $where .= ' AND COALESCE(a.evaluated_at,a.submitted_at,a.updated_at)<CAST(:to AS timestamptz)';
            $params[':to'] = $to;
        }
        if ($activity !== null) {
            $where .= ' AND i.plugin_code=:code';
            $params[':code'] = $activity;
        }
        $rows = $this->db->createCommand(
            'SELECT a.id::text AS "attemptId",
                       COALESCE(a.evaluated_at,a.submitted_at,a.updated_at)::text AS "createdAt",
                       a.assignment_id::text AS "assignmentId",
                       i.plugin_code AS code,
                       a.runtime_config AS config,
                       ' . ActivityReadProjection::RESULT_METRICS . ' AS metrics,
                       a.raw_score::float AS "rawScore",
                       a.percentage::float AS percentage,
                       a.passed
                FROM activity.attempts a
                JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
                WHERE ' . $where . '
                ORDER BY COALESCE(a.evaluated_at,a.submitted_at,a.updated_at) DESC, a.id DESC',
            $params,
        )->query();
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            yield $row;
        }
    }

    /** @return \Generator<int, array<string, mixed>> */
    public function publishedResults(string $organizationId, string $personId): \Generator
    {
        $published = self::PUBLISHED_RESULT;
        $rows = $this->db->createCommand(<<<SQL
            SELECT a.id::text, a.activity_id::text AS "activityId", i.plugin_code AS "activityCode",
                   i.title AS "activityName", 'finished' AS status, a.assignment_id::text AS "assignmentId",
                   a.started_at::text AS "startedAt", COALESCE(a.evaluated_at,a.submitted_at)::text AS "finishedAt",
                   a.raw_score::float AS "rawScore", a.max_score::float AS "maxScore", a.percentage::float AS accuracy, a.passed
            FROM activity.attempts a
            JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
            WHERE a.organization_id=CAST(:org AS uuid) AND a.participant_person_id=CAST(:person AS uuid)
              AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb)))
              AND {$published} AND i.deleted_at IS NULL
            ORDER BY COALESCE(a.evaluated_at,a.submitted_at) DESC NULLS LAST, a.id DESC
            SQL, [
            ':org' => $organizationId, ':person' => $personId,
            ':plugins' => json_encode($this->access->availability->enabledCodes($organizationId), JSON_THROW_ON_ERROR),
        ])->query();
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            yield $row;
        }
    }
}
