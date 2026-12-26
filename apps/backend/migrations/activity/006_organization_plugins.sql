-- The installed catalog is shared, but every organization can enable its own selection.
INSERT INTO activity.plugins (code, title, description, category, contract_version, capabilities, default_config, scoring_rules)
VALUES
    ('platform-quiz', 'Quiz', 'Topic board with individual or team play', 'quiz', 1,
     '["supportsDrafts","supportsPractice","supportsTimer"]', '{"shuffleOptions":true,"revealAnswersPolicy":"immediate","openPractice":true}', '{"mode":"points"}'),
    ('platform-cps', 'CPS', 'Clicks per second by time or click target', 'cps', 1,
     '["supportsTimer","supportsPractice"]', '{"mode":"time","target":5}', '{"mode":"cps","targetCps":10}'),
    ('platform-mafia', 'Mafia', 'Moderated social deduction game', 'mafia', 1,
     '["supportsRealtime","supportsRooms"]', '{}', '{}');

CREATE TABLE activity.organization_plugins (
    organization_id uuid NOT NULL,
    plugin_code varchar(80) NOT NULL REFERENCES activity.plugins(code),
    enabled boolean NOT NULL,
    updated_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    updated_by_account_id uuid,
    PRIMARY KEY (organization_id, plugin_code)
);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE ON activity.organization_plugins TO platform_core_runtime;
    END IF;
END $$;
