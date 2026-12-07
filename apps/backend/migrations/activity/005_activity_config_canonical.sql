-- Normalize Activity plugin configuration to the canonical plugin schema.
-- Historical exercise text and attempt snapshots are not rewritten.
UPDATE activity.versions v
   SET config = jsonb_set(v.config, '{mode}', '"sentences"')
  FROM activity.items i
 WHERE i.id = v.activity_id
   AND i.plugin_code = 'platform-typing'
   AND v.config->>'mode' = 'phrases';

UPDATE activity.versions v
   SET config =
       (v.config - 'durationSeconds' - 'roundCount')
       || CASE WHEN v.config ? 'durationSeconds'
               THEN jsonb_build_object('timeLimitSeconds', v.config->'durationSeconds')
               ELSE '{}'::jsonb END
       || CASE WHEN v.config ? 'roundCount'
               THEN jsonb_build_object('rounds', v.config->'roundCount')
               ELSE '{}'::jsonb END
  FROM activity.items i
 WHERE i.id = v.activity_id
   AND i.plugin_code IN ('platform-typing', 'platform-math-sprint', 'platform-logic')
   AND (v.config ? 'durationSeconds' OR v.config ? 'roundCount');

UPDATE activity.assignments a
   SET config_override =
       (a.config_override - 'durationSeconds' - 'roundCount')
       || CASE WHEN a.config_override ? 'durationSeconds'
               THEN jsonb_build_object('timeLimitSeconds', a.config_override->'durationSeconds')
               ELSE '{}'::jsonb END
       || CASE WHEN a.config_override ? 'roundCount'
               THEN jsonb_build_object('rounds', a.config_override->'roundCount')
               ELSE '{}'::jsonb END
  FROM activity.items i
 WHERE i.id = a.activity_id
   AND i.plugin_code IN ('platform-typing', 'platform-math-sprint', 'platform-logic')
   AND (a.config_override ? 'durationSeconds' OR a.config_override ? 'roundCount');
