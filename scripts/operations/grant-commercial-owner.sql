-- Run in the Commercial database as its administrator. Both IDs are explicit,
-- previously verified identities; this script never matches email addresses.
\set ON_ERROR_STOP on
BEGIN;

SELECT set_config('platform.owner_control_user_id', :'control_user_id', true) AS control_user_id,
       set_config('platform.owner_core_account_id', :'core_account_id', true) AS core_account_id
\gset

DO $grant$
DECLARE
    owner_id uuid := current_setting('platform.owner_control_user_id')::uuid;
    core_id uuid := current_setting('platform.owner_core_account_id')::uuid;
    authority text := 'urn:platform:core-owner:' || core_id;
BEGIN
    PERFORM 1 FROM commercial.control_users
    WHERE id = owner_id AND status = 'active' AND email_verified_at IS NOT NULL AND password_hash IS NOT NULL
    FOR UPDATE;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'An active, verified Commercial user with credentials is required.';
    END IF;

    -- This operation only adds grants. It never replaces an independent
    -- authorization reference or restores an explicitly revoked grant.
    WITH catalog AS (
        INSERT INTO commercial.catalog_operators (control_user_id, authorization_reference)
        VALUES (owner_id, authority)
        ON CONFLICT (control_user_id) DO NOTHING RETURNING 1
    ), privacy AS (
        INSERT INTO commercial.privacy_operators (control_user_id, authorization_reference)
        VALUES (owner_id, authority)
        ON CONFLICT (control_user_id) DO NOTHING RETURNING 1
    ), finance AS (
        INSERT INTO commercial.financial_operators (control_user_id, authorization_reference)
        VALUES (owner_id, authority)
        ON CONFLICT (control_user_id) DO NOTHING RETURNING 1
    )
    INSERT INTO commercial.audit_events (actor_type, action, resource_type, resource_id, outcome)
    SELECT 'system', 'operator.platform_owner_authorized', 'control_user', owner_id::text, 'success'
    WHERE EXISTS (SELECT 1 FROM catalog UNION ALL SELECT 1 FROM privacy UNION ALL SELECT 1 FROM finance);

    PERFORM 1 FROM commercial.catalog_operators c
    JOIN commercial.privacy_operators p USING (control_user_id)
    JOIN commercial.financial_operators f USING (control_user_id)
    WHERE c.control_user_id = owner_id AND c.revoked_at IS NULL
      AND p.authorization_reference <> '' AND f.revoked_at IS NULL
    FOR SHARE OF c, p, f;
    IF NOT FOUND THEN
        RAISE EXCEPTION 'A Commercial operator grant was revoked. Review it separately.';
    END IF;
END
$grant$;

COMMIT;
