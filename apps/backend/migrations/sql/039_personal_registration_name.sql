-- Historical names have no provenance. Never infer a registration state from their text.
ALTER TABLE core.persons
    ADD COLUMN personal_name_pending boolean NOT NULL DEFAULT false,
    ADD COLUMN public_name text GENERATED ALWAYS AS (
        COALESCE(NULLIF(btrim(display_name), ''), btrim(given_name || ' ' || family_name))
    ) VIRTUAL,
    DROP CONSTRAINT chk_persons_given_name_not_blank,
    DROP CONSTRAINT chk_persons_family_name_not_blank,
    ADD CONSTRAINT chk_persons_personal_name_pending
        CHECK (personal_name_pending = (given_name = '' OR family_name = '')),
    ADD CONSTRAINT chk_persons_given_name_clean
        CHECK (given_name !~ U&'[[:cntrl:]]|^[[:space:]\00A0\2007\200B\202F\FEFF]|[[:space:]\00A0\2007\200B\202F\FEFF]$'),
    ADD CONSTRAINT chk_persons_family_name_clean
        CHECK (family_name !~ U&'[[:cntrl:]]|^[[:space:]\00A0\2007\200B\202F\FEFF]|[[:space:]\00A0\2007\200B\202F\FEFF]$');

COMMENT ON COLUMN core.persons.personal_name_pending IS
    'Personal registration awaiting a given or family name. Missing components are empty strings.';
COMMENT ON COLUMN core.persons.public_name IS
    'Display name or available given and family names. Empty until the person supplies a name.';
