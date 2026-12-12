-- Early mirrored rooms could be created in Chat just after the legacy room.
-- Preserve the earlier timestamp when the existing room has the same identity
-- and no recorded canonical creator. The reconciliation still validates
-- tenant, title, context, membership and message history before dropping legacy data.
DO $$
BEGIN
    IF to_regclass('education.threads') IS NULL THEN
        RETURN;
    END IF;

    LOCK TABLE education.threads IN ACCESS EXCLUSIVE MODE;

    UPDATE chat.rooms AS room
    SET created_at = legacy.created_at
    FROM education.threads AS legacy
    WHERE room.id = legacy.id
      AND room.organization_id = legacy.organization_id
      AND room.title = legacy.subject
      AND (room.context_type, room.context_id) IS NOT DISTINCT FROM (legacy.context_type, legacy.context_id)
      AND room.created_by_account_id IS NULL
      AND room.created_by_person_id IS NULL
      AND legacy.created_at < room.created_at;
END $$;
