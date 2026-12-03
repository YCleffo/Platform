ALTER TABLE chat.members
    ADD COLUMN last_delivered_at timestamptz,
    ADD COLUMN last_delivered_message_id uuid;

ALTER TABLE chat.rooms ADD COLUMN client_key varchar(128);
CREATE UNIQUE INDEX chat_rooms_idempotency ON chat.rooms (organization_id, created_by_person_id, client_key)
    WHERE client_key IS NOT NULL;

DROP INDEX chat.chat_messages_room_seq_idx;
CREATE INDEX chat_messages_room_sequence_lookup ON chat.messages (room_id, seq) INCLUDE (created_at, id);
CREATE INDEX chat_messages_sender_idx ON chat.messages (sender_person_id);
CREATE INDEX chat_members_privacy_idx ON chat.members (person_id);
