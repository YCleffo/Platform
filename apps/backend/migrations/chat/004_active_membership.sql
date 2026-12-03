CREATE VIEW chat.active_members WITH (security_barrier = true) AS
SELECT member.*
FROM chat.members member
JOIN core.organization_memberships org_member
  ON org_member.person_id = member.person_id AND org_member.organization_id = member.organization_id
JOIN core.organizations org ON org.id = member.organization_id
JOIN core.persons person ON person.id = member.person_id
WHERE member.left_at IS NULL AND org.status = 'active' AND org_member.status = 'active'
  AND person.status = 'active'
  AND NOT EXISTS (
      SELECT 1 FROM core.privacy_processing_blocks block
      WHERE block.subject_person_id = member.person_id AND block.released_at IS NULL
        AND block.started_at <= now() AND (block.expires_at IS NULL OR block.expires_at > now())
        AND (block.scope_type = 'subject' OR (block.scope_type = 'resource'
            AND block.resource_type IN ('chat.room', 'education.thread') AND block.resource_id = member.room_id
            AND block.purpose_code IS NULL))
  );

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT ON chat.active_members TO platform_core_runtime;
    END IF;
END $$;
