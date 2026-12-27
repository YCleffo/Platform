-- Drive and chat attachments worked in earlier releases without checking this module.
-- Every state change records enabled_at or disabled_at, so an administrator's choice is left alone.
UPDATE core.modules
SET enabled = true
WHERE code = 'media' AND NOT enabled AND enabled_at IS NULL AND disabled_at IS NULL;
