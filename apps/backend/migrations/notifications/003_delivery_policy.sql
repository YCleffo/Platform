CREATE TABLE notifications.delivery_settings (
    account_id uuid NOT NULL,
    organization_id uuid NOT NULL,
    quiet_start time(0),
    quiet_end time(0),
    timezone text NOT NULL DEFAULT 'UTC',
    display_toasts boolean NOT NULL DEFAULT true,
    vibrate boolean NOT NULL DEFAULT false,
    updated_at timestamptz NOT NULL DEFAULT now(),
    PRIMARY KEY (account_id, organization_id),
    CHECK ((quiet_start IS NULL AND quiet_end IS NULL) OR
        (quiet_start IS NOT NULL AND quiet_end IS NOT NULL AND quiet_start <> quiet_end))
);

ALTER TABLE notifications.push_deliveries
    ADD COLUMN click_token uuid NOT NULL DEFAULT gen_random_uuid(),
    ADD CONSTRAINT push_deliveries_click_token_key UNIQUE (click_token);

-- Identify a subscription by its account and organization. Keep revoked rows and the delivery ledger.
ALTER TABLE notifications.push_subscriptions DROP CONSTRAINT push_subscriptions_account_id_endpoint_key;
ALTER TABLE notifications.push_subscriptions ADD CONSTRAINT push_subscriptions_scope_endpoint_key
    UNIQUE (account_id, organization_id, endpoint);
CREATE INDEX push_subscriptions_endpoint_idx ON notifications.push_subscriptions (endpoint) WHERE revoked_at IS NULL;

CREATE FUNCTION notifications.quiet_until(settings notifications.delivery_settings, at_time timestamptz)
RETURNS timestamptz LANGUAGE sql STABLE AS $$
    SELECT CASE
        WHEN settings.quiet_start < settings.quiet_end AND local_time::time >= settings.quiet_start
            AND local_time::time < settings.quiet_end
            THEN (local_time::date + settings.quiet_end) AT TIME ZONE settings.timezone
        WHEN settings.quiet_start > settings.quiet_end AND local_time::time >= settings.quiet_start
            THEN ((local_time::date + 1) + settings.quiet_end) AT TIME ZONE settings.timezone
        WHEN settings.quiet_start > settings.quiet_end AND local_time::time < settings.quiet_end
            THEN (local_time::date + settings.quiet_end) AT TIME ZONE settings.timezone
    END
    FROM (SELECT at_time AT TIME ZONE settings.timezone AS local_time) AS clock;
$$;

DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON notifications.delivery_settings TO platform_core_runtime;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_maintenance') THEN
        GRANT ALL PRIVILEGES ON notifications.delivery_settings TO platform_core_maintenance;
    END IF;
END $$;
