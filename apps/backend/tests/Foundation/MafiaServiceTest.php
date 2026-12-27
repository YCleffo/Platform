<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\Mafia\MafiaPrivacy;
use App\Activity\Application\Mafia\MafiaService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class MafiaServiceTest extends TestCase
{
    private ConnectionInterface $db;
    private TransactionInterface $transaction;
    private MafiaService $games;
    private MafiaPrivacy $privacy;
    private ActivityEngineService $activities;
    private RealtimeChannelAuthorizerInterface $access;
    private RealtimeService $realtime;
    private string $org;
    private string $playerRole;
    private AuthenticatedIdentity $host;

    protected function setUp(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($this->db);
        $this->transaction = $this->db->beginTransaction();
        $this->games = $container->get(MafiaService::class);
        $this->privacy = $container->get(MafiaPrivacy::class);
        $this->activities = $container->get(ActivityEngineService::class);
        $this->access = $container->get(RealtimeChannelAuthorizerInterface::class);
        $this->realtime = $container->get(RealtimeService::class);
        $this->org = $this->organization();
        $this->playerRole = 'test.mafia.' . bin2hex(random_bytes(6));
        $this->db->createCommand(<<<'SQL'
            WITH role AS (INSERT INTO core.roles (code, name) VALUES (:code, 'Mafia test player') RETURNING id)
            INSERT INTO core.role_permissions (role_id, permission_id)
            SELECT role.id, p.id FROM role CROSS JOIN core.permissions p WHERE p.code IN ('activity.use', 'realtime.connect')
            SQL, [':code' => $this->playerRole])->execute();
        $this->host = $this->member('Host', 'core.superadmin');
    }

    protected function tearDown(): void
    {
        if (isset($this->transaction)) {
            $this->transaction->rollBack();
        }
    }

    public function testTableIsPrivateAndRematchPreservesTheOriginalResult(): void
    {
        $input = [
            'commandId' => $this->id(), 'mode' => 'table', 'title' => 'At the table',
            'names' => ['One', 'Two', 'Three', 'Four'], 'detective' => false, 'doctor' => false,
        ];
        $game = $this->games->create($this->host, $this->org, $input);
        self::assertSame($game['id'], $this->games->create($this->host, $this->org, $input)['id']);
        self::assertSame(['start', 'finish'], $game['actions']);
        self::assertNull($game['deadline']);
        $this->rejects('command_conflict', fn() => $this->games->create($this->host, $this->org, [...$input, 'title' => 'Another']));
        $guest = $this->member('Guest', $this->playerRole);
        self::assertSame([], $this->games->games($guest, $this->org)['items']);
        $this->rejects('not_found', fn() => $this->games->get($guest, $this->org, $game['id']));
        $this->rejects('not_found', fn() => $this->command($guest, $game, 'join'));
        $this->rejects('channel_forbidden', fn() => $this->realtime->sinceSeq(
            $guest->accountId,
            $guest->personId,
            $this->org,
            'game:' . $game['id'],
            0,
        ));
        $this->rejects('access_denied', fn() => $this->games->create($guest, $this->org, $input));
        $other = $this->organization();
        $this->db->createCommand(<<<'SQL'
            INSERT INTO core.organization_memberships (person_id, organization_id) VALUES (:person, :org)
            SQL, [':person' => $this->host->personId, ':org' => $other])->execute();
        $this->rejects('not_found', fn() => $this->games->get($this->host, $other, $game['id']));
        $this->rejects('not_found', fn() => $this->games->command($this->host, $other, $game['id'], [
            'commandId' => $this->id(), 'step' => 0, 'type' => 'start',
        ]));
        self::assertFalse($this->access->canSubscribe($this->host->accountId, $this->host->personId, $other, 'game:' . $game['id']));
        $this->rejects('channel_forbidden', fn() => $this->realtime->sinceSeq(
            $this->host->accountId,
            $this->host->personId,
            $other,
            'game:' . $game['id'],
            0,
        ));
        $game = $this->command($this->host, $game, 'start');
        self::assertSame('mafia', $game['phase']);
        $mafia = array_search('mafia', array_column($game['players'], 'role', 'id'), true);
        $citizen = array_search('citizen', array_column($game['players'], 'role', 'id'), true);
        $this->rejects('invalid_target', fn() => $this->command($this->host, $game, 'vote', ['voterId' => $mafia, 'targetId' => $this->id()]));
        $game = $this->command($this->host, $game, 'vote', ['voterId' => $mafia, 'targetId' => $citizen]);
        $game = $this->command($this->host, $game, 'advance');
        self::assertSame('dawn', $game['phase']);
        self::assertSame($citizen, $game['eliminatedId']);
        $game = $this->command($this->host, $game, 'advance');
        $game = $this->command($this->host, $game, 'advance');
        $game = $this->command($this->host, $game, 'vote', [
            'voterId' => array_values(array_filter($game['players'], static fn(array $p): bool => $p['alive'] && $p['role'] === 'citizen'))[0]['id'],
            'targetId' => $mafia,
        ]);
        $game = $this->command($this->host, $game, 'advance');
        self::assertSame('citizens', $game['winner']);
        $rematch = ['commandId' => $this->id(), 'step' => $game['step'], 'type' => 'rematch'];
        $next = $this->games->command($this->host, $this->org, $game['id'], $rematch);
        self::assertSame('lobby', $next['phase']);
        self::assertSame($input['names'], array_column($next['players'], 'name'));
        self::assertSame($next['id'], $this->games->command($this->host, $this->org, $game['id'], $rematch)['id']);
        $previous = $this->games->get($this->host, $this->org, $game['id']);
        self::assertSame($next['id'], $previous['newGameId']);
        self::assertSame('citizens', $previous['winner']);
    }

    public function testOnlineVotesArePrivateAndDeadlineAndStepApplyOnce(): void
    {
        [$game, $players] = $this->startOnline();
        $lobbyEvents = $this->realtime->sinceSeq(
            $this->host->accountId,
            $this->host->personId,
            $this->org,
            'org:' . $this->org,
            0,
        );
        self::assertCount(8, $lobbyEvents);
        foreach ($lobbyEvents as $event) {
            self::assertSame('activity.mafia.lobbies.changed', $event['eventType']);
            self::assertSame([], $event['payload']);
            self::assertNull($event['actorPersonId']);
            self::assertSame('platform-mafia', $event['aggregateId']);
        }
        $channel = 'game:' . $game['id'];
        self::assertSame('mafia', $game['phase']);
        self::assertNotNull($game['deadline']);
        $roles = array_column($game['players'], 'role', 'id');
        $mafia = array_search('mafia', $roles, true);
        $doctor = array_search('doctor', $roles, true);
        $viewer = $this->games->get($players[$doctor], $this->org, $game['id']);
        self::assertSame(1, count(array_filter(array_column($viewer['players'], 'role'))));
        self::assertSame([], $viewer['actions']);
        $this->rejects('access_denied', fn() => $this->command($players[$doctor], $game, 'advance'));
        $this->rejects('access_denied', fn() => $this->command($players[$doctor], $game, 'vote', ['voterId' => $mafia, 'targetId' => $doctor]));
        $vote = ['commandId' => $this->id(), 'step' => $game['step'], 'type' => 'vote', 'targetId' => $doctor];
        $cursor = $this->realtime->latestSeq($this->org);
        $record = $this->games->command($players[$mafia], $this->org, $game['id'], $vote);
        self::assertSame($record['revision'], $this->games->command($players[$mafia], $this->org, $game['id'], $vote)['revision']);
        $this->rejects('command_conflict', fn() => $this->games->command(
            $players[$mafia],
            $this->org,
            $game['id'],
            [...$vote, 'targetId' => null],
        ));
        self::assertSame([], $this->games->get($players[$doctor], $this->org, $game['id'])['votes']);
        self::assertSame([], $this->realtime->sinceSeq($players[$doctor]->accountId, $players[$doctor]->personId, $this->org, $channel, $cursor));
        self::assertSame([], $this->realtime->sinceSeq(
            $this->host->accountId,
            $this->host->personId,
            $this->org,
            'org:' . $this->org,
            $cursor,
        ));
        $events = $this->realtime->sinceSeq($this->host->accountId, $this->host->personId, $this->org, $channel, $cursor);
        self::assertCount(1, $events);
        self::assertSame(['gameId' => $game['id'], 'revision' => $record['revision']], $events[0]['payload']);
        self::assertNull($events[0]['actorPersonId']);
        self::assertNull($events[0]['targetPersonIds']);
        $this->db->createCommand(<<<'SQL'
            UPDATE activity.mafia_games SET deadline = clock_timestamp() - interval '1 second'
            WHERE organization_id = :org AND id = :id
            SQL, [':org' => $this->org, ':id' => $game['id']])->execute();
        $this->games->processDue(50);
        $resolved = $this->games->get($this->host, $this->org, $game['id']);
        self::assertSame('doctor', $resolved['phase']);
        self::assertSame($game['step'] + 1, $resolved['step']);
        $this->rejects('game_step_conflict', fn() => $this->command($this->host, $game, 'advance'));
        $this->games->processDue(50);
        self::assertSame($resolved['revision'], $this->games->get($this->host, $this->org, $game['id'])['revision']);
        $this->db->createCommand(<<<'SQL'
            UPDATE core.organization_memberships SET status = 'left', left_at = now()
            WHERE organization_id = :org AND person_id = :person
            SQL, [':org' => $this->org, ':person' => $players[$doctor]->personId])->execute();
        self::assertFalse($this->access->canSubscribe($players[$doctor]->accountId, $players[$doctor]->personId, $this->org, $channel));
        $this->rejects('channel_forbidden', fn() => $this->realtime->sinceSeq(
            $players[$doctor]->accountId,
            $players[$doctor]->personId,
            $this->org,
            $channel,
            0,
        ));
        $this->rejects('organization_access_denied', fn() => $this->command($players[$doctor], $resolved, 'vote', ['targetId' => $doctor]));
        self::assertSame('detective', $this->games->get($this->host, $this->org, $game['id'])['phase']);
    }

    public function testParallelVotesAndSubjectErasureLeaveOtherPlayersPrivate(): void
    {
        [$game, $players] = $this->startOnline();
        foreach (['doctor', 'detective', 'dawn', 'discussion', 'vote'] as $phase) {
            $game = $this->command($this->host, $game, 'advance');
            self::assertSame($phase, $game['phase']);
        }
        [$first, $second, $third] = array_keys($players);
        $firstVote = $this->command($players[$first], $game, 'vote', ['targetId' => $third]);
        $secondVote = $this->command($players[$second], $game, 'vote', ['targetId' => $first]);
        self::assertSame($game['step'], $secondVote['step']);
        self::assertSame($firstVote['revision'] + 1, $secondVote['revision']);
        self::assertSame([['voterId' => $second, 'targetId' => $first]], $secondVote['votes']);
        self::assertCount(2, $this->games->get($this->host, $this->org, $game['id'])['votes']);
        $actor = $players[$first];
        $context = new PersonalDataExportContext(
            $actor->personId,
            $this->id(),
            $actor->personId,
            $actor->accountId,
            null,
            new DateTimeImmutable(),
        );
        $records = $this->privacy->collect($context)->records;
        self::assertCount(1, $records);
        self::assertSame([$third], array_column($records[0]['votes'], 'targetId'));
        self::assertSame(['vote'], array_column($records[0]['votes'], 'phase'));
        self::assertNull($records[0]['title']);
        $item = $this->id();
        self::assertTrue($this->privacy->owns($actor->personId, $actor->personId));
        self::assertSame('deleted', $this->privacy->execute($actor->personId, $actor->personId, 'delete', $item));
        self::assertSame('deleted', $this->privacy->execute($actor->personId, $actor->personId, 'delete', $item));
        self::assertFalse($this->privacy->owns($actor->personId, $actor->personId));
        self::assertSame([], $this->privacy->collect($context)->records);
        $this->rejects('not_found', fn() => $this->games->get($actor, $this->org, $game['id']));
        $result = $this->games->get($players[$second], $this->org, $game['id']);
        self::assertSame('cancelled', $result['winner']);
        self::assertSame(5, $result['playerCount']);
        self::assertSame(1, count(array_filter(array_column($result['players'], 'role'))));
    }

    public function testLeavingAndDisableReenableCannotRestoreAnOldLobby(): void
    {
        $game = $this->games->create($this->host, $this->org, [
            'commandId' => $this->id(), 'title' => 'Lobby', 'mode' => 'online',
        ]);
        $actor = $this->member('Guest', $this->playerRole);
        $joined = $this->command($actor, $game, 'join');
        $left = $this->command($actor, $joined, 'leave');
        self::assertSame(['left' => true], $left);
        $this->rejects('not_found', fn() => $this->games->get($actor, $this->org, $game['id']));
        $joined = $this->command($actor, $game, 'join');
        self::assertNotNull($joined['me']);
        $this->activities->setModule($this->host, $this->org, 'platform-mafia', ['enabled' => false]);
        $channel = 'game:' . $game['id'];
        self::assertFalse($this->access->canSubscribe($actor->accountId, $actor->personId, $this->org, $channel));
        $this->rejects('module_unavailable', fn() => $this->command($actor, $game, 'ready', ['ready' => true]));
        $this->activities->setModule($this->host, $this->org, 'platform-mafia', ['enabled' => true]);
        self::assertFalse($this->access->canSubscribe($actor->accountId, $actor->personId, $this->org, $channel));
        $previous = $this->games->get($actor, $this->org, $game['id']);
        self::assertTrue($joined['live']);
        self::assertFalse($previous['live']);
        self::assertSame('cancelled', $previous['winner']);
        self::assertSame([], $previous['actions']);
        $this->rejects('game_step_conflict', fn() => $this->command($actor, $game, 'ready', ['ready' => true]));
    }

    /** @return array{array<string,mixed>,array<string,AuthenticatedIdentity>} */
    private function startOnline(): array
    {
        $game = $this->games->create($this->host, $this->org, [
            'commandId' => $this->id(), 'mode' => 'online', 'title' => 'Online',
        ]);
        $channel = 'game:' . $game['id'];
        $players = [];
        for ($i = 1; $i <= 6; ++$i) {
            $actor = $this->member('Player ' . $i, $this->playerRole);
            self::assertFalse($this->access->canSubscribe($actor->accountId, $actor->personId, $this->org, $channel));
            $this->rejects('not_found', fn() => $this->games->get($actor, $this->org, $game['id']));
            self::assertSame($game['id'], $this->games->games($actor, $this->org)['items'][0]['id']);
            $joined = $this->command($actor, $game, 'join');
            self::assertTrue($this->access->canSubscribe($actor->accountId, $actor->personId, $this->org, $channel));
            $players[$joined['me']] = $actor;
            $this->command($actor, $game, 'ready', ['ready' => true]);
        }
        return [$this->command($this->host, $game, 'start'), $players];
    }

    private function organization(): string
    {
        return (string) $this->db->createCommand(
            "INSERT INTO core.organizations (code, name) VALUES (:code, 'Mafia test') RETURNING id::text",
            [':code' => 'test.mafia.' . bin2hex(random_bytes(8))],
        )->queryScalar();
    }

    private function member(string $name, string $role): AuthenticatedIdentity
    {
        $person = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name, display_name) VALUES (:name, 'Test', :name) RETURNING id::text",
            [':name' => $name],
        )->queryScalar();
        $account = (string) $this->db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status, label) VALUES (:person, 'human', 'active', :name) RETURNING id::text",
            [':person' => $person, ':name' => $name],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (person_id, organization_id) VALUES (:person, :org)',
            [':person' => $person, ':org' => $this->org],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO core.account_roles (account_id, role_id) SELECT :account, id FROM core.roles WHERE code = :role',
            [':account' => $account, ':role' => $role],
        )->execute();
        return new AuthenticatedIdentity($account, $person, $this->id(), [$role], [], 'en-US', 'UTC');
    }

    private function id(): string
    {
        return (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
    }

    private function command(AuthenticatedIdentity $actor, array $game, string $type, array $extra = []): array
    {
        return $this->games->command($actor, $this->org, $game['id'], [
            'type' => $type, 'commandId' => $this->id(), 'step' => $game['step'], ...$extra,
        ]);
    }

    private function rejects(string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected denied Mafia command.');
        } catch (HttpError $e) {
            self::assertSame($reason, $e->reason);
        }
    }
}
