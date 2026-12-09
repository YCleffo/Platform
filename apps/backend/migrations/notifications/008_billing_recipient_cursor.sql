ALTER TABLE notifications.billing_feed_cursor ADD COLUMN binding_id uuid;

CREATE TABLE notifications.billing_recipient_consents (
    binding_id uuid PRIMARY KEY,
    installation_id uuid NOT NULL REFERENCES platform_runtime.installations(id) ON DELETE RESTRICT,
    organization_id uuid NOT NULL REFERENCES core.organizations(id) ON DELETE CASCADE,
    account_id uuid NOT NULL REFERENCES core.accounts(id) ON DELETE CASCADE,
    confirmed_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    revoked_at timestamptz
);

CREATE INDEX billing_recipient_consents_installation_idx ON notifications.billing_recipient_consents (installation_id);
CREATE INDEX billing_recipient_consents_organization_idx ON notifications.billing_recipient_consents (organization_id);
CREATE INDEX billing_recipient_consents_account_idx ON notifications.billing_recipient_consents (account_id);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE ON notifications.billing_recipient_consents TO platform_core_runtime;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_maintenance') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON notifications.billing_recipient_consents TO platform_core_maintenance;
    END IF;
END $$;
