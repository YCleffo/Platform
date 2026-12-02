CREATE TABLE notifications.push_deliveries (
    notification_id uuid NOT NULL REFERENCES notifications.items(id) ON DELETE CASCADE,
    subscription_id uuid NOT NULL REFERENCES notifications.push_subscriptions(id) ON DELETE CASCADE,
    attempts integer NOT NULL DEFAULT 0 CHECK (attempts BETWEEN 0 AND 5),
    available_at timestamptz NOT NULL DEFAULT now(),
    lease_token uuid,
    lease_until timestamptz,
    closed_at timestamptz,
    outcome text CHECK (outcome IN ('sent', 'expired', 'skipped', 'failed')),
    PRIMARY KEY (notification_id, subscription_id)
);

CREATE INDEX push_deliveries_pending_idx ON notifications.push_deliveries (available_at, notification_id, subscription_id)
    WHERE closed_at IS NULL;

CREATE FUNCTION notifications.enqueue_web_push() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF NEW.parent_student_id IS NULL THEN
        INSERT INTO notifications.push_deliveries (notification_id, subscription_id)
        SELECT NEW.id, s.id
        FROM notifications.push_subscriptions s
        WHERE s.person_id = NEW.person_id AND s.organization_id = NEW.organization_id AND s.revoked_at IS NULL
          AND (NEW.account_id IS NULL OR s.account_id = NEW.account_id)
          AND COALESCE((SELECT p.web_push FROM notifications.preferences p
              WHERE p.account_id = s.account_id AND p.category = NEW.category
                AND p.organization_id IN (NEW.organization_id, '00000000-0000-0000-0000-000000000000'::uuid)
              ORDER BY (p.organization_id = NEW.organization_id) DESC LIMIT 1), true)
        ON CONFLICT DO NOTHING;
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER enqueue_web_push AFTER INSERT ON notifications.items
    FOR EACH ROW EXECUTE FUNCTION notifications.enqueue_web_push();

DO $$ BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON notifications.push_deliveries TO platform_core_runtime;
    END IF;
END $$;
