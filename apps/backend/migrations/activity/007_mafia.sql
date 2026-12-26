CREATE TABLE activity.mafia_games (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    organization_id uuid NOT NULL,
    host_person_id uuid NOT NULL,
    host_account_id uuid NOT NULL,
    activation timestamptz NOT NULL,
    create_command_id uuid NOT NULL,
    create_hash char(64) NOT NULL,
    title varchar(120) NOT NULL CHECK (btrim(title) <> ''),
    mode varchar(8) NOT NULL CHECK (mode IN ('online', 'table')),
    mafia_count smallint NOT NULL CHECK (mafia_count BETWEEN 1 AND 12),
    doctor boolean NOT NULL,
    detective boolean NOT NULL,
    night_seconds smallint NOT NULL CHECK (night_seconds BETWEEN 10 AND 120),
    discussion_seconds smallint NOT NULL CHECK (discussion_seconds BETWEEN 15 AND 300),
    vote_seconds smallint NOT NULL CHECK (vote_seconds BETWEEN 10 AND 120),
    phase varchar(12) NOT NULL DEFAULT 'lobby'
        CHECK (phase IN ('lobby', 'mafia', 'doctor', 'detective', 'dawn', 'discussion', 'vote', 'result', 'finished')),
    step integer NOT NULL DEFAULT 0 CHECK (step >= 0),
    revision integer NOT NULL DEFAULT 1 CHECK (revision > step),
    round integer NOT NULL DEFAULT 0 CHECK (round >= 0),
    deadline timestamptz,
    winner varchar(12) CHECK (winner IN ('citizens', 'mafia', 'cancelled')),
    eliminated_id uuid,
    new_game_id uuid,
    created_at timestamptz NOT NULL DEFAULT clock_timestamp(),
    UNIQUE (organization_id, id),
    UNIQUE (organization_id, host_person_id, create_command_id),
    FOREIGN KEY (organization_id, new_game_id)
        REFERENCES activity.mafia_games (organization_id, id) ON DELETE SET NULL (new_game_id),
    CHECK (new_game_id IS NULL OR (new_game_id <> id AND phase = 'finished')),
    CHECK ((phase = 'finished') = (winner IS NOT NULL)),
    CHECK ((phase = 'lobby') = (step = 0)),
    CHECK (round > 0 OR phase = 'lobby' OR (phase = 'finished' AND winner = 'cancelled')),
    CHECK ((deadline IS NOT NULL) = (mode = 'online' AND phase NOT IN ('lobby', 'finished'))),
    CHECK (mode <> 'online' OR (doctor AND detective AND mafia_count <= 5))
);

CREATE INDEX mafia_games_list ON activity.mafia_games (organization_id, created_at DESC, id DESC);
CREATE INDEX mafia_games_host ON activity.mafia_games (host_person_id, organization_id);
CREATE INDEX mafia_games_due ON activity.mafia_games (deadline, id) WHERE deadline IS NOT NULL;

CREATE TABLE activity.mafia_players (
    id uuid PRIMARY KEY DEFAULT uuidv7(),
    organization_id uuid NOT NULL,
    game_id uuid NOT NULL,
    seat smallint NOT NULL CHECK (seat BETWEEN 1 AND 25),
    person_id uuid,
    account_id uuid,
    name varchar(60),
    role varchar(12) CHECK (role IN ('mafia', 'doctor', 'detective', 'citizen')),
    ready boolean NOT NULL,
    alive boolean NOT NULL DEFAULT true,
    withdrawn boolean NOT NULL DEFAULT false,
    FOREIGN KEY (organization_id, game_id)
        REFERENCES activity.mafia_games (organization_id, id) ON DELETE CASCADE,
    UNIQUE (organization_id, game_id, id),
    UNIQUE (organization_id, game_id, seat),
    UNIQUE (organization_id, game_id, person_id),
    CHECK ((person_id IS NOT NULL AND account_id IS NOT NULL AND name IS NULL)
        OR (person_id IS NULL AND account_id IS NULL AND name IS NOT NULL AND btrim(name) <> '')),
    CHECK (NOT withdrawn OR NOT alive)
);

CREATE INDEX mafia_players_person ON activity.mafia_players (person_id, organization_id, game_id);
CREATE UNIQUE INDEX mafia_players_name ON activity.mafia_players (organization_id, game_id, lower(name))
    WHERE name IS NOT NULL;
CREATE UNIQUE INDEX mafia_players_special_role ON activity.mafia_players (organization_id, game_id, role)
    WHERE role IN ('doctor', 'detective');

ALTER TABLE activity.mafia_games ADD CONSTRAINT mafia_games_eliminated_fkey
    FOREIGN KEY (organization_id, id, eliminated_id)
    REFERENCES activity.mafia_players (organization_id, game_id, id) ON DELETE SET NULL (eliminated_id);

CREATE TABLE activity.mafia_votes (
    organization_id uuid NOT NULL,
    game_id uuid NOT NULL,
    round integer NOT NULL CHECK (round > 0),
    phase varchar(12) NOT NULL CHECK (phase IN ('mafia', 'doctor', 'detective', 'vote')),
    voter_id uuid NOT NULL,
    target_id uuid,
    PRIMARY KEY (organization_id, game_id, round, phase, voter_id),
    FOREIGN KEY (organization_id, game_id, voter_id)
        REFERENCES activity.mafia_players (organization_id, game_id, id) ON DELETE CASCADE,
    FOREIGN KEY (organization_id, game_id, target_id)
        REFERENCES activity.mafia_players (organization_id, game_id, id) ON DELETE CASCADE,
    CHECK (phase = 'doctor' OR target_id IS DISTINCT FROM voter_id)
);

CREATE INDEX mafia_votes_target ON activity.mafia_votes (organization_id, game_id, target_id);

CREATE TABLE activity.mafia_commands (
    organization_id uuid NOT NULL,
    game_id uuid NOT NULL,
    person_id uuid NOT NULL,
    command_id uuid NOT NULL,
    request_hash char(64) NOT NULL,
    PRIMARY KEY (organization_id, game_id, person_id, command_id),
    FOREIGN KEY (organization_id, game_id)
        REFERENCES activity.mafia_games (organization_id, id) ON DELETE CASCADE
);

CREATE INDEX mafia_commands_person ON activity.mafia_commands (person_id);

CREATE TABLE activity.privacy_receipts (
    item_id uuid PRIMARY KEY,
    result varchar(30) NOT NULL CHECK (result = 'deleted'),
    created_at timestamptz NOT NULL DEFAULT clock_timestamp()
);

DO $$
BEGIN
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_runtime') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON activity.mafia_games, activity.mafia_players,
            activity.mafia_votes, activity.mafia_commands TO platform_core_runtime;
        GRANT SELECT, INSERT ON activity.privacy_receipts TO platform_core_runtime;
    END IF;
    IF EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'platform_core_maintenance') THEN
        GRANT SELECT, INSERT, UPDATE, DELETE ON activity.mafia_games, activity.mafia_players,
            activity.mafia_votes, activity.mafia_commands TO platform_core_maintenance;
        GRANT SELECT, INSERT ON activity.privacy_receipts TO platform_core_maintenance;
    END IF;
END $$;
