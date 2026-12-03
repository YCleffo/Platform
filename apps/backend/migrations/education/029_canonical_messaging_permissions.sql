INSERT INTO core.role_permissions (role_id, permission_id)
SELECT grants.role_id, canonical.id
FROM core.role_permissions grants
JOIN core.permissions legacy ON legacy.id = grants.permission_id
CROSS JOIN core.permissions canonical
WHERE legacy.code = 'education.messages.use'
  AND canonical.code IN ('chat.use', 'chat.rooms.direct', 'notifications.use', 'realtime.connect')
ON CONFLICT DO NOTHING;

DELETE FROM core.role_permissions grants USING core.permissions legacy
WHERE legacy.id = grants.permission_id AND legacy.code = 'education.messages.use';

DELETE FROM core.permissions WHERE code = 'education.messages.use';
