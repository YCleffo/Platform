-- The Typing plugin generates exercises. Attempts contain their own immutable text.
-- Match all 30 shipped rows after 014 and 016, excluding only the installation time.
LOCK TABLE education.activity_exercise_sets IN ACCESS EXCLUSIVE MODE;
DO $$
DECLARE
    seed_hash text;
BEGIN
    IF row_security_active('education.activity_exercise_sets') THEN
        RAISE EXCEPTION 'Cannot verify all Education exercise sets';
    END IF;
    SELECT encode(sha256(convert_to(jsonb_agg(
        to_jsonb(s) - 'created_at' ORDER BY code COLLATE "C", version
    )::text, 'UTF8')), 'hex')
    INTO seed_hash
    FROM education.activity_exercise_sets s;

    IF seed_hash IS NOT NULL AND seed_hash <> 'e5c505ef912e948ea2f3d61630fb86a048318f2009d76d9afc6c4e3e90f49e53' THEN
        RAISE EXCEPTION 'Custom Education exercise sets require review before upgrade';
    END IF;
END $$;
DROP TABLE education.activity_exercise_sets RESTRICT;
