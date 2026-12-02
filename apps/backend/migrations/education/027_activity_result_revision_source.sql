ALTER TABLE education.result_revisions
    ADD COLUMN source_activity_attempt_id uuid;

COMMENT ON COLUMN education.result_revisions.source_activity_attempt_id IS
    'Activity attempt that produced this revision. Retained as attribution if the attempt is erased.';
