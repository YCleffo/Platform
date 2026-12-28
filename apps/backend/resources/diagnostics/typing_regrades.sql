-- Installation-wide counts only. Run after Activity 014 in a read-only transaction.
WITH rollout AS (
    SELECT first.applied_at AS opened_at, fix.applied_at AS closed_at
    FROM activity.module_migrations AS first
    CROSS JOIN activity.module_migrations AS fix
    WHERE first.name = '013_observed_typing_start.sql'
      AND fix.name = '014_typing_observation_history.sql'
      AND first.applied_at <= fix.applied_at
), regrades AS (
    SELECT a.id, a.raw_score,
           jsonb_typeof(e.metadata->'previousScore') = 'number'
               AND e.metadata->'previousScore' > '0'::jsonb
               AND e.metadata->'newScore' = '0'::jsonb AS dropped,
           e.metadata->'resetManual' AS reset,
           e.metadata @> '{"previousPassed":true,"newPassed":false}'::jsonb AS lost_pass
    FROM rollout AS r
    JOIN activity.attempt_events AS e ON e.created_at >= r.opened_at AND e.created_at < r.closed_at
    JOIN activity.attempts AS a ON a.id = e.attempt_id
    JOIN activity.items AS i ON i.id = a.activity_id AND i.organization_id = a.organization_id
    WHERE e.reason = 'regrade' AND i.plugin_code = 'platform-typing'
      AND a.created_at < r.opened_at AND a.typing_first_key_observed IS NULL
), submissions AS (
    SELECT DISTINCT a.id
    FROM rollout AS r
    JOIN activity.attempt_events AS e ON e.created_at >= r.opened_at AND e.created_at < r.closed_at
    JOIN activity.attempts AS a ON a.id = e.attempt_id
    JOIN activity.items AS i ON i.id = a.activity_id AND i.organization_id = a.organization_id
    WHERE e.reason IN ('attempt_submitted', 'deadline_exceeded') AND i.plugin_code = 'platform-typing'
      AND a.created_at < r.opened_at AND a.typing_first_key_observed IS NULL AND a.raw_score = 0
      AND a.evaluation @> '{"metrics":{"speedMeasured":false}}'::jsonb
      AND a.evaluation #> '{metrics,correctChars}' > '0'::jsonb
), imported_resets AS (
    -- Review/reset losses on Education imports are independent of the observation rollout.
    SELECT a.id
    FROM activity.attempts AS a
    JOIN activity.items AS i ON i.id = a.activity_id AND i.organization_id = a.organization_id
    CROSS JOIN LATERAL (
        SELECT e.metadata->'previousScore' AS score
        FROM activity.attempt_events AS e
        WHERE e.attempt_id = a.id AND e.reason = 'manual_review'
        ORDER BY e.created_at, e.id LIMIT 1
    ) AS original
    CROSS JOIN LATERAL (
        -- Ignore repeated zero regrades, but respect a more recent teacher decision.
        SELECT e.reason, e.metadata
        FROM activity.attempt_events AS e
        WHERE e.attempt_id = a.id AND (e.reason = 'manual_review' OR
            (e.reason = 'regrade' AND NOT e.metadata @> '{"resetManual":false,"newScore":0}'::jsonb))
        ORDER BY e.created_at DESC, e.id DESC LIMIT 1
    ) AS decision
    WHERE a.source_legacy_type = 'education_activity_attempt' AND i.plugin_code = 'platform-typing'
      AND a.raw_score = 0 AND jsonb_typeof(original.score) = 'number' AND original.score > '0'::jsonb
      AND decision.reason = 'regrade' AND decision.metadata @> '{"resetManual":true,"newScore":0}'::jsonb
)
SELECT count(DISTINCT id) AS regraded,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb) AS positive_to_zero,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb AND raw_score = 0) AS still_zero,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb AND lost_pass) AS pass_lost,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'true'::jsonb) AS reset_to_zero,
       (SELECT count(*) FROM submissions) AS submitted_without_speed,
       (SELECT count(*) FROM imported_resets) AS imported_reset_still_zero
FROM regrades
HAVING EXISTS (SELECT 1 FROM rollout);
