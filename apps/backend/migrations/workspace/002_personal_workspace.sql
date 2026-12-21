INSERT INTO core.role_permissions (role_id, permission_id)
SELECT r.id, p.id
FROM core.roles r
JOIN core.permissions p ON p.code IN (
    'workspace.use', 'chat.use', 'chat.rooms.direct', 'chat.rooms.group',
    'realtime.connect', 'notifications.use'
)
WHERE r.code = 'core.member' AND r.is_system AND r.is_protected
ON CONFLICT DO NOTHING;
