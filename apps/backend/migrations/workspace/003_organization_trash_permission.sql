-- Existing administration rights alone do not authorize a shared purge.
INSERT INTO core.permissions (module_id, code, name, description, is_system)
SELECT id, 'workspace.trash.empty_organization', 'Empty shared organization trash',
       'Permanently delete items marked as organization-owned by their provider', true
FROM core.modules
WHERE code = 'workspace'
ON CONFLICT (code) DO NOTHING;
