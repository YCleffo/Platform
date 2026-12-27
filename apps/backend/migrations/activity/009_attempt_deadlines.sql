CREATE INDEX IF NOT EXISTS activity_attempts_due_idx
    ON activity.attempts (expires_at, id)
    WHERE state = 'IN_PROGRESS' AND expires_at IS NOT NULL;
