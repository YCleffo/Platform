-- The owner creates the grants. All access checks below run as the application.
BEGIN;
WITH candidate AS (SELECT uuidv7()::text || '@operator-grant.test' AS email)
INSERT INTO commercial.control_users (email, email_normalized, status, email_verified_at, password_hash)
SELECT email, email, 'active', now(), 'role-gate-fixture' FROM candidate RETURNING id AS operator_id \gset
INSERT INTO commercial.financial_operators (control_user_id, authorization_reference) VALUES (:'operator_id', 'urn:test:finance');
INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference) VALUES (:'operator_id', 'urn:test:privacy');
SELECT set_config('probe.operator_id', :'operator_id', true);
SET LOCAL ROLE :"runtime_role";
DO $$
DECLARE
    target regclass;
    actor uuid := current_setting('probe.operator_id')::uuid;
    locked uuid;
BEGIN
    FOREACH target IN ARRAY ARRAY['commercial.financial_operators'::regclass, 'commercial.privacy_operators'::regclass,
                                  'commercial.catalog_operators'::regclass] LOOP
        IF NOT has_table_privilege(current_user, target, 'SELECT')
           OR has_any_column_privilege(current_user, target, 'INSERT')
           OR has_table_privilege(current_user, target, 'DELETE, TRUNCATE')
           OR EXISTS (SELECT FROM pg_attribute WHERE attrelid=target AND attnum>0 AND NOT attisdropped
                      AND (attname <> 'control_user_id' OR target='commercial.catalog_operators'::regclass)
                      AND has_column_privilege(current_user, target, attnum, 'UPDATE')) THEN
            RAISE EXCEPTION 'Unexpected operator grant privileges on %', target;
        END IF;
        IF target='commercial.catalog_operators'::regclass THEN CONTINUE; END IF;
        EXECUTE format('SELECT o.control_user_id FROM %s o JOIN commercial.control_users u ON u.id=o.control_user_id
                        WHERE u.id=$1 FOR SHARE OF o, u', target) INTO locked USING actor;
        IF locked IS DISTINCT FROM actor THEN RAISE EXCEPTION 'Missing lock on %', target; END IF;
        BEGIN
            EXECUTE format('UPDATE %s SET control_user_id=control_user_id WHERE control_user_id=$1', target) USING actor;
            RAISE EXCEPTION 'Application could modify operator identity on %', target;
        EXCEPTION WHEN check_violation THEN NULL;
        END;
    END LOOP;
    target := 'commercial.refund_late_conflicts'::regclass;
    IF NOT has_table_privilege(current_user, target, 'SELECT') OR NOT has_table_privilege(current_user, target, 'INSERT')
       OR has_any_column_privilege(current_user, target, 'UPDATE') OR has_table_privilege(current_user, target, 'DELETE, TRUNCATE') THEN
        RAISE EXCEPTION 'Refund evidence must be readable and append-only';
    END IF;
END $$;
ROLLBACK;
