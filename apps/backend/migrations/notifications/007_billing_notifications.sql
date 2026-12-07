-- PLATFORM_27_R3: billing notifications pulled from the Commercial Control Plane.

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
        'security', 'system', 'storage', 'media', 'devices', 'billing', 'general'
    ));

CREATE TABLE notifications.billing_feed_cursor (
    installation_id uuid PRIMARY KEY,
    last_cursor bigint NOT NULL DEFAULT 0 CHECK (last_cursor >= 0),
    updated_at timestamptz NOT NULL DEFAULT now()
);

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
