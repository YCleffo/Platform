-- The initial backfill can already hold a notice for a since-deleted
-- organization. Retire only the redundant legacy homework copy when the
-- canonical row has the entire projection and has preserved its read state.
DO $$
BEGIN
    IF to_regclass('education.notifications') IS NULL THEN
        RETURN;
    END IF;

    LOCK TABLE education.notifications, notifications.items IN SHARE ROW EXCLUSIVE MODE;

    DELETE FROM education.notifications AS legacy
    USING notifications.items AS canonical
    WHERE canonical.id = legacy.id
      AND NOT EXISTS (SELECT 1 FROM core.organizations WHERE id = legacy.organization_id)
      AND legacy.kind LIKE '%homework%'
      AND legacy.thread_id IS NULL
      AND legacy.message_id IS NULL
      AND legacy.parent_student_id IS NULL
      AND canonical.category = 'homework'
      AND canonical.resource_type = 'homework'
      AND canonical.room_id IS NULL
      AND canonical.message_id IS NULL
      AND canonical.parent_student_id IS NULL
      AND (canonical.organization_id, canonical.person_id, canonical.kind,
           canonical.title, canonical.body, canonical.resource_id, canonical.resource_path,
           canonical.event_key, canonical.created_at)
          IS NOT DISTINCT FROM
          (legacy.organization_id, legacy.person_id, legacy.kind,
           COALESCE(legacy.subject, ''), COALESCE(legacy.body, ''), legacy.resource_id, legacy.resource_path,
           legacy.event_key, legacy.created_at)
      AND (legacy.read_at IS NULL OR canonical.read_at <= legacy.read_at);
END $$;
