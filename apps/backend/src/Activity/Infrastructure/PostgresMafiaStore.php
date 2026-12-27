<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\Mafia\MafiaGame;
use App\Core\Time\Application\DateTimeFormatter;
use App\Shared\Application\HttpError;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * All mutable game state is serialized by the game row. Seat and vote IDs
 * are always scoped by both organization and game, including foreign keys.
 *
 * @psalm-import-type Creation from \App\Activity\Application\Mafia\MafiaInput
 * @psalm-import-type Player from MafiaGame
 * @psalm-import-type Votes from MafiaGame
 * @psalm-type GameRow = array{id:string,host_person_id:string,host_account_id:string,title:string,mode:string,phase:string,step:int,revision:int,round:int,deadline:?string,winner:?string,eliminated_id:?string,new_game_id:?string,created_at:string,mafia_count:int,doctor:int,detective:int,night_seconds:int,discussion_seconds:int,vote_seconds:int,live:int}
 */
final readonly class PostgresMafiaStore
{
    public function __construct(private ConnectionInterface $db) {}

    public function now(): DateTimeImmutable
    {
        return new DateTimeImmutable((string) $this->db->createCommand('SELECT clock_timestamp()::text')->queryScalar());
    }

    /**
     * @param Creation $input
     * @return array{id:string,created:bool}
     */
    public function create(string $org, string $person, string $account, string $activation, array $input, ?string $previousGame = null): array
    {
        $settings = $input['settings'];
        $hash = hash('sha256', json_encode([$previousGame, $input], JSON_THROW_ON_ERROR));
        $id = $this->db->createCommand(<<<'SQL'
            INSERT INTO activity.mafia_games (
                organization_id, host_person_id, host_account_id, activation, create_command_id, create_hash,
                title, mode, mafia_count, doctor, detective, night_seconds, discussion_seconds, vote_seconds
            ) VALUES (
                CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), CAST(:activation AS timestamptz),
                CAST(:command AS uuid), :hash, :title, :mode, :mafia, :doctor, :detective, :night, :discussion, :vote
            ) ON CONFLICT (organization_id, host_person_id, create_command_id) DO NOTHING
            RETURNING id::text
            SQL, [
            ':org' => $org, ':person' => $person, ':account' => $account, ':activation' => $activation,
            ':command' => $input['commandId'], ':hash' => $hash, ':title' => $input['title'], ':mode' => $input['mode'],
            ':mafia' => $settings['mafiaCount'], ':doctor' => (int) $settings['doctor'], ':detective' => (int) $settings['detective'],
            ':night' => $settings['nightSeconds'], ':discussion' => $settings['discussionSeconds'], ':vote' => $settings['voteSeconds'],
        ])->queryScalar();
        if (!is_string($id)) {
            /** @var array{id:string,create_hash:string,host_account_id:string}|null $previous */
            $previous = $this->db->createCommand(<<<'SQL'
                SELECT id::text, create_hash, host_account_id::text FROM activity.mafia_games
                WHERE organization_id = CAST(:org AS uuid) AND host_person_id = CAST(:person AS uuid)
                  AND create_command_id = CAST(:command AS uuid)
                SQL, [':org' => $org, ':person' => $person, ':command' => $input['commandId']])->queryOne();
            if ($previous === null || $previous['host_account_id'] !== $account || $previous['create_hash'] !== $hash) {
                throw new HttpError(409, 'command_conflict');
            }
            return ['id' => $previous['id'], 'created' => false];
        }
        foreach ($input['names'] as $name) {
            $this->seat($org, $id, null, null, $name);
        }
        return ['id' => $id, 'created' => true];
    }

    public function seat(string $org, string $gameId, ?string $person, ?string $account, ?string $name = null): void
    {
        $this->db->createCommand(<<<'SQL'
            INSERT INTO activity.mafia_players (organization_id, game_id, seat, person_id, account_id, name, ready)
            SELECT CAST(:org AS uuid), CAST(:game AS uuid), min(n), CAST(:person AS uuid), CAST(:account AS uuid), :name, :ready
            FROM generate_series(1, 25) n
            WHERE NOT EXISTS (
                SELECT 1 FROM activity.mafia_players p
                WHERE p.organization_id = CAST(:org AS uuid) AND p.game_id = CAST(:game AS uuid) AND p.seat = n
            )
            SQL, [
            ':org' => $org, ':game' => $gameId, ':person' => $person, ':account' => $account,
            ':name' => $name, ':ready' => (int) ($name !== null),
        ])->execute();
    }

    public function lock(string $org, string $id, string $activation): MafiaGame
    {
        /** @var GameRow|null $row */
        $row = $this->db->createCommand(<<<'SQL'
            SELECT id::text, host_person_id::text, host_account_id::text, title, mode, phase,
                   step, revision, round, deadline::text, winner, eliminated_id::text, new_game_id::text, created_at::text,
                   mafia_count, doctor::int, detective::int, night_seconds, discussion_seconds, vote_seconds,
                   (activation = CAST(:activation AS timestamptz))::int AS live
            FROM activity.mafia_games
            WHERE organization_id = CAST(:org AS uuid) AND id = CAST(:game AS uuid)
              AND (phase = 'finished' OR activation = CAST(:activation AS timestamptz))
            FOR UPDATE
            SQL, [':org' => $org, ':game' => $id, ':activation' => $activation])->queryOne();
        if ($row === null) {
            throw new HttpError(404, 'not_found');
        }
        $params = [':org' => $org, ':game' => $id];
        /** @var list<array{id:string,person_id:?string,account_id:?string,name:?string,role:?string,ready:int,alive:int,withdrawn:int}> $seats */
        $seats = $this->db->createCommand(<<<'SQL'
            SELECT id::text, person_id::text, account_id::text, name, role, ready::int, alive::int, withdrawn::int
            FROM activity.mafia_players
            WHERE organization_id = CAST(:org AS uuid) AND game_id = CAST(:game AS uuid)
            ORDER BY seat
            SQL, $params)->queryAll();
        $players = [];
        foreach ($seats as $seat) {
            $players[$seat['id']] = [
                'id' => $seat['id'], 'personId' => $seat['person_id'], 'accountId' => $seat['account_id'],
                'name' => $seat['name'], 'role' => $seat['role'],
                'ready' => (bool) $seat['ready'], 'alive' => (bool) $seat['alive'], 'withdrawn' => (bool) $seat['withdrawn'],
            ];
        }
        $votes = [];
        if ($row['round'] > 0) {
            /** @var list<array{round:int,phase:string,voter_id:string,target_id:?string}> $ballots */
            $ballots = $this->db->createCommand(<<<'SQL'
                SELECT round, phase, voter_id::text, target_id::text FROM activity.mafia_votes
                WHERE organization_id = CAST(:org AS uuid) AND game_id = CAST(:game AS uuid)
                  AND (round = :round OR phase = 'detective')
                ORDER BY round, phase, voter_id
                SQL, [...$params, ':round' => $row['round']])->queryAll();
            foreach ($ballots as $vote) {
                $votes[$vote['round']][$vote['phase']][$vote['voter_id']] = $vote['target_id'];
            }
        }
        return new MafiaGame(
            $id,
            $org,
            $row['host_person_id'],
            $row['host_account_id'],
            $row['mode'],
            $row['title'],
            MafiaGame::iso(new DateTimeImmutable($row['created_at'])),
            [
                'mafiaCount' => $row['mafia_count'], 'doctor' => (bool) $row['doctor'], 'detective' => (bool) $row['detective'],
                'nightSeconds' => $row['night_seconds'], 'discussionSeconds' => $row['discussion_seconds'],
                'voteSeconds' => $row['vote_seconds'],
            ],
            $row['phase'],
            $row['step'],
            $row['revision'],
            $row['round'],
            $row['deadline'] === null ? null : new DateTimeImmutable($row['deadline']),
            $row['winner'],
            $row['eliminated_id'],
            $row['new_game_id'],
            $players,
            $votes,
            (bool) $row['live'],
        );
    }

    /** Persist only changed seats and ballots, then advance the public revision once. */
    public function save(MafiaGame $game, MafiaGame $before): void
    {
        $params = [':org' => $game->organizationId, ':game' => $game->id];
        foreach ($before->players as $id => $old) {
            $player = $game->players[$id] ?? null;
            if ($player === $old) {
                continue;
            }
            if ($player === null) {
                $this->db->createCommand(<<<'SQL'
                    DELETE FROM activity.mafia_players
                    WHERE organization_id = CAST(:org AS uuid) AND game_id = CAST(:game AS uuid) AND id = CAST(:id AS uuid)
                    SQL, [...$params, ':id' => $id])->execute();
                continue;
            }
            $this->db->createCommand(<<<'SQL'
                UPDATE activity.mafia_players SET role = :role, alive = :alive, ready = :ready, withdrawn = :withdrawn
                WHERE organization_id = CAST(:org AS uuid) AND game_id = CAST(:game AS uuid) AND id = CAST(:id AS uuid)
                SQL, [
                ...$params, ':id' => $id, ':role' => $player['role'], ':ready' => (int) $player['ready'],
                ':alive' => (int) $player['alive'], ':withdrawn' => (int) $player['withdrawn'],
            ])->execute();
        }
        if ($game->votes !== $before->votes) {
            foreach ($game->votes[$game->round][$game->phase] as $voter => $target) {
                $old = $before->votes[$game->round][$game->phase] ?? [];
                if (array_key_exists($voter, $old) && $old[$voter] === $target) {
                    continue;
                }
                $this->db->createCommand(<<<'SQL'
                    INSERT INTO activity.mafia_votes (organization_id, game_id, round, phase, voter_id, target_id)
                    VALUES (CAST(:org AS uuid), CAST(:game AS uuid), :round, :phase, CAST(:voter AS uuid), CAST(:target AS uuid))
                    ON CONFLICT (organization_id, game_id, round, phase, voter_id) DO UPDATE SET target_id = EXCLUDED.target_id
                    SQL, [
                    ...$params, ':round' => $game->round, ':phase' => $game->phase, ':voter' => $voter, ':target' => $target,
                ])->execute();
            }
        }
        $this->db->createCommand(<<<'SQL'
            UPDATE activity.mafia_games
            SET phase = :phase, step = :step, revision = revision + 1, round = :round, mafia_count = :mafia,
                deadline = CAST(:deadline AS timestamptz), winner = :winner, eliminated_id = CAST(:eliminated AS uuid),
                new_game_id = CAST(:next AS uuid)
            WHERE organization_id = CAST(:org AS uuid) AND id = CAST(:game AS uuid)
            SQL, [
            ...$params, ':phase' => $game->phase, ':step' => $game->step, ':round' => $game->round,
            ':mafia' => $game->settings['mafiaCount'],
            ':deadline' => $game->deadline === null ? null : DateTimeFormatter::rfc3339WithMicroseconds($game->deadline),
            ':winner' => $game->winner, ':eliminated' => $game->eliminatedId, ':next' => $game->newGameId,
        ])->execute();
        ++$game->revision;
    }

    public function commandHash(MafiaGame $game, string $person, string $commandId): ?string
    {
        $value = $this->db->createCommand(<<<'SQL'
            SELECT request_hash FROM activity.mafia_commands
            WHERE organization_id = CAST(:org AS uuid) AND game_id = CAST(:game AS uuid)
              AND person_id = CAST(:person AS uuid) AND command_id = CAST(:command AS uuid)
            SQL, [
            ':org' => $game->organizationId, ':game' => $game->id, ':person' => $person, ':command' => $commandId,
        ])->queryScalar();
        return is_string($value) ? $value : null;
    }

    public function recordCommand(MafiaGame $game, string $person, string $commandId, string $hash): void
    {
        $this->db->createCommand(<<<'SQL'
            INSERT INTO activity.mafia_commands (organization_id, game_id, person_id, command_id, request_hash)
            VALUES (CAST(:org AS uuid), CAST(:game AS uuid), CAST(:person AS uuid), CAST(:command AS uuid), :hash)
            SQL, [
            ':org' => $game->organizationId, ':game' => $game->id, ':person' => $person,
            ':command' => $commandId, ':hash' => $hash,
        ])->execute();
    }

    /** @return list<array{organization_id:string,id:string,step:int}> */
    public function due(int $limit): array
    {
        /** @var list<array{organization_id:string,id:string,step:int}> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT organization_id::text, id::text, step FROM activity.mafia_games
            WHERE deadline <= clock_timestamp() ORDER BY deadline, id LIMIT :limit
            SQL, [':limit' => $limit])->queryAll();
        return $rows;
    }

    /**
     * Called under the organization plugin's exclusive lock.
     * @return list<array{id:string,revision:int}>
     */
    public function cancelOrganization(string $org): array
    {
        /** @var list<array{id:string,revision:int}> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            UPDATE activity.mafia_games
            SET phase = 'finished', step = step + 1, revision = revision + 1, winner = 'cancelled', deadline = NULL
            WHERE organization_id = CAST(:org AS uuid) AND phase <> 'finished'
            RETURNING id::text, revision
            SQL, [':org' => $org])->queryAll();
        return $rows;
    }

    /**
     * The erasure handler owns this transaction. Remove hosted rooms, then
     * delete just the subject's seats and ballots from the surviving rooms.
     * A running game cannot continue with a removed secret role.
     * @return list<array{organization_id:string,id:string,revision:int}>
     */
    public function eraseParticipant(string $person): array
    {
        $params = [':person' => $person];
        $this->db->createCommand(<<<'SQL'
            DELETE FROM activity.mafia_games WHERE host_person_id = CAST(:person AS uuid)
            SQL, $params)->execute();
        /** @var list<array{organization_id:string,id:string,revision:int}> $changed */
        $changed = $this->db->createCommand(<<<'SQL'
            UPDATE activity.mafia_games g SET
                phase = CASE WHEN phase IN ('lobby', 'finished') THEN phase ELSE 'finished' END,
                winner = CASE WHEN phase IN ('lobby', 'finished') THEN winner ELSE 'cancelled' END,
                step = CASE WHEN phase IN ('lobby', 'finished') THEN step ELSE step + 1 END,
                deadline = NULL, revision = revision + 1
            WHERE EXISTS (
                SELECT 1 FROM activity.mafia_players p
                WHERE p.organization_id = g.organization_id AND p.game_id = g.id AND p.person_id = CAST(:person AS uuid)
            )
            RETURNING organization_id::text, id::text, revision
            SQL, $params)->queryAll();
        $this->db->createCommand(
            'DELETE FROM activity.mafia_players WHERE person_id = CAST(:person AS uuid)',
            $params,
        )->execute();
        $this->db->createCommand(
            'DELETE FROM activity.mafia_commands WHERE person_id = CAST(:person AS uuid)',
            $params,
        )->execute();
        return $changed;
    }

    /**
     * The channel requires a current seat even in the lobby. A room search
     * can expose only the summary of an available online lobby.
     */
    public function subscribed(string $org, string $game, string $activation, string $person, string $account, bool $canCreate): bool
    {
        $result = $this->db->createCommand(<<<'SQL'
            SELECT 1 FROM activity.mafia_games g
            WHERE g.organization_id = CAST(:org AS uuid) AND g.id = CAST(:game AS uuid)
              AND g.activation = CAST(:activation AS timestamptz)
              AND ((:create = 1 AND g.host_person_id = CAST(:person AS uuid) AND g.host_account_id = CAST(:account AS uuid))
                OR EXISTS (
                    SELECT 1 FROM activity.mafia_players p
                    WHERE p.organization_id = g.organization_id AND p.game_id = g.id AND NOT p.withdrawn
                      AND p.person_id = CAST(:person AS uuid) AND p.account_id = CAST(:account AS uuid)
                ))
            SQL, [
            ':org' => $org, ':game' => $game, ':activation' => $activation, ':person' => $person,
            ':account' => $account, ':create' => (int) $canCreate,
        ])->queryScalar();
        return $result !== false;
    }

    /**
     * @return list<array{id:string,title:string,mode:string,phase:string,round:int,step:int,player_count:int,host_person_id:string,host_account_id:string,is_host:int,joined:int,created_at:string,winner:?string}>
     */
    public function summaries(
        string $org,
        string $activation,
        string $person,
        string $account,
        bool $canCreate,
        bool $online,
        int $offset,
    ): array {
        /** @var list<array{id:string,title:string,mode:string,phase:string,round:int,step:int,player_count:int,host_person_id:string,host_account_id:string,is_host:int,joined:int,created_at:string,winner:?string}> $rows */
        $rows = $this->db->createCommand(<<<'SQL'
            SELECT g.id::text, g.title, g.mode, g.phase, g.round, g.step, g.created_at::text, g.winner,
                   g.host_person_id::text, g.host_account_id::text, seats.player_count, seats.joined,
                   (g.host_person_id = CAST(:person AS uuid) AND g.host_account_id = CAST(:account AS uuid))::int AS is_host
            FROM activity.mafia_games g
            CROSS JOIN LATERAL (
                SELECT count(*)::int AS player_count, count(*) FILTER (
                    WHERE p.person_id = CAST(:person AS uuid) AND p.account_id = CAST(:account AS uuid)
                )::int AS joined
                FROM activity.mafia_players p
                WHERE p.organization_id = g.organization_id AND p.game_id = g.id AND NOT p.withdrawn
            ) AS seats
            WHERE g.organization_id = CAST(:org AS uuid)
              AND (g.phase = 'finished' OR g.activation = CAST(:activation AS timestamptz))
              AND (g.mode = 'table' OR :online = 1)
              AND ((:create = 1 AND g.host_person_id = CAST(:person AS uuid) AND g.host_account_id = CAST(:account AS uuid))
                OR seats.joined > 0
                OR (g.mode = 'online' AND g.phase = 'lobby' AND seats.player_count < 25 AND g.host_person_id <> CAST(:person AS uuid)))
            ORDER BY g.created_at DESC, g.id DESC OFFSET :offset LIMIT 100
            SQL, [
            ':org' => $org, ':activation' => $activation, ':person' => $person, ':account' => $account,
            ':create' => (int) $canCreate, ':online' => (int) $online, ':offset' => $offset,
        ])->queryAll();
        return $rows;
    }
}
