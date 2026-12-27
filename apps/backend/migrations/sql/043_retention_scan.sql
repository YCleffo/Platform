-- A bounded pass can outlive individual subjects or resources. Its position is not a foreign key.
CREATE TABLE core.privacy_retention_scan (
    singleton boolean PRIMARY KEY DEFAULT true CHECK (singleton),
    through_id uuid,
    subject_id uuid,
    contributor_code varchar(120),
    resource_id uuid,
    purpose_code varchar(120),
    CONSTRAINT chk_retention_scan_range CHECK (
        (through_id IS NULL AND subject_id IS NULL AND contributor_code IS NULL)
        OR (through_id IS NOT NULL AND subject_id IS NOT NULL AND subject_id <= through_id)
    ),
    CONSTRAINT chk_retention_scan_position CHECK (
        num_nonnulls(contributor_code, resource_id, purpose_code) IN (0, 3)
    )
);
INSERT INTO core.privacy_retention_scan DEFAULT VALUES;
