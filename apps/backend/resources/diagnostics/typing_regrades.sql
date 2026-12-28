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
)
SELECT count(DISTINCT id) AS regraded,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb) AS positive_to_zero,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb AND raw_score = 0) AS still_zero,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'false'::jsonb AND lost_pass) AS pass_lost,
       count(DISTINCT id) FILTER (WHERE dropped AND reset = 'true'::jsonb) AS reset_to_zero,
       (SELECT count(*) FROM submissions) AS submitted_without_speed
FROM regrades
HAVING EXISTS (SELECT 1 FROM rollout);
