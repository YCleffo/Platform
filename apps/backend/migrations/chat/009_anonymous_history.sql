-- Keep the thread and other members' replies without an identifier for the erased sender.
ALTER TABLE chat.messages
    ALTER COLUMN sender_person_id DROP NOT NULL,
    ADD CONSTRAINT chk_chat_anonymous_message CHECK (
        sender_person_id IS NOT NULL OR (
            deleted_for_all AND deleted_at IS NOT NULL AND sender_account_id IS NULL
            AND body IS NULL AND media_asset_id IS NULL AND client_key IS NULL AND metadata = '{}'::jsonb
        )
    );

-- Detach completed calls before removing the initiator's membership (the FK cascades).
ALTER TABLE chat.calls
    ALTER COLUMN initiator_id DROP NOT NULL,
    ALTER COLUMN client_key DROP NOT NULL,
    ADD CONSTRAINT chk_chat_anonymous_call CHECK (
        (initiator_id IS NOT NULL AND client_key IS NOT NULL)
        OR (state = 'ended' AND initiator_id IS NULL AND client_key IS NULL)
    );
