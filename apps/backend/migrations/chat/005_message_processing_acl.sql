CREATE VIEW chat.visible_messages WITH (security_barrier = true) AS
SELECT message.*
FROM chat.messages message
WHERE NOT EXISTS (
    SELECT 1 FROM core.privacy_processing_blocks block
    WHERE block.subject_person_id = message.sender_person_id AND block.released_at IS NULL
      AND block.started_at <= now() AND (block.expires_at IS NULL OR block.expires_at > now())
      AND (block.scope_type = 'subject' OR (block.scope_type = 'resource'
           AND block.resource_type IN ('chat.message', 'education.message') AND block.resource_id = message.id
           AND block.purpose_code IS NULL))
);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT ON chat.visible_messages TO platform_core_runtime;
    END IF;
END $$;
