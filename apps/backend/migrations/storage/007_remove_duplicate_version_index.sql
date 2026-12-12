-- Fail closed on installations where the covering unique index has drifted.
SET LOCAL lock_timeout = '5s';
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_index
        WHERE indexrelid = 'storage.versions_file_id_version_key'::regclass
          AND indrelid = 'storage.versions'::regclass
          AND indisunique AND indisready AND indisvalid
          AND indpred IS NULL AND indnkeyatts = 2
          AND pg_get_indexdef(indexrelid, 1, false) = 'file_id'
          AND pg_get_indexdef(indexrelid, 2, false) = 'version'
    ) THEN
        RAISE EXCEPTION 'Expected unique index on storage.versions (file_id, version)';
    END IF;
END
$$;

DROP INDEX storage.versions_file RESTRICT;
