-- Normalize stored Education homework Activity configuration to the canonical plugin schema.
-- Historical exercise text and attempt snapshots are not rewritten.
UPDATE education.homework_assignments
   SET activity_config = jsonb_set(activity_config, '{mode}', '"sentences"')
 WHERE activity_config->>'mode' = 'phrases';

UPDATE education.homework_assignments
   SET activity_config =
       (activity_config - 'durationSeconds' - 'roundCount')
       || CASE WHEN activity_config ? 'durationSeconds'
               THEN jsonb_build_object('timeLimitSeconds', activity_config->'durationSeconds')
               ELSE '{}'::jsonb END
       || CASE WHEN activity_config ? 'roundCount'
               THEN jsonb_build_object('rounds', activity_config->'roundCount')
               ELSE '{}'::jsonb END
 WHERE activity_code IN ('platform-typing', 'platform-math-sprint', 'platform-logic')
   AND (activity_config ? 'durationSeconds' OR activity_config ? 'roundCount');
