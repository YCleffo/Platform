-- DeviceErasureHandler reconciles through core.privacy_erasure_items.subject_deleted_at.
-- Never infer an erasure outcome from a row in the unused module table.
LOCK TABLE device_management.privacy_receipts IN ACCESS EXCLUSIVE MODE;
DO $$
BEGIN
    IF row_security_active('device_management.privacy_receipts')
        OR EXISTS (SELECT FROM device_management.privacy_receipts) THEN
        RAISE EXCEPTION 'Device privacy receipts require retention review before upgrade';
    END IF;
END $$;
DROP TABLE device_management.privacy_receipts RESTRICT;
