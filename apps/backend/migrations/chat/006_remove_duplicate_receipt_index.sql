-- Fail closed on installations where the covering unique index has drifted.
SET LOCAL lock_timeout = '5s';
DO $$
BEGIN
    IF NOT EXISTS (
        SELECT 1 FROM pg_index
        WHERE indexrelid = 'chat.delivery_receipts_pkey'::regclass
          AND indrelid = 'chat.delivery_receipts'::regclass
          AND indisunique AND indisready AND indisvalid
          AND indpred IS NULL AND indnkeyatts = 2
          AND pg_get_indexdef(indexrelid, 1, false) = 'message_id'
          AND pg_get_indexdef(indexrelid, 2, false) = 'person_id'
    ) THEN
        RAISE EXCEPTION 'Expected unique index on chat.delivery_receipts (message_id, person_id)';
    END IF;
END
$$;

DROP INDEX chat.chat_delivery_receipts_msg_person_idx RESTRICT;
