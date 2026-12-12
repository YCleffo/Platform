-- The first 024 artifact omitted Activity grants. The Activity Engine can have
-- been installed before Education, when its initial grants had no teacher role.
INSERT INTO core.role_permissions(role_id, permission_id)
SELECT r.id, p.id
FROM core.roles r
JOIN core.permissions p ON p.code IN ('activity.create', 'activity.assign', 'activity.review')
WHERE r.code = 'education.teacher'
  AND EXISTS (
      SELECT 1
      FROM education.module_migrations
      WHERE name = '024_homework_activity_consolidation.sql'
        AND sha256 = '7ff3d7567195257c8ce5ca49f8778e4256f9a6815c9eddbc38a24ee80dd2c155'
  )
ON CONFLICT DO NOTHING;
