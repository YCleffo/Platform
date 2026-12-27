<?php

declare(strict_types=1);

namespace App\Activity\Application\Mafia;

use App\Activity\Infrastructure\PostgresMafiaStore;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use DateTimeImmutable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Lock the module switch before the game, everywhere. The outbox entry and
 * the command receipt commit with the row changes, including timed steps.
 *
 * @psalm-import-type Actor from MafiaAccess
 * @psalm-import-type Command from MafiaInput
 */
final readonly class MafiaService
{
    public function __construct(
        private ConnectionInterface $db,
        private MafiaAccess $access,
        private PostgresMafiaStore $store,
        private RealtimeService $realtime,
    ) {}

    /** @return array{items:list<array<string,mixed>>,canCreate:bool,nextOffset:?int} */
    public function games(AuthenticatedIdentity $identity, string $organization, int $offset = 0): array
    {
        $org = MafiaInput::uuid($organization);
        if ($offset < 0 || $offset > 1000000) {
            throw new HttpError(422, 'invalid_input');
        }
        return $this->db->transaction(function () use ($identity, $org, $offset): array {
            $generation = $this->access->lockPlugin($org);
            return $this->summaries($org, $generation, $this->access->actor($identity, $org), $offset);
        });
    }

    /**
     * @param Actor $actor
     * @return array{items:list<array<string,mixed>>,canCreate:bool,nextOffset:?int}
     */
    private function summaries(string $org, string $generation, array $actor, int $offset): array
    {
        $items = [];
        $skip = $offset;
        $cursor = 0;
        do {
            $rows = $this->store->summaries(
                $org,
                $generation,
                $actor['person'],
                $actor['account'],
                $actor['canCreate'],
                $actor['online'],
                $cursor,
            );
            $cursor += count($rows);
            $lobbyHosts = [];
            foreach ($rows as $row) {
                if ($row['phase'] === 'lobby' && !$row['is_host'] && !$row['joined']) {
                    $lobbyHosts[] = $row['host_person_id'];
                }
            }
            $hosts = $this->access->hosts($org, true, $lobbyHosts);
            foreach ($rows as $row) {
                if (!$row['is_host'] && !$row['joined']
                    && !in_array($row['host_account_id'], $hosts[$row['host_person_id']]['accountIds'] ?? [], true)) {
                    continue;
                }
                if ($skip > 0) {
                    --$skip;
                    continue;
                }
                if (count($items) === 50) {
                    return ['items' => $items, 'canCreate' => $actor['canCreate'], 'nextOffset' => $offset + 50];
                }
                $items[] = [
                    'id' => $row['id'], 'title' => $row['title'], 'mode' => $row['mode'], 'phase' => $row['phase'],
                    'round' => $row['round'], 'step' => $row['step'], 'playerCount' => $row['player_count'],
                    'isHost' => (bool) $row['is_host'], 'joined' => (bool) $row['joined'],
                    'createdAt' => MafiaGame::iso(new DateTimeImmutable($row['created_at'])), 'winner' => $row['winner'],
                ];
            }
        } while (count($rows) === 100);
        return ['items' => $items, 'canCreate' => $actor['canCreate'], 'nextOffset' => null];
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function create(AuthenticatedIdentity $identity, string $organization, array $input): array
    {
        $org = MafiaInput::uuid($organization);
        $creation = MafiaInput::creation($input);
        return $this->db->transaction(function () use ($identity, $org, $creation): array {
            $generation = $this->access->lockPlugin($org);
            $actor = $this->access->actor($identity, $org);
            if (!$actor['canCreate'] || ($creation['mode'] === 'online' && !$actor['online'])) {
                throw new HttpError(403, 'access_denied');
            }
            $result = $this->store->create($org, $actor['person'], $actor['account'], $generation, $creation);
            $game = $this->store->lock($org, $result['id'], $generation);
            if ($result['created']) {
                $this->publish($org, $game->id, $game->revision);
                $this->lobbiesChanged($game);
            }
            return $this->snapshot($game, $actor);
        });
    }

    /** @return array<string,mixed> */
    public function get(AuthenticatedIdentity $identity, string $organization, string $id): array
    {
        $org = MafiaInput::uuid($organization);
        $id = MafiaInput::uuid($id);
        return $this->db->transaction(function () use ($identity, $org, $id): array {
            $generation = $this->access->lockPlugin($org);
            $actor = $this->access->actor($identity, $org);
            $game = $this->store->lock($org, $id, $generation);
            [$host, $me, $names] = $this->viewer($game, $actor);
            $now = $this->store->now();
            $this->settle($game, $names, $now);
            return $game->snapshot($host, $me, $names, $now);
        });
    }

    /**
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function command(AuthenticatedIdentity $identity, string $organization, string $id, array $input): array
    {
        $org = MafiaInput::uuid($organization);
        $id = MafiaInput::uuid($id);
        $command = MafiaInput::command($input);
        $hash = hash('sha256', json_encode($command, JSON_THROW_ON_ERROR));
        $result = $this->db->transaction(function () use ($identity, $org, $id, $command, $hash): ?array {
            $generation = $this->access->lockPlugin($org);
            $actor = $this->access->actor($identity, $org);
            $game = $this->store->lock($org, $id, $generation);
            $type = $command['type'];
            $receipt = $this->store->commandHash($game, $actor['person'], $command['commandId']);
            if ($receipt !== null) {
                if ($receipt !== $hash) {
                    throw new HttpError(409, 'command_conflict');
                }
                if ($type === 'leave') {
                    return ['left' => true];
                }
                $this->viewer($game, $actor);
                if ($type === 'rematch' && $game->newGameId !== null) {
                    $game = $this->store->lock($org, $game->newGameId, $generation);
                }
                return $this->snapshot($game, $actor);
            }
            [$host, $me, $names] = $this->viewer($game, $actor, $type === 'join');
            $now = $this->store->now();
            $this->settle($game, $names, $now);
            if ($game->step !== $command['step']) {
                // Commit any due phase change, but never apply the stale command.
                return null;
            }
            if ($type === 'join' && count($game->players) >= 25) {
                throw new HttpError(409, 'game_full');
            }
            if (!$host && in_array($type, ['start', 'advance', 'finish', 'rematch'], true)) {
                throw new HttpError(403, 'access_denied');
            }
            if ($type === 'vote' && (($host && $game->mode === 'online') || (!$host && $command['voterId'] !== null))) {
                throw new HttpError(403, 'access_denied');
            }
            if (!in_array($type, $game->actions($host, $me), true)) {
                throw new HttpError(409, 'action_unavailable');
            }
            $before = clone $game;
            $next = $this->apply($game, $actor, $me, $command, $generation, $names, $now);
            $this->store->recordCommand($game, $actor['person'], $command['commandId'], $hash);
            $this->store->save($game, $before);
            $this->publish($org, $game->id, $game->revision, $type === 'vote' ? [$game->hostPersonId, $actor['person']] : null);
            if (($before->phase === 'lobby' && $type !== 'ready') || $type === 'rematch') {
                $this->lobbiesChanged($game);
            }
            if ($type === 'leave') {
                return ['left' => true];
            }
            if ($type === 'join') {
                $game = $this->store->lock($org, $id, $generation);
            }
            return $this->snapshot($next ?? $game, $actor);
        });
        return $result ?? throw new HttpError(409, 'game_step_conflict');
    }

    /**
     * @param Actor $actor
     * @param Command $command
     * @param array<string,string> $names
     */
    private function apply(
        MafiaGame $game,
        array $actor,
        ?string $me,
        array $command,
        string $generation,
        array $names,
        DateTimeImmutable $now,
    ): ?MafiaGame {
        switch ($command['type']) {
            case 'join':
                $this->store->seat($game->organizationId, $game->id, $actor['person'], $actor['account']);
                break;
            case 'leave':
            case 'ready':
                if ($me === null) {
                    throw new HttpError(403, 'access_denied');
                }
                if ($command['type'] === 'leave') {
                    unset($game->players[$me]);
                } else {
                    $game->players[$me]['ready'] = $command['ready'] === true;
                }
                break;
            case 'start':
                $game->start($now);
                break;
            case 'advance':
                $game->advance($now);
                break;
            case 'vote':
                $voter = $game->mode === 'table' ? $command['voterId'] : $me;
                if ($voter === null || ($game->mode === 'online' && $command['voterId'] !== null)) {
                    throw new HttpError(422, 'invalid_input');
                }
                $game->vote($voter, $command['targetId']);
                break;
            case 'finish':
                $game->finish();
                break;
            case 'rematch':
                return $this->rematch($game, $command['commandId'], $generation, $names);
        }
        return null;
    }

    /** @param array<string,string> $names */
    private function rematch(MafiaGame $game, string $commandId, string $generation, array $names): MafiaGame
    {
        $tableNames = [];
        foreach ($game->players as $player) {
            if ($player['name'] !== null) {
                $tableNames[] = $player['name'];
            }
        }
        $result = $this->store->create(
            $game->organizationId,
            $game->hostPersonId,
            $game->hostAccountId,
            $generation,
            [
                'commandId' => $commandId, 'mode' => $game->mode, 'title' => $game->title,
                'names' => $tableNames, 'settings' => $game->settings,
            ],
            $game->id,
        );
        $game->newGameId = $result['id'];
        foreach ($game->players as $player) {
            if ($player['personId'] !== null && isset($names[$player['personId']]) && !$player['withdrawn']) {
                $this->store->seat($game->organizationId, $result['id'], $player['personId'], $player['accountId']);
            }
        }
        $this->publish($game->organizationId, $result['id'], 1);
        return $this->store->lock($game->organizationId, $result['id'], $generation);
    }

    /**
     * @param Actor $actor
     * @return array{bool,?string,array<string,string>}
     */
    private function viewer(MafiaGame $game, array $actor, bool $joining = false): array
    {
        if ($game->mode === 'online' && !$actor['online']) {
            throw new HttpError(403, 'access_denied');
        }
        $host = $game->hostPersonId === $actor['person'] && $game->hostAccountId === $actor['account'];
        if ($host && !$actor['canCreate']) {
            throw new HttpError(403, 'access_denied');
        }
        $me = $game->playerId($actor['person'], $actor['account']);
        if ($joining && $me === null && in_array($actor['person'], array_column($game->players, 'personId'), true)) {
            throw new HttpError(403, 'access_denied');
        }
        if (!$host && $me === null && (!$joining || $game->phase !== 'lobby' || $game->mode !== 'online'
            || $game->hostPersonId === $actor['person'])) {
            throw new HttpError(404, 'not_found');
        }
        // Check the current grant again after waiting for the game row. A
        // player can lose membership or a role while another command commits.
        $names = $this->access->names($game);
        if (($host || $me !== null) && !isset($names[$actor['person']])) {
            throw new HttpError(403, 'access_denied');
        }
        return [$host, $me, $names];
    }

    /**
     * @param Actor $actor
     * @return array<string,mixed>
     */
    private function snapshot(MafiaGame $game, array $actor): array
    {
        [$host, $me, $names] = $this->viewer($game, $actor);
        return $game->snapshot($host, $me, $names, $this->store->now());
    }

    /**
     * Account or membership revocation invalidates the relevant seat before
     * any result is resolved. A clock tick belongs to the step it observed.
     * @param array<string,string> $names
     */
    private function settle(MafiaGame $game, array $names, DateTimeImmutable $now): bool
    {
        $before = clone $game;
        $game->reconcile($names, $now);
        if ($game->deadline !== null && $game->deadline <= $now) {
            $game->advance($now);
        }
        if ($game == $before) {
            return false;
        }
        $this->store->save($game, $before);
        $this->publish($game->organizationId, $game->id, $game->revision);
        if ($before->phase === 'lobby') {
            $this->lobbiesChanged($game);
        }
        return true;
    }

    public function processDue(int $limit): int
    {
        $count = 0;
        foreach ($this->store->due(max(1, min(100, $limit))) as $candidate) {
            $org = $candidate['organization_id'];
            try {
                $advanced = $this->db->transaction(function () use ($org, $candidate): bool {
                    $generation = $this->access->lockPlugin($org);
                    $game = $this->store->lock($org, $candidate['id'], $generation);
                    return $game->step === $candidate['step']
                        && $this->settle($game, $this->access->names($game), $this->store->now());
                });
                $count += (int) $advanced;
            } catch (HttpError $e) {
                if ($e->status !== 404) {
                    throw $e;
                }
                // The organization may have disabled the plugin after the due scan.
            }
        }
        return $count;
    }

    /** The caller holds the exclusive switch lock and owns the transaction. */
    public function cancelOrganization(string $organizationId): void
    {
        foreach ($this->store->cancelOrganization($organizationId) as $game) {
            $this->publish($organizationId, $game['id'], $game['revision']);
        }
    }

    /** Called only by the authorized privacy handler under its item lock. */
    public function eraseParticipant(string $person): void
    {
        foreach ($this->store->eraseParticipant($person) as $game) {
            $this->publish($game['organization_id'], $game['id'], $game['revision']);
        }
    }

    /** A public lobby change invalidates the list without exposing the game or its players. */
    private function lobbiesChanged(MafiaGame $game): void
    {
        if ($game->mode === 'online') {
            $this->realtime->publish(
                organizationId: $game->organizationId,
                channel: 'org:' . $game->organizationId,
                eventType: 'activity.mafia.lobbies.changed',
                payload: [],
                aggregateType: 'activity_module',
                aggregateId: MafiaAccess::CODE,
            );
        }
    }

    /** @param list<string>|null $targets */
    private function publish(string $org, string $gameId, int $revision, ?array $targets = null): void
    {
        $this->realtime->publish(
            organizationId: $org,
            channel: 'game:' . $gameId,
            eventType: 'game.updated',
            payload: ['gameId' => $gameId, 'revision' => $revision],
            targetPersonIds: $targets === null ? null : array_values(array_unique($targets)),
            aggregateType: 'game',
            aggregateId: $gameId,
        );
    }
}
