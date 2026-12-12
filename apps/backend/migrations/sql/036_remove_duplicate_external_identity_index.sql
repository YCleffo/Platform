-- Fail closed on installations where the covering unique index has drifted.
SET LOCAL lock_timeout = '5s';
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_index
        WHERE indexrelid = 'core.uq_external_identity_account_provider'::regclass
          AND indrelid = 'core.auth_external_identities'::regclass
          AND indisunique AND indisready AND indisvalid
          AND indpred IS NULL AND indnkeyatts = 2
          AND pg_get_indexdef(indexrelid, 1, false) = 'account_id'
          AND pg_get_indexdef(indexrelid, 2, false) = 'provider_id'
    ) THEN
        RAISE EXCEPTION 'Expected unique index on core.auth_external_identities (account_id, provider_id)';
    END IF;
END
$$;

DROP INDEX core.uq_auth_external_identities_account_provider RESTRICT;
