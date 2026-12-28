<?php

declare(strict_types=1);

namespace App\Activity\Application;

/**
 * Tenant-scoped read models for authorized consumers that must join their own data
 * before sorting and limiting, within the same PostgreSQL statement.
 */
final readonly class ActivityReadProjection
{
    /**
     * Use with the attempt (a) and its item (i) inside an authorized result projection.
     * Only infer missing Logic counters from a verified automatic round score.
     */
    public const RESULT_METRICS = <<<'SQL'
        CASE WHEN i.plugin_code = 'platform-logic' AND a.reviewer_person_id IS NULL
             AND a.max_score BETWEEN 3 AND 20 AND a.max_score = trunc(a.max_score)
             AND a.runtime_config->'rounds' = to_jsonb(a.max_score)
             AND a.raw_score BETWEEN 0 AND a.max_score AND a.raw_score = trunc(a.raw_score)
             AND round(a.raw_score * 100 / NULLIF(a.max_score, 0), 2) = a.percentage
             AND NOT jsonb_exists_any(COALESCE(a.evaluation->'metrics','{}'::jsonb),
                 ARRAY['correctAnswers','totalRounds','correct','total','errors','errorCount'])
        THEN COALESCE(a.evaluation->'metrics','{}'::jsonb)
             || jsonb_build_object('totalRounds', a.max_score::int, 'correctAnswers', a.raw_score::int)
        ELSE a.evaluation->'metrics' END
        SQL;

    /** @var array<non-empty-string,string> */
    public array $params;

    /** @param array<non-empty-string,string> $filters */
    private function __construct(string $organizationId, public string $sql, array $filters = [])
    {
        $this->params = [':activityOrg' => $organizationId, ...$filters];
    }

    /** @param list<string> $plugins */
    public static function participantHistory(string $organizationId, array $plugins, bool $runningOnly, bool $publishedOnly): self
    {
        $activityScope = $runningOnly
            ? " AND a.state IN ('CREATED', 'IN_PROGRESS') AND (a.expires_at IS NULL OR a.expires_at >= now())
                AND i.deleted_at IS NULL AND i.status <> 'ARCHIVED'
                AND (aa.id IS NULL OR (aa.status = 'ACTIVE' AND aa.revoked_at IS NULL
                    AND (aa.due_at IS NULL OR aa.due_at >= now())))"
            : ($publishedOnly ? " AND a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL" : '');
        return new self(
            $organizationId,
            "SELECT a.organization_id, a.participant_person_id, a.id, a.activity_id::text AS \"activityId\", i.plugin_code AS \"activityCode\",
                       i.title AS \"activityName\",
                       CASE
                           WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN 'revoked'
                           WHEN a.state IN ('EVALUATED', 'COMPLETED') THEN 'finished'
                           WHEN a.state = 'EXPIRED' THEN 'expired'
                           WHEN a.state = 'PENDING_REVIEW' THEN 'pending_review'
                           ELSE 'running'
                       END AS status,
                       'browser' AS source,
                       a.assignment_id::text AS \"assignmentId\",
                       a.started_at::text AS \"startedAt\",
                       COALESCE(a.evaluated_at, a.submitted_at)::text AS \"finishedAt\",
                       COALESCE(
                           NULLIF(result.metrics->>'durationSeconds', '')::int,
                           ROUND(NULLIF(result.metrics->>'elapsedSeconds', '')::numeric)::int
                       ) AS \"durationSeconds\",
                       COALESCE(result.metrics->>'language', a.runtime_config->>'language') AS language,
                       NULLIF(result.metrics->>'wpm', '')::float AS wpm,
                       COALESCE(NULLIF(result.metrics->>'accuracy', '')::numeric, result.percentage)::float AS accuracy,
                       COALESCE(
                           NULLIF(result.metrics->>'errorCount', '')::int,
                           NULLIF(result.metrics->>'errors', '')::int
                       ) AS errors,
                       COALESCE(
                           NULLIF(result.metrics->>'correctAnswers', '')::int,
                           NULLIF(result.metrics->>'correct', '')::int
                       ) AS \"correctAnswers\",
                       COALESCE(
                           NULLIF(result.metrics->>'totalRounds', '')::int,
                           NULLIF(result.metrics->>'total', '')::int
                       ) AS \"totalRounds\",
                       COALESCE(
                           ROUND(result.raw_score)::int,
                           NULLIF(result.metrics->>'score', '')::int
                       ) AS score,
                       result.passed,
                       result.raw_score::float AS \"rawScore\", result.max_score::float AS \"maxScore\",
                       CASE WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN a.updated_at::text ELSE NULL END AS \"revokedAt\"
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                LEFT JOIN activity.assignments aa ON aa.id = a.assignment_id AND aa.organization_id = a.organization_id
                LEFT JOIN LATERAL (
                    SELECT " . self::RESULT_METRICS . " AS metrics, a.percentage, a.raw_score, a.max_score, a.passed
                    WHERE a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL
                ) result ON TRUE
                WHERE a.organization_id = CAST(:activityOrg AS uuid) {$activityScope}
                  AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:activityPlugins AS jsonb)))",
            [':activityPlugins' => json_encode($plugins, JSON_THROW_ON_ERROR)],
        );
    }

    public static function typingResults(string $organizationId): self
    {
        return new self(
            $organizationId,
            "SELECT a.organization_id, a.participant_person_id, a.id::text AS \"attemptId\",
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'durationSeconds', '')::int,
                           ROUND(NULLIF(a.evaluation->'metrics'->>'elapsedSeconds', '')::numeric)::int,
                           NULLIF(a.runtime_config->>'timeLimitSeconds', '')::int,
                           0
                       ) AS \"durationSeconds\",
                       COALESCE(a.evaluation->'metrics'->>'language', a.runtime_config->>'language', 'en') AS language,
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'totalTypedChars', '')::int,
                           NULLIF(a.evaluation->'metrics'->>'typedCharacters', '')::int,
                           0
                       ) AS keystrokes,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'correctChars', '')::int, 0) AS \"correctChars\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'errorCount', '')::int, NULLIF(a.evaluation->'metrics'->>'errors', '')::int, 0) AS errors,
                       CASE WHEN a.evaluation #>> '{metrics,speedMeasured}'='false'
                           THEN COALESCE(NULLIF(a.evaluation #>> '{metrics,estimatedWpm}', '')::float, 0)
                           ELSE COALESCE(NULLIF(a.evaluation->'metrics'->>'wpm', '')::float, a.raw_score::float, 0) END AS wpm,
                       (a.evaluation #>> '{metrics,speedMeasured}')::boolean AS \"speedMeasured\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'accuracy', '')::float, a.percentage::float, 0) AS accuracy,
                       COALESCE(a.evaluated_at, a.submitted_at, a.created_at)::text AS \"createdAt\"
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                WHERE i.plugin_code = 'platform-typing'
                  AND a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL
                  AND a.organization_id = CAST(:activityOrg AS uuid)",
        );
    }

    /** @param list<string> $plugins */
    public static function activeAssignments(string $organizationId, array $plugins, bool $hideTrashed): self
    {
        $visibility = $hideTrashed ? ' AND i.deleted_at IS NULL' : '';
        return new self(
            $organizationId,
            "SELECT a.id, a.organization_id, a.activity_id, a.target_id, a.target_type, a.assigned_by_person_id,
                    a.config_override, a.opens_at, a.due_at, a.created_at, i.title, i.plugin_code
             FROM activity.assignments a
             JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
             WHERE a.organization_id=CAST(:activityOrg AS uuid) AND a.status='ACTIVE' AND a.revoked_at IS NULL
               AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:activityPlugins AS jsonb))){$visibility}",
            [':activityPlugins' => json_encode($plugins, JSON_THROW_ON_ERROR)],
        );
    }

    /** Group instructors have access to unpublished results within their authorized roster. */
    public static function instructorResults(string $organizationId, string $pluginCode): self
    {
        return new self(
            $organizationId,
            "SELECT a.id, a.organization_id, a.participant_person_id, a.started_at,
                       CASE
                           WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN 'revoked'
                           WHEN a.state IN ('EVALUATED', 'COMPLETED', 'EXPIRED') THEN 'finished'
                           ELSE 'running'
                       END AS status,
                       'browser' AS source,
                       a.started_at::text AS \"startedAt\",
                       COALESCE(a.evaluated_at, a.submitted_at)::text AS \"finishedAt\",
                       CASE WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN a.updated_at::text ELSE NULL END AS \"revokedAt\",
                       COALESCE(
                           NULLIF(result.metrics->>'durationSeconds', '')::int,
                           ROUND(NULLIF(result.metrics->>'elapsedSeconds', '')::numeric)::int
                       ) AS \"durationSeconds\",
                       COALESCE(result.metrics->>'language', a.runtime_config->>'language') AS language,
                       COALESCE(NULLIF(result.metrics->>'totalTypedChars', '')::int, NULLIF(result.metrics->>'typedCharacters', '')::int) AS keystrokes,
                       NULLIF(result.metrics->>'correctChars', '')::int AS \"correctChars\",
                       COALESCE(NULLIF(result.metrics->>'errorCount', '')::int, NULLIF(result.metrics->>'errors', '')::int) AS errors,
                       NULLIF(result.metrics->>'wpm', '')::float AS wpm,
                       COALESCE(a.percentage, NULLIF(result.metrics->>'accuracy', '')::numeric)::float AS accuracy,
                       COALESCE(NULLIF(result.metrics->>'correctAnswers', '')::int, NULLIF(result.metrics->>'correct', '')::int) AS \"correctAnswers\",
                       COALESCE(NULLIF(result.metrics->>'totalRounds', '')::int, NULLIF(result.metrics->>'total', '')::int) AS \"totalRounds\",
                       COALESCE(ROUND(a.raw_score)::int, NULLIF(result.metrics->>'score', '')::int) AS score,
                       a.passed
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                CROSS JOIN LATERAL (SELECT " . self::RESULT_METRICS . " AS metrics) result
                WHERE a.organization_id=CAST(:activityOrg AS uuid) AND i.plugin_code=:activityCode",
            [':activityCode' => $pluginCode],
        );
    }

    /** No answers or evaluation data. A delivered event may refer to a result that is no longer visible. */
    public static function attemptTimeline(string $organizationId): self
    {
        return new self(
            $organizationId,
            "SELECT id, organization_id, participant_person_id, assignment_id, started_at,
                    results_published_at IS NOT NULL AND state IN ('EVALUATED','COMPLETED','EXPIRED') AS published,
                    results_published_at IS NOT NULL AND state IN ('EVALUATED','COMPLETED') AS eligible_for_achievement
             FROM activity.attempts WHERE organization_id=CAST(:activityOrg AS uuid)",
        );
    }

    public static function achievementInputs(string $organizationId): self
    {
        return new self(
            $organizationId,
            'SELECT a.id, a.organization_id, a.participant_person_id, a.state,
                    COALESCE(a.evaluated_at, a.submitted_at, a.updated_at)::text AS finished_at,
                    i.plugin_code, a.runtime_config
             FROM activity.attempts a
             JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
             WHERE a.organization_id=CAST(:activityOrg AS uuid)',
        );
    }

    public static function assignmentTargets(string $organizationId): self
    {
        return new self(
            $organizationId,
            'SELECT id, activity_id, organization_id, target_type, target_id
             FROM activity.assignments WHERE organization_id=CAST(:activityOrg AS uuid)',
        );
    }

    /** Order published work by submission. Regrading changes evaluated_at, not the order of attempts. */
    public static function publishedWork(string $organizationId): self
    {
        return new self(
            $organizationId,
            "SELECT a.id, a.organization_id, a.activity_id, a.assignment_id, a.participant_person_id,
                    a.state, a.runtime_config, i.plugin_code, a.raw_score, a.percentage, a.passed,
                    coalesce(a.submitted_at, a.evaluated_at, a.created_at) AS finished_at
             FROM activity.attempts a
             JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
             WHERE a.organization_id=CAST(:activityOrg AS uuid) AND a.results_published_at IS NOT NULL
               AND a.state IN ('EVALUATED', 'COMPLETED', 'EXPIRED')",
        );
    }
}
