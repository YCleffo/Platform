-- Some imported drafts have input but no attempt start. Keep the original deadline and progress.
UPDATE activity.attempts a
SET typing_started_at = a.created_at
FROM activity.items i
WHERE a.activity_id = i.id AND a.organization_id = i.organization_id
  AND i.plugin_code = 'platform-typing' AND a.state = 'IN_PROGRESS'
  AND a.started_at IS NULL AND a.typing_started_at IS NULL
  AND coalesce(a.answers->>'typedText', a.answers->>'text', '') <> '';
