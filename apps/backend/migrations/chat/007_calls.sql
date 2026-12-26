CREATE TABLE chat.calls (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    organization_id uuid NOT NULL,
    room_id uuid NOT NULL,
    initiator_id uuid NOT NULL,
    client_key uuid NOT NULL,
    kind varchar(8) NOT NULL CHECK (kind IN ('audio', 'video')),
    group_call boolean NOT NULL,
    state varchar(12) NOT NULL DEFAULT 'opening' CHECK (state IN ('opening', 'ringing', 'active', 'ended')),
    revision integer NOT NULL DEFAULT 1 CHECK (revision > 0),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    ring_until timestamptz NOT NULL DEFAULT (clock_timestamp() + interval '45 seconds'),
    connected_at timestamptz,
    ended_at timestamptz,
    end_reason varchar(24) CHECK (end_reason IN ('declined', 'cancelled', 'hangup', 'timeout', 'access_revoked', 'disconnected', 'unavailable')),
    next_check_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    media_closed_at timestamptz,
    FOREIGN KEY (room_id, organization_id) REFERENCES chat.rooms(id, organization_id) ON DELETE CASCADE,
    FOREIGN KEY (room_id, initiator_id) REFERENCES chat.members(room_id, person_id) ON DELETE CASCADE,
    UNIQUE (id, room_id),
    UNIQUE (room_id, initiator_id, client_key),
    CHECK ((state = 'ended') = (ended_at IS NOT NULL AND end_reason IS NOT NULL)),
    CHECK ((ended_at IS NULL) = (end_reason IS NULL)),
    CHECK (state <> 'active' OR connected_at IS NOT NULL),
    CHECK (state NOT IN ('opening', 'ringing') OR connected_at IS NULL),
    CHECK (media_closed_at IS NULL OR state = 'ended')
);

CREATE UNIQUE INDEX chat_one_open_call_per_room ON chat.calls (room_id) WHERE state <> 'ended';
CREATE INDEX chat_calls_due ON chat.calls (next_check_at, id) WHERE media_closed_at IS NULL;

CREATE TABLE chat.call_members (
    call_id uuid NOT NULL,
    room_id uuid NOT NULL,
    person_id uuid NOT NULL,
    status varchar(12) NOT NULL CHECK (status IN ('invited', 'joined', 'declined', 'missed', 'left')),
    account_id uuid,
    session_id uuid,
    client_key uuid,
    media_id uuid,
    joined_at timestamptz,
    left_at timestamptz,
    last_seen_at timestamptz,
    revoked_at timestamptz,
    PRIMARY KEY (call_id, person_id),
    FOREIGN KEY (call_id, room_id) REFERENCES chat.calls(id, room_id) ON DELETE CASCADE,
    FOREIGN KEY (room_id, person_id) REFERENCES chat.members(room_id, person_id) ON DELETE CASCADE,
    UNIQUE (media_id),
    CHECK ((status IN ('joined', 'left')) = (joined_at IS NOT NULL)),
    CHECK ((status IN ('declined', 'missed', 'left')) = (left_at IS NOT NULL)),
    CHECK ((joined_at IS NULL AND num_nonnulls(account_id, session_id, client_key, media_id, last_seen_at) = 0)
        OR (joined_at IS NOT NULL AND num_nonnulls(account_id, session_id, client_key, media_id, last_seen_at) = 5)),
    CHECK (revoked_at IS NULL OR status = 'left')
);

CREATE UNIQUE INDEX chat_one_joined_call_per_person ON chat.call_members (person_id) WHERE status = 'joined';
CREATE INDEX chat_call_members_person ON chat.call_members (person_id, call_id);
CREATE INDEX chat_call_members_room ON chat.call_members (room_id, person_id);

DO $$
DECLARE
    app_role text;
BEGIN
    FOREACH app_role IN ARRAY ARRAY['platform_core_runtime', 'platform_core_maintenance'] LOOP
        IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = app_role) THEN
            EXECUTE format('GRANT SELECT, INSERT, UPDATE ON chat.calls, chat.call_members TO %I', app_role);
        END IF;
    END LOOP;
END $$;
