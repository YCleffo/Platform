ALTER TABLE activity.attempts
    ADD COLUMN typing_started_at timestamptz,
    ADD COLUMN typing_paused_at timestamptz,
    ADD COLUMN typing_pause_duration interval NOT NULL DEFAULT interval '0 seconds',
    ADD CONSTRAINT activity_typing_clock_consistent CHECK (
        typing_pause_duration >= interval '0 seconds'
        AND (typing_started_at IS NOT NULL OR (typing_paused_at IS NULL AND typing_pause_duration = interval '0 seconds'))
        AND (typing_paused_at IS NULL OR (typing_paused_at >= typing_started_at AND expires_at IS NULL))
    );

-- Existing attempts with input keep their elapsed time and deadline. Unstarted exercises wait for the first key.
UPDATE activity.attempts a
SET typing_started_at = CASE WHEN coalesce(a.answers->>'typedText', a.answers->>'text', '') <> '' THEN a.started_at END,
    expires_at = CASE WHEN coalesce(a.answers->>'typedText', a.answers->>'text', '') <> '' THEN a.expires_at END
FROM activity.items i
WHERE a.activity_id = i.id AND a.organization_id = i.organization_id
  AND i.plugin_code = 'platform-typing' AND a.state = 'IN_PROGRESS';
