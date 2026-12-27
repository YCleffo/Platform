-- An item that cannot be purged now is retried later instead of holding the head of the queue.
ALTER TABLE workspace.trash_items
    ADD COLUMN IF NOT EXISTS purge_failures integer NOT NULL DEFAULT 0 CHECK (purge_failures >= 0),
    ADD COLUMN IF NOT EXISTS purge_retry_at timestamptz;
