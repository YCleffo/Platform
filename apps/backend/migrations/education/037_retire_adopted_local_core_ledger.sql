-- Only the isolated Education launcher can adopt the old local Core ledger.
-- Its transaction verifies the original SQL bytes and imports names and times.
DO $$
DECLARE
    checksums jsonb;
BEGIN
    IF to_regclass('public.education_local_migrations') IS NULL THEN
        RETURN;
    END IF;

    LOCK TABLE public.education_local_migrations IN ACCESS EXCLUSIVE MODE;
    LOCK TABLE public.platform_migrations IN SHARE MODE;
    checksums := NULLIF(current_setting('platform.education_fixture_checksums', true), '')::jsonb;
    IF checksums IS NULL OR row_security_active('public.education_local_migrations')
       OR NOT EXISTS (
           SELECT FROM pg_class
           WHERE oid = 'public.education_local_migrations'::regclass
             AND relkind = 'r' AND NOT relispartition AND NOT relhassubclass
       )
       OR (SELECT array_agg(attname::text ORDER BY attnum)
           FROM pg_attribute WHERE attrelid = 'public.education_local_migrations'::regclass
             AND attnum > 0 AND NOT attisdropped)
          IS DISTINCT FROM ARRAY['name', 'sha256', 'applied_at']
       OR EXISTS (
           SELECT name, sha256::text, applied_at FROM public.education_local_migrations
           EXCEPT ALL
           SELECT migration_name, value, applied_at
           FROM public.platform_migrations
           JOIN jsonb_each_text(checksums) ON key = migration_name
       ) THEN
        RAISE EXCEPTION 'Unverified Education local Core migration history';
    END IF;

    DROP TABLE public.education_local_migrations RESTRICT;
END $$;
