-- Older evidence is verified against the configured keys. Never guess its original key.
ALTER TABLE core.privacy_destruction_evidence
    ADD COLUMN reference_key_id char(64) CHECK (reference_key_id ~ '^[a-f0-9]{64}$');

-- Keep only an outcome on the original item. Missing historical evidence remains unconfirmed.
ALTER TABLE core.privacy_erasure_items
    ADD COLUMN evidence_retired boolean NOT NULL DEFAULT false,
    ADD CONSTRAINT chk_erasure_evidence_retired CHECK (NOT evidence_retired OR status = 'completed');

CREATE FUNCTION core.protect_erasure_retirement() RETURNS trigger LANGUAGE plpgsql AS $$
BEGIN
    IF TG_OP = 'UPDATE' AND OLD.evidence_retired THEN
        IF OLD IS DISTINCT FROM NEW THEN
            RAISE EXCEPTION 'Retired erasure item is immutable' USING ERRCODE = 'check_violation';
        END IF;
    ELSIF NEW.evidence_retired AND (
        TG_OP = 'INSERT' OR current_setting('app.privacy_lifecycle', true) IS DISTINCT FROM 'on'
        OR NOT EXISTS (
            SELECT 1 FROM core.privacy_destruction_evidence e
            WHERE e.item_id = NEW.id AND e.case_id = NEW.case_id AND e.resource_type = NEW.resource_type
                AND e.policy_code = NEW.policy_code AND e.action = NEW.planned_action
        )
    ) THEN
        RAISE EXCEPTION 'Unverified evidence retirement' USING ERRCODE = 'check_violation';
    END IF;
    RETURN NEW;
END;
$$;

CREATE TRIGGER trg_protect_erasure_retirement
    BEFORE INSERT OR UPDATE ON core.privacy_erasure_items
    FOR EACH ROW EXECUTE FUNCTION core.protect_erasure_retirement();
