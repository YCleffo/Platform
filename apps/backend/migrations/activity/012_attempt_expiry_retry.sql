-- An overdue attempt that could not be finished waits here, so it does not hold back the attempts after it.
ALTER TABLE activity.attempts ADD COLUMN IF NOT EXISTS expiry_retry_at timestamptz;
