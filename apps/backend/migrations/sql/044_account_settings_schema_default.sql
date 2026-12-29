-- Match SettingsSchemaRegistry::CURRENT_VERSION for new overrides only.
-- Existing version 1 documents must still pass through upgradeStored on read.
ALTER TABLE core.account_settings ALTER COLUMN schema_version SET DEFAULT 2;
