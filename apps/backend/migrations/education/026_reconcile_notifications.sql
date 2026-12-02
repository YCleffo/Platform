-- The initial backfill ran before some existing deployments finished writing Education notices.
-- Reconcile the immutable projection before copying missing rows. Read state is monotonic across clients.
DO $$
DECLARE
    source_count bigint;
    missing_count bigint;
    conflicting_ids bigint;
    conflicting_keys bigint;
    broken_references bigint;
    read_updates bigint;
    target_count bigint;
BEGIN
    CREATE TEMP TABLE education_notification_projection ON COMMIT DROP AS
    SELECT n.id, n.organization_id, n.person_id,
        CASE
            WHEN n.kind LIKE '%homework%' THEN 'homework'
            WHEN n.kind LIKE '%assessment%' THEN 'assessment'
            WHEN n.kind LIKE '%activity%' OR n.kind LIKE '%achievement%' THEN 'activity'
            WHEN n.kind LIKE '%schedule%' OR n.kind LIKE '%lesson%' THEN 'schedule'
            WHEN n.kind LIKE '%family%' THEN 'family'
            ELSE 'message'
        END AS category,
        n.kind, COALESCE(n.subject, t.subject, '') AS title, COALESCE(n.body, '') AS body,
        n.thread_id AS room_id, n.message_id,
        CASE
            WHEN n.kind LIKE '%homework%' THEN 'homework'
            WHEN n.kind LIKE '%assessment%' THEN 'assessment'
            WHEN n.kind LIKE '%activity%' THEN 'activity'
            WHEN n.thread_id IS NOT NULL THEN 'chat_room'
            ELSE NULL
        END AS resource_type,
        n.resource_id, n.resource_path, n.event_key, n.parent_student_id, n.created_at, n.read_at
    FROM education.notifications n
    LEFT JOIN education.threads t ON t.id = n.thread_id AND t.organization_id = n.organization_id;

    SELECT count(*) INTO source_count FROM education_notification_projection;
    SELECT count(*) FILTER (WHERE target.id IS NULL), count(*) FILTER (
        WHERE target.id IS NOT NULL AND (
            target.organization_id, target.person_id, target.category, target.kind,
            target.title, target.body, target.room_id, target.message_id, target.resource_type,
            target.resource_id, target.resource_path, target.event_key, target.parent_student_id, target.created_at
        ) IS DISTINCT FROM (
            source.organization_id, source.person_id, source.category, source.kind,
            source.title, source.body, source.room_id, source.message_id, source.resource_type,
            source.resource_id, source.resource_path, source.event_key, source.parent_student_id, source.created_at
        )
    ) INTO missing_count, conflicting_ids
    FROM education_notification_projection source
    LEFT JOIN notifications.items target USING (id);

    SELECT count(*) INTO conflicting_keys
    FROM education_notification_projection source
    JOIN notifications.items target USING (organization_id, person_id, event_key)
    WHERE source.id <> target.id;

    SELECT count(*) INTO broken_references
    FROM education_notification_projection source
    WHERE NOT EXISTS (SELECT 1 FROM core.organizations WHERE id = source.organization_id)
       OR NOT EXISTS (SELECT 1 FROM core.persons WHERE id = source.person_id)
       OR (source.parent_student_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM education.students WHERE id = source.parent_student_id AND organization_id = source.organization_id
       ))
       OR (source.room_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM chat.rooms WHERE id = source.room_id AND organization_id = source.organization_id
       ))
       OR (source.message_id IS NOT NULL AND NOT EXISTS (
            SELECT 1 FROM chat.messages WHERE id = source.message_id AND organization_id = source.organization_id AND room_id = source.room_id
       ));

    RAISE NOTICE 'Notification reconciliation: source=%, missing=%, UUID conflicts=%, event key conflicts=%, invalid references=%',
        source_count, missing_count, conflicting_ids, conflicting_keys, broken_references;
    IF conflicting_ids > 0 OR conflicting_keys > 0 OR broken_references > 0 THEN
        RAISE EXCEPTION 'Notification reconciliation rejected mismatched history (% UUID conflicts, % event key conflicts, % invalid references)',
            conflicting_ids, conflicting_keys, broken_references;
    END IF;

    INSERT INTO notifications.items (
        id, organization_id, person_id, category, kind, title, body, room_id, message_id,
        resource_type, resource_id, resource_path, event_key, parent_student_id, created_at, read_at
    )
    SELECT id, organization_id, person_id, category, kind, title, body, room_id, message_id,
        resource_type, resource_id, resource_path, event_key, parent_student_id, created_at, read_at
    FROM education_notification_projection source
    WHERE NOT EXISTS (SELECT 1 FROM notifications.items target WHERE target.id = source.id);

    UPDATE notifications.items target
    SET read_at = LEAST(target.read_at, source.read_at)
    FROM education_notification_projection source
    WHERE target.id = source.id AND source.read_at IS NOT NULL
      AND (target.read_at IS NULL OR target.read_at > source.read_at);
    GET DIAGNOSTICS read_updates = ROW_COUNT;

    SELECT count(*) INTO target_count
    FROM education_notification_projection source JOIN notifications.items target USING (id);
    IF source_count <> target_count THEN
        RAISE EXCEPTION 'Notification reconciliation is incomplete (% source rows, % target rows)', source_count, target_count;
    END IF;
    RAISE NOTICE 'Notification reconciliation: inserted=%, read states merged=%, target=%', missing_count, read_updates, target_count;
    DROP TABLE education_notification_projection;
END $$;
