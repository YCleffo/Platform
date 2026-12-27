-- NULL means the first draft predates observation. FALSE still means that a
-- new first draft was not a single grapheme, or that input has yet to start.
ALTER TABLE activity.attempts ALTER COLUMN typing_first_key_observed DROP NOT NULL;

UPDATE activity.attempts AS a
SET typing_first_key_observed = NULL
FROM activity.items AS i, activity.module_migrations AS boundary
WHERE i.id = a.activity_id AND i.organization_id = a.organization_id
    AND i.plugin_code = 'platform-typing'
    AND boundary.name = '013_observed_typing_start.sql'
    AND a.created_at < boundary.applied_at
    AND (a.typing_started_at < boundary.applied_at
        OR coalesce(a.submitted_at, a.evaluated_at) < boundary.applied_at)
    AND a.typing_first_key_observed IS FALSE;
