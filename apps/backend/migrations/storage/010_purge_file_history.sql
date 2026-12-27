-- A confirmed manifest entry keeps its own checksum and size after the file is purged.
-- Tickets keep the strict reference: the purge closes them itself, because a ticket
-- without a version would otherwise serve whatever file takes the same path later.
ALTER TABLE storage.manifest_entries
    DROP CONSTRAINT IF EXISTS manifest_entries_verified_version_id_fkey,
    ADD CONSTRAINT manifest_entries_verified_version_id_fkey
        FOREIGN KEY (verified_version_id) REFERENCES storage.versions(id) ON DELETE SET NULL;
CREATE INDEX IF NOT EXISTS manifest_entries_verified_version
    ON storage.manifest_entries(verified_version_id) WHERE verified_version_id IS NOT NULL;
CREATE INDEX IF NOT EXISTS tickets_file_version
    ON storage.tickets(file_version_id) WHERE file_version_id IS NOT NULL;
