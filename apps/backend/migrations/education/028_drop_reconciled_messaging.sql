-- Invoked after 025a (chat) and 026 (notifications) in the same timeline transaction.
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM education.notifications source
        LEFT JOIN notifications.items target ON target.id = source.id
        WHERE (target.organization_id, target.person_id, target.room_id, target.message_id, target.created_at)
            IS DISTINCT FROM (source.organization_id, source.person_id, source.thread_id, source.message_id, source.created_at)
           OR (source.read_at IS NOT NULL AND (target.read_at IS NULL OR target.read_at > source.read_at))
    ) THEN
        RAISE EXCEPTION 'Notification history reconciliation is incomplete';
    END IF;
END $$;

DROP TABLE education.notifications, education.message_reactions, education.thread_members,
    education.messages, education.threads;
