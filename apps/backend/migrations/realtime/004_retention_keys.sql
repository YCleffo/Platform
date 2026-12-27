-- Keep every Realtime privacy reader on the same projection. Prefixes disambiguate
-- identifiers even when a person UUID coincides with another user's account UUID.
CREATE FUNCTION realtime.retention_keys(
    actor_person_id uuid, actor_account_id uuid, channel text, aggregate_type text,
    aggregate_id text, payload jsonb, target_person_ids jsonb
) RETURNS text[] LANGUAGE sql IMMUTABLE PARALLEL SAFE
RETURN ARRAY(
    SELECT kind || lower(id)
    FROM (
        VALUES
            ('p:', actor_person_id::text),
            ('a:', actor_account_id::text),
            ('p:', CASE WHEN channel LIKE 'user:%' THEN substring(channel FROM 6) END),
            ('p:', CASE WHEN aggregate_type = 'presence' THEN aggregate_id END),
            ('p:', payload->>'personId'),
            ('p:', payload->>'senderPersonId'),
            ('a:', payload->>'accountId'),
            ('a:', payload->>'targetAccountId')
        UNION ALL SELECT 'p:', jsonb_array_elements_text(target_person_ids)
    ) AS refs(kind, id)
    -- PostgreSQL accepts 32 hex digits, up to 7 dashes and optional braces.
    -- Never make long, unrelated JSON values into oversized GIN keys.
    WHERE octet_length(id) BETWEEN 32 AND 41
);

CREATE INDEX realtime_outbox_retention_idx ON realtime.outbox_events
    USING gin (realtime.retention_keys(actor_person_id, actor_account_id, channel,
        aggregate_type, aggregate_id, payload, target_person_ids))
    -- Keep pending-list scans from tipping LIMIT 1 subject probes back to a full table scan.
    WITH (fastupdate = off)
    WHERE event_type NOT LIKE 'chat.%';
