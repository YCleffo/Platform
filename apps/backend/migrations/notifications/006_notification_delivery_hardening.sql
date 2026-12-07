-- PLATFORM_26_R7: canonical notification categories and delivery observability.

DO $$
DECLARE constraint_name text;
BEGIN
    FOR constraint_name IN
        SELECT conname FROM pg_constraint
        WHERE conrelid = 'notifications.items'::regclass AND contype = 'c'
          AND pg_get_constraintdef(oid) LIKE '%category%'
    LOOP
        EXECUTE format('ALTER TABLE notifications.items DROP CONSTRAINT %I', constraint_name);
    END LOOP;
END $$;

ALTER TABLE notifications.items ADD CONSTRAINT items_category_check
    CHECK (category IN (
        'message', 'homework', 'assessment', 'activity', 'schedule', 'family',
        'security', 'system', 'storage', 'media', 'devices', 'general'
    ));

ALTER TABLE notifications.push_subscriptions
    ADD COLUMN IF NOT EXISTS updated_at timestamptz NOT NULL DEFAULT now(),
    ADD COLUMN IF NOT EXISTS last_success_at timestamptz,
    ADD COLUMN IF NOT EXISTS last_failure_at timestamptz,
    ADD COLUMN IF NOT EXISTS last_failure_code varchar(80);

ALTER TABLE notifications.push_deliveries
    ADD COLUMN IF NOT EXISTS created_at timestamptz NOT NULL DEFAULT now(),
    ADD COLUMN IF NOT EXISTS last_attempt_at timestamptz,
    ADD COLUMN IF NOT EXISTS last_error varchar(120);

CREATE INDEX IF NOT EXISTS push_deliveries_closed_idx
    ON notifications.push_deliveries (closed_at)
    WHERE closed_at IS NOT NULL;

CREATE INDEX IF NOT EXISTS push_subscriptions_revoked_idx
    ON notifications.push_subscriptions (revoked_at)
    WHERE revoked_at IS NOT NULL;

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON ALL TABLES IN SCHEMA notifications TO platform_core_runtime;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_maintenance') THEN
        GRANT USAGE, CREATE ON SCHEMA notifications TO platform_core_maintenance;
        GRANT ALL PRIVILEGES ON ALL TABLES IN SCHEMA notifications TO platform_core_maintenance;
        GRANT ALL PRIVILEGES ON ALL SEQUENCES IN SCHEMA notifications TO platform_core_maintenance;
    END IF;
END $$;
