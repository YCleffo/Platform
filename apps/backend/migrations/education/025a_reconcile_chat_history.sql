-- Preserve the legacy source until all tables have been reconciled in the same migration transaction.
LOCK TABLE education.threads, education.thread_members, education.messages,
    education.message_reactions, education.notifications IN ACCESS EXCLUSIVE MODE;

INSERT INTO chat.rooms (
    id, organization_id, room_type, title, context_type, context_id, last_activity_at, created_at, updated_at
)
SELECT t.id, t.organization_id,
    CASE WHEN t.context_type IS NOT NULL THEN 'context'
         WHEN (SELECT count(*) FROM education.thread_members tm WHERE tm.thread_id = t.id) > 2 THEN 'group'
         ELSE 'direct' END,
    t.subject, t.context_type, t.context_id, t.last_activity_at, t.created_at, t.last_activity_at
FROM education.threads t
ON CONFLICT (id) DO NOTHING;

INSERT INTO chat.members (room_id, organization_id, person_id, joined_at, last_read_at, last_read_message_id)
SELECT tm.thread_id, tm.organization_id, tm.person_id, t.created_at, tm.last_read_at, tm.last_read_message_id
FROM education.thread_members tm
JOIN education.threads t ON t.id = tm.thread_id AND t.organization_id = tm.organization_id
ON CONFLICT (room_id, person_id) DO NOTHING;

UPDATE chat.members target
SET last_read_at = source.last_read_at, last_read_message_id = source.last_read_message_id
FROM education.thread_members source
WHERE target.room_id = source.thread_id AND target.person_id = source.person_id
  AND target.organization_id = source.organization_id AND source.last_read_at IS NOT NULL
  AND (target.last_read_at IS NULL OR
      (target.last_read_at, COALESCE(target.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))
      < (source.last_read_at, COALESCE(source.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid)));

INSERT INTO chat.messages (id, room_id, organization_id, sender_person_id, kind, body,
    media_asset_id, metadata, client_key, created_at, updated_at)
SELECT id, thread_id, organization_id, sender_person_id, COALESCE(NULLIF(kind, ''), 'text'), body,
    media_asset_id,
    CASE WHEN jsonb_typeof(metadata) = 'object' THEN metadata ELSE jsonb_build_object('legacyMetadata', metadata) END,
    client_key, created_at, created_at
FROM education.messages
ORDER BY created_at, id
ON CONFLICT (id) DO NOTHING;

UPDATE chat.messages target
SET metadata = jsonb_build_object('legacyMetadata', source.metadata)
FROM education.messages source
WHERE target.id = source.id AND target.room_id = source.thread_id
  AND target.organization_id = source.organization_id AND target.metadata = '{}'::jsonb
  AND jsonb_typeof(source.metadata) <> 'object';

UPDATE chat.messages target
SET reply_to_id = source.reply_to_id
FROM education.messages source
JOIN chat.messages reply ON reply.id = source.reply_to_id
    AND reply.organization_id = source.organization_id AND reply.room_id = source.thread_id
WHERE target.id = source.id AND target.organization_id = source.organization_id
  AND target.room_id = source.thread_id AND target.reply_to_id IS NULL;

INSERT INTO chat.reactions (id, message_id, organization_id, person_id, emoji, created_at)
SELECT id, message_id, organization_id, person_id, emoji, created_at FROM education.message_reactions
ON CONFLICT (id) DO NOTHING;

UPDATE chat.rooms r
SET last_message_id = latest.id, last_activity_at = GREATEST(r.last_activity_at, latest.created_at)
FROM (
    SELECT DISTINCT ON (m.room_id) m.room_id, m.organization_id, m.id, m.created_at
    FROM chat.messages m JOIN education.threads t ON t.id = m.room_id AND t.organization_id = m.organization_id
    WHERE m.deleted_at IS NULL
    ORDER BY m.room_id, m.created_at DESC, m.id DESC
) latest
WHERE r.id = latest.room_id AND r.organization_id = latest.organization_id;

DO $$
DECLARE
    rooms bigint;
    members bigint;
    messages bigint;
    reactions bigint;
BEGIN
    SELECT count(*) INTO rooms FROM education.threads s LEFT JOIN chat.rooms t ON t.id = s.id
    WHERE (t.organization_id, t.title, t.context_type, t.context_id, t.created_at)
        IS DISTINCT FROM (s.organization_id, s.subject, s.context_type, s.context_id, s.created_at)
       OR t.last_activity_at < s.last_activity_at;

    SELECT count(*) INTO members FROM education.thread_members s
    LEFT JOIN chat.members t ON t.room_id = s.thread_id AND t.person_id = s.person_id
    WHERE t.organization_id IS DISTINCT FROM s.organization_id
       OR (s.last_read_at IS NOT NULL AND (t.last_read_at IS NULL OR
           (t.last_read_at, COALESCE(t.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))
           < (s.last_read_at, COALESCE(s.last_read_message_id, 'ffffffff-ffff-ffff-ffff-ffffffffffff'::uuid))))
       OR (s.last_read_at IS NULL AND s.last_read_message_id IS NOT NULL
           AND t.last_read_at IS NULL AND t.last_read_message_id IS DISTINCT FROM s.last_read_message_id);

    SELECT count(*) INTO messages FROM education.messages s
    LEFT JOIN chat.messages t ON t.id = s.id
    WHERE (t.room_id, t.organization_id, t.sender_person_id, t.kind, t.media_asset_id, t.reply_to_id,
           t.metadata, t.client_key, t.created_at)
        IS DISTINCT FROM (s.thread_id, s.organization_id, s.sender_person_id, COALESCE(NULLIF(s.kind, ''), 'text'),
           s.media_asset_id, s.reply_to_id,
           CASE WHEN jsonb_typeof(s.metadata) = 'object' THEN s.metadata ELSE jsonb_build_object('legacyMetadata', s.metadata) END,
           s.client_key, s.created_at)
       OR (t.body IS DISTINCT FROM s.body AND t.deleted_at IS NULL AND NOT EXISTS (
           SELECT 1 FROM chat.message_edits e WHERE e.message_id = t.id AND e.previous_body IS NOT DISTINCT FROM s.body
       ))
       OR (s.reply_to_id IS NOT NULL AND NOT EXISTS (
           SELECT 1 FROM chat.messages reply
           WHERE reply.id = s.reply_to_id AND reply.room_id = s.thread_id AND reply.organization_id = s.organization_id
       ))
       OR (s.media_asset_id IS NOT NULL AND NOT EXISTS (
           SELECT 1 FROM media.assets asset
           WHERE asset.id = s.media_asset_id AND asset.organization_id = s.organization_id
       ));

    SELECT count(*) INTO reactions FROM education.message_reactions s
    LEFT JOIN chat.reactions t ON t.id = s.id
    LEFT JOIN chat.messages m ON m.id = s.message_id AND m.organization_id = s.organization_id
    WHERE m.id IS NULL OR (t.message_id, t.organization_id, t.person_id, t.emoji, t.created_at)
        IS DISTINCT FROM (s.message_id, s.organization_id, s.person_id, s.emoji, s.created_at);

    IF rooms + members + messages + reactions <> 0 THEN
        RAISE EXCEPTION 'Chat history reconciliation failed (rooms %, members %, messages %, reactions %)',
            rooms, members, messages, reactions;
    END IF;
    RAISE NOTICE 'Chat history reconciled: % rooms, % members, % messages, % reactions; zero mismatches',
        (SELECT count(*) FROM education.threads), (SELECT count(*) FROM education.thread_members),
        (SELECT count(*) FROM education.messages), (SELECT count(*) FROM education.message_reactions);
END $$;
