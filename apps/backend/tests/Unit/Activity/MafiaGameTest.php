<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity;

use App\Activity\Application\Mafia\MafiaGame;
use App\Activity\Application\Mafia\MafiaInput;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;

final class MafiaGameTest extends TestCase
{
    private const NEW_GAME = [
        'commandId' => '01950000-0000-7000-8000-000000000001',
        'title' => 'Night',
        'mode' => 'table',
        'names' => ['One', 'Two', 'Three', 'Four'],
    ];

    public function testSettingsAreBoundedAndDisallowDuplicatePlayers(): void
    {
        $input = MafiaInput::creation(self::NEW_GAME);
        self::assertSame(1, $input['settings']['mafiaCount']);
        self::assertSame(1, MafiaGame::mafiaCount(10));
        self::assertSame(2, MafiaGame::mafiaCount(11));
        self::assertSame(5, MafiaGame::mafiaCount(25));
        foreach ([
            ['names' => ['One', ' TWO ', 'two', 'Four']],
            ['mafiaCount' => 2],
            ['doctor' => 'false'],
            ['nightSeconds' => 10],
            ['names' => ['One', 'Two', 'Three']],
        ] as $invalid) {
            $this->rejects('invalid_input', fn() => MafiaInput::creation([...self::NEW_GAME, ...$invalid]));
        }
        $online = ['commandId' => self::NEW_GAME['commandId'], 'title' => 'Night', 'mode' => 'online'];
        $this->rejects('invalid_input', fn() => MafiaInput::creation([...$online, 'voteSeconds' => 9]));
        $this->rejects('invalid_input', fn() => MafiaInput::creation([...$online, 'doctor' => false]));
        $vote = ['type' => 'vote', 'commandId' => $online['commandId'], 'step' => 2];
        $this->rejects('invalid_input', fn() => MafiaInput::command($vote));
        $this->rejects('invalid_input', fn() => MafiaInput::command([...$vote, 'targetId' => null, 'personId' => 'spoofed']));
        self::assertNull(MafiaInput::command([...$vote, 'targetId' => null])['targetId']);
    }

    public function testNightProtectionPrivateChecksAndDayTie(): void
    {
        $now = new DateTimeImmutable('2026-01-05T19:00:00Z');
        $game = $this->round('online');
        $names = array_combine(['h', 'a', 'b', 'c', 'd', 'e', 'f'], ['Host', 'One', 'Two', 'Three', 'Four', 'Five', 'Six']);
        $game->vote('a', 'b');
        $this->rejects('access_denied', fn() => $game->vote('b', 'a'));
        $this->rejects('invalid_target', fn() => $game->vote('a', 'a'));
        $this->rejects('invalid_target', fn() => $game->vote('a', 'foreign'));
        $snapshot = $game->snapshot(false, 'd', $names, $now);
        self::assertSame([null, null, null, 'citizen', null, null], array_column($snapshot['players'], 'role'));
        self::assertSame([], $snapshot['votes']);
        self::assertSame([], $snapshot['actions']);
        self::assertSame([['voterId' => 'a', 'targetId' => 'b']], $game->snapshot(true, null, $names, $now)['votes']);
        $game->advance($now);
        self::assertSame('doctor', $game->phase);
        $game->vote('b', 'b');
        $game->advance($now);
        $game->vote('c', 'a');
        self::assertSame([], $game->snapshot(false, 'c', $names, $now)['checks']);
        $game->advance($now);
        self::assertSame('dawn', $game->phase);
        self::assertNull($game->eliminatedId);
        self::assertSame([['round' => 1, 'playerId' => 'a', 'mafia' => true]], $game->snapshot(false, 'c', $names, $now)['checks']);
        self::assertSame([], $game->snapshot(false, 'd', $names, $now)['checks']);
        self::assertSame('2026-01-05T19:00:08.000Z', $game->snapshot(false, 'd', $names, $now)['deadline']);
        $game->advance($now);
        $game->advance($now);
        $game->vote('a', 'b');
        $game->vote('b', 'a');
        $game->advance($now);
        self::assertSame('result', $game->phase);
        self::assertNull($game->eliminatedId);
        $game->advance($now);
        self::assertSame(2, $game->round);
        self::assertSame('mafia', $game->phase);
    }

    public function testTableSkipsRolesRejectsDeadVotersAndEndsAtParity(): void
    {
        $game = $this->round('table');
        $now = new DateTimeImmutable('2026-01-05T19:00:00Z');
        $game->vote('a', 'd');
        $game->advance($now);
        self::assertSame('dawn', $game->phase);
        self::assertNull($game->deadline);
        self::assertSame('d', $game->eliminatedId);
        $game->advance($now);
        $game->advance($now);
        $this->rejects('access_denied', fn() => $game->vote('d', 'a'));
        $this->rejects('invalid_target', fn() => $game->vote('a', 'd'));
        $game->vote('a', 'b');
        $game->advance($now);
        self::assertSame('finished', $game->phase);
        self::assertSame('mafia', $game->winner);
        self::assertSame(['rematch'], $game->actions(true, null));
    }

    public function testWithdrawingPlayerAndHostEndsAccessWithoutRevealingLiveRoles(): void
    {
        $now = new DateTimeImmutable('2026-01-05T19:00:00Z');
        $game = $this->round('online');
        $game->vote('a', 'd');
        $names = ['h' => 'Host', 'a' => 'One', 'b' => 'Two', 'c' => 'Three', 'e' => 'Five', 'f' => 'Six'];
        $game->reconcile($names, $now);
        self::assertNull($game->playerId('d', 'd-account'));
        self::assertSame([], $game->snapshot(true, null, $names, $now)['votes']);
        $game->advance($now);
        $game->advance($now);
        $game->advance($now);
        self::assertNull($game->eliminatedId);
        unset($names['h']);
        $game->reconcile($names, $now);
        self::assertSame('cancelled', $game->winner);
        self::assertSame([null, null, null, 'citizen', null], array_column($game->snapshot(false, 'e', $names, $now)['players'], 'role'));
        self::assertSame([], $game->actions(false, 'e'));
    }

    public function testRealtimeEnvelopeConcealsTheTargetAndActor(): void
    {
        $event = RealtimeService::clientEvent([
            'eventType' => 'game.updated', 'targetPersonIds' => ['private'], 'actorPersonId' => 'private',
            'actorAccountId' => 'private', 'payload' => ['gameId' => 'id', 'revision' => 2],
        ]);
        self::assertNull($event['targetPersonIds']);
        self::assertNull($event['actorPersonId']);
        self::assertNull($event['actorAccountId']);
        self::assertSame(['gameId' => 'id', 'revision' => 2], $event['payload']);
    }

    private function round(string $mode): MafiaGame
    {
        $online = $mode === 'online';
        $roles = $online
            ? ['a' => 'mafia', 'b' => 'doctor', 'c' => 'detective', 'd' => 'citizen', 'e' => 'citizen', 'f' => 'citizen']
            : ['a' => 'mafia', 'b' => 'citizen', 'c' => 'citizen', 'd' => 'citizen'];
        $players = [];
        foreach ($roles as $id => $role) {
            $players[$id] = [
                'id' => $id, 'name' => $online ? null : $id,
                'personId' => $online ? $id : null, 'accountId' => $online ? $id . '-account' : null,
                'role' => $role, 'ready' => true, 'alive' => true, 'withdrawn' => false,
            ];
        }
        return new MafiaGame(
            'game',
            'org',
            'h',
            'host',
            $mode,
            'Night',
            '2026-01-05T18:00:00Z',
            ['mafiaCount' => 1, 'doctor' => $online, 'detective' => $online,
                'nightSeconds' => 45, 'discussionSeconds' => 90, 'voteSeconds' => 45],
            'mafia',
            1,
            2,
            1,
            $online ? new DateTimeImmutable('2026-01-05T19:00:45Z') : null,
            null,
            null,
            null,
            $players,
            [],
        );
    }

    private function rejects(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected a rejected game command.');
        } catch (HttpError $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
