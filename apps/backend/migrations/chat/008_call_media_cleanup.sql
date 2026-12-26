-- A room or its initiator may be erased while the media session is still open.
-- Only the opaque room identifier survives until the provider confirms deletion.
CREATE TABLE chat.call_media_cleanup (
    call_id uuid PRIMARY KEY,
    next_check_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

CREATE INDEX chat_call_media_cleanup_due ON chat.call_media_cleanup (next_check_at, call_id);

CREATE FUNCTION chat.queue_call_media_cleanup() RETURNS trigger
LANGUAGE plpgsql
SET search_path = pg_catalog, chat
AS $$
BEGIN
    IF OLD.media_closed_at IS NULL THEN
        INSERT INTO chat.call_media_cleanup (call_id) VALUES (OLD.id) ON CONFLICT DO NOTHING;
    END IF;
    RETURN OLD;
END;
$$;

CREATE TRIGGER chat_calls_queue_media_cleanup
    AFTER DELETE ON chat.calls
    FOR EACH ROW EXECUTE FUNCTION chat.queue_call_media_cleanup();

DO $$
DECLARE
    app_role text;
BEGIN
    FOREACH app_role IN ARRAY ARRAY['platform_core_runtime', 'platform_core_maintenance'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app_role) THEN
            EXECUTE format('GRANT SELECT, INSERT, UPDATE, DELETE ON chat.call_media_cleanup TO %I', app_role);
        END IF;
    END LOOP;
END $$;
