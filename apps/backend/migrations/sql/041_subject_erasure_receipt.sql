-- The receipt and the subject-owned rows change in the same transaction.
-- Existing erasure items are not retroactively marked as executed.
ALTER TABLE core.privacy_erasure_items
    ADD COLUMN subject_deleted_at timestamptz,
    ADD CONSTRAINT chk_erasure_subject_deleted
        CHECK (subject_deleted_at IS NULL OR planned_action IS NOT DISTINCT FROM 'delete');
