-- Only verify-upgrade.php has the temporary copies taken before Education 028.
WITH comparisons(entity, present, differs) AS (
    SELECT 'chat_room', t.id IS NOT NULL,
           ROW(t.organization_id, t.context_type, t.context_id, t.created_at)
               IS DISTINCT FROM ROW(s.organization_id, s.context_type, s.context_id, s.created_at)
    FROM pg_temp.history_threads s LEFT JOIN chat.rooms t ON t.id = s.id
    UNION ALL
    SELECT 'chat_member', t.room_id IS NOT NULL,
           t.organization_id IS DISTINCT FROM s.organization_id OR
           (s.last_read_at IS NOT NULL AND (t.last_read_at IS NULL OR t.last_read_at < s.last_read_at)) OR
           (s.last_read_message_id IS NOT NULL AND t.last_read_message_id IS NULL)
    FROM pg_temp.history_thread_members s LEFT JOIN chat.members t ON t.room_id = s.thread_id AND t.person_id = s.person_id
    UNION ALL
    SELECT 'chat_message', t.id IS NOT NULL,
           ROW(t.organization_id, t.room_id, t.sender_person_id, t.kind, t.body, t.media_asset_id,
               t.reply_to_id, t.metadata, t.client_key, t.created_at)
               IS DISTINCT FROM ROW(s.organization_id, s.thread_id, s.sender_person_id,
                   COALESCE(NULLIF(s.kind, ''), 'text'), s.body, s.media_asset_id, s.reply_to_id,
                   CASE WHEN jsonb_typeof(s.metadata) = 'object' THEN s.metadata ELSE jsonb_build_object('legacyMetadata', s.metadata) END,
                   s.client_key, s.created_at)
    FROM pg_temp.history_messages s LEFT JOIN chat.messages t ON t.id = s.id
    UNION ALL
    SELECT 'chat_reaction', t.id IS NOT NULL,
           ROW(t.organization_id, t.message_id, t.person_id, t.emoji, t.created_at)
               IS DISTINCT FROM ROW(s.organization_id, s.message_id, s.person_id, s.emoji, s.created_at)
    FROM pg_temp.history_message_reactions s LEFT JOIN chat.reactions t ON t.id = s.id
    UNION ALL
    SELECT 'notification', t.id IS NOT NULL,
           ROW(t.organization_id, t.person_id, t.parent_student_id, t.event_key, t.kind,
               t.resource_id, t.resource_path, t.room_id, t.message_id, t.created_at)
               IS DISTINCT FROM ROW(s.organization_id, s.person_id, s.parent_student_id, s.event_key, s.kind,
                   s.resource_id, s.resource_path, s.thread_id, s.message_id, s.created_at)
           OR (s.read_at IS NOT NULL AND (t.read_at IS NULL OR t.read_at > s.read_at))
    FROM pg_temp.history_notifications s LEFT JOIN notifications.items t ON t.id = s.id
), entities(entity) AS (
    VALUES ('chat_room'), ('chat_member'), ('chat_message'), ('chat_reaction'), ('notification')
)
SELECT entities.entity, count(comparisons.entity) AS source_count,
       count(*) FILTER (WHERE present) AS matched_count,
       count(*) FILTER (WHERE NOT present) AS missing_count,
       count(*) FILTER (WHERE present AND differs) AS difference_count
FROM entities LEFT JOIN comparisons USING (entity)
GROUP BY entities.entity
ORDER BY entities.entity;
