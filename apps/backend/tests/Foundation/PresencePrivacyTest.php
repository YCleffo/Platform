<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Chat\Application\ChatRoomService;
use App\Core\AccountSettings\Application\AccountSettingsService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Domain\ClientContext;
use App\Core\Client\Domain\ClientHints;
use App\Core\Client\Domain\DeviceInfo;
use App\Core\Geo\Domain\GeoLocation;
use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Domain\Locale;
use App\Core\Time\Application\ResolvedTimeZone;
use App\Core\Time\Domain\TimeZone;
use App\Environment;
use App\Realtime\Application\RealtimeService;
use PHPUnit\Framework\TestCase;
use Predis\Client;
use Predis\ClientInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class PresencePrivacyTest extends TestCase
{
    private ConnectionInterface $db;
    private ClientInterface $redis;
    private RealtimeService $realtime;
    private AccountSettingsService $settings;
    private ChatRoomService $rooms;
    private string $org;
    /** @var list<string> */
    private array $people = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->db = $container->get(ConnectionInterface::class);
        $this->redis = $container->get(ClientInterface::class);
        $this->realtime = $container->get(RealtimeService::class);
        $this->settings = $container->get(AccountSettingsService::class);
        $this->rooms = $container->get(ChatRoomService::class);
        $this->db->createCommand("UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code='chat'")->execute();
        $this->org = (string) $this->db->createCommand(
            "INSERT INTO core.organizations (code, name) VALUES (:code, 'Presence') RETURNING id::text",
            [':code' => 'presence.' . bin2hex(random_bytes(4))],
        )->queryScalar();
    }

    protected function tearDown(): void
    {
        if (!isset($this->org)) {
            return;
        }
        $people = [':ids' => json_encode($this->people, JSON_THROW_ON_ERROR)];
        foreach (['realtime.outbox_events', 'chat.members', 'chat.rooms', 'core.organization_memberships'] as $table) {
            $this->db->createCommand("DELETE FROM {$table} WHERE organization_id = CAST(:org AS uuid)", [':org' => $this->org])->execute();
        }
        $this->db->createCommand('DELETE FROM core.organizations WHERE id = CAST(:org AS uuid)', [':org' => $this->org])->execute();
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id IN (
            SELECT id FROM core.accounts WHERE person_id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid))', $people)->execute();
        $this->db->createCommand('DELETE FROM core.accounts WHERE person_id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)', $people)->execute();
        $this->db->createCommand('DELETE FROM core.persons WHERE id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)', $people)->execute();
        foreach ($this->people as $person) {
            $this->redis->del([$this->key($person)]);
        }
    }

    public function testStatusStaysPrivateUntilThePersonSharesIt(): void
    {
        [$person] = $this->member('Private');
        [$viewer] = $this->member('Viewer');

        $events = $this->published(function () use ($person): void {
            $this->realtime->setPresence($this->org, $person, true);
            $this->realtime->setPresence($this->org, $person, false);
            $this->realtime->setPresence($this->org, $person, true);
        });

        self::assertSame([], $this->visibleToOthers($events, $person));
        self::assertSame(
            [['personId' => $person, 'status' => 'hidden', 'lastSeenAt' => null]],
            $this->realtime->getPresences($this->org, [$person], $viewer),
        );
        self::assertSame('online', $this->realtime->getPresences($this->org, [$person], $person)[0]['status']);

        $this->realtime->setPresence($this->org, $person, false);
        self::assertStringNotContainsString('lastSeenAt', (string) $this->redis->get($this->key($person)));
    }

    public function testSwitchingTheSettingTakesEffectWithoutAReconnect(): void
    {
        [$person, $account] = $this->member('Changing');
        [$viewer] = $this->member('Viewer');
        $this->realtime->setPresence($this->org, $person, true);

        $on = $this->visibleToOthers($this->published(fn() => $this->share($account, true)), $person);
        self::assertSame(['online'], array_column($on, 'status'));
        self::assertSame('online', $this->realtime->getPresences($this->org, [$person], $viewer)[0]['status']);

        $off = $this->visibleToOthers($this->published(fn() => $this->share($account, false)), $person);
        self::assertSame([['personId' => $person, 'status' => 'hidden', 'lastSeenAt' => null]], $off);
        self::assertSame('hidden', $this->realtime->getPresences($this->org, [$person], $viewer)[0]['status']);
        self::assertSame('online', $this->realtime->getPresences($this->org, [$person], $person)[0]['status']);

        // Later pulses of a hidden person must not tell others when the person is active.
        self::assertSame([], $this->visibleToOthers(
            $this->published(fn() => $this->realtime->setPresence($this->org, $person, true)),
            $person,
        ));
    }

    public function testLastVisitIsForgottenWhenThePersonHides(): void
    {
        [$person, $account] = $this->member('Leaving');
        [$viewer] = $this->member('Viewer');
        $this->share($account, true);
        $this->realtime->setPresence($this->org, $person, false);
        $shared = $this->realtime->getPresences($this->org, [$person], $viewer)[0];
        self::assertSame('offline', $shared['status']);
        self::assertIsString($shared['lastSeenAt']);

        $this->share($account, false);
        self::assertNull($this->redis->get($this->key($person)));
        $this->share($account, true);
        self::assertSame(
            [['personId' => $person, 'status' => 'offline', 'lastSeenAt' => null]],
            $this->realtime->getPresences($this->org, [$person], $viewer),
        );
    }

    public function testUnreadableSettingsHideOnlyTheirOwner(): void
    {
        [$broken, $brokenAccount] = $this->member('Broken');
        [$open, $openAccount] = $this->member('Open');
        [$viewer] = $this->member('Viewer');
        foreach ([$brokenAccount, $openAccount] as $account) {
            $this->share($account, true);
        }
        foreach ([$broken, $open] as $person) {
            $this->realtime->setPresence($this->org, $person, true);
        }
        $this->db->createCommand(
            'UPDATE core.account_settings SET schema_version = 99 WHERE account_id = CAST(:id AS uuid)',
            [':id' => $brokenAccount],
        )->execute();

        self::assertSame(
            ['hidden', 'online'],
            array_column($this->realtime->getPresences($this->org, [$broken, $open], $viewer), 'status'),
        );
        // The first pulse after the setting stops being readable withdraws the status shown earlier.
        $withdrawn = $this->visibleToOthers($this->published(function () use ($broken): void {
            $this->realtime->setPresence($this->org, $broken, true);
            $this->realtime->setPresence($this->org, $broken, true);
        }), $broken);
        self::assertSame(['hidden'], array_column($withdrawn, 'status'));
    }

    public function testChatShowsOnlySharedStatuses(): void
    {
        [$hidden] = $this->member('Hidden');
        [$open, $openAccount] = $this->member('Open');
        [$viewer, $viewerAccount] = $this->member('Viewer');
        $this->share($openAccount, true);
        $identity = new AuthenticatedIdentity($viewerAccount, $viewer, '', [], [], null, null);
        foreach ([$hidden, $open, $viewer] as $person) {
            $this->realtime->setPresence($this->org, $person, true);
        }
        $group = (string) $this->rooms->createRoom($identity, $this->org, [
            'roomType' => 'group', 'title' => 'Team', 'memberPersonIds' => [$hidden, $open],
        ])['id'];
        $direct = (string) $this->rooms->createRoom($identity, $this->org, [
            'roomType' => 'direct', 'memberPersonIds' => [$hidden],
        ])['id'];

        $members = array_column($this->rooms->getRoom($identity, $this->org, $group)['members'], 'presence', 'personId');
        self::assertSame(['personId' => $hidden, 'status' => 'hidden', 'lastSeenAt' => null], $members[$hidden]);
        self::assertSame('online', $members[$open]['status']);
        self::assertSame('online', $members[$viewer]['status']);

        $rooms = array_column($this->rooms->listRooms($identity, $this->org)['items'], 'peerPresence', 'id');
        self::assertSame(['personId' => $hidden, 'status' => 'hidden', 'lastSeenAt' => null], $rooms[$direct]);
    }

    /** @return array{0:string,1:string} Person and account */
    private function member(string $name): array
    {
        $person = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name, display_name) VALUES (:name, 'Presence', :name) RETURNING id::text",
            [':name' => $name],
        )->queryScalar();
        $this->people[] = $person;
        $account = (string) $this->db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status, label) VALUES (CAST(:p AS uuid), 'human', 'active', :l) RETURNING id::text",
            [':p' => $person, ':l' => $name],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:o AS uuid), CAST(:p AS uuid))',
            [':o' => $this->org, ':p' => $person],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO core.account_roles (account_id, role_id) SELECT CAST(:a AS uuid), id FROM core.roles WHERE code = 'core.admin'",
            [':a' => $account],
        )->execute();
        return [$person, $account];
    }

    private function share(string $account, bool $shared): void
    {
        $this->settings->patch($account, ['privacy' => ['show_online_status' => $shared]], $this->context());
    }

    private function key(string $person): string
    {
        return "presence:org:{$this->org}:person:{$person}";
    }

    /** @return list<array<string,mixed>> Events that reached Redis while the action ran. */
    private function published(callable $action): array
    {
        self::assertInstanceOf(Client::class, $this->redis);
        $listener = new Client($this->redis->getConnection()->getParameters()->toArray());
        $loop = $listener->pubSubLoop();
        self::assertNotNull($loop);
        $loop->subscribe(RealtimeService::REDIS_CHANNEL);
        $loop->current();
        $action();
        $end = bin2hex(random_bytes(8));
        $this->redis->publish(RealtimeService::REDIS_CHANNEL, json_encode(['end' => $end], JSON_THROW_ON_ERROR));
        $events = [];
        while (true) {
            $message = $loop->current();
            if ($message->kind !== 'message') {
                continue;
            }
            $event = json_decode($message->payload, true, flags: JSON_THROW_ON_ERROR);
            if (($event['end'] ?? null) === $end) {
                $loop->stop(true);
                return $events;
            }
            $events[] = $event;
        }
    }

    /**
     * @param list<array<string,mixed>> $events
     * @return list<array<string,mixed>> Presence payloads delivered to someone other than the person.
     */
    private function visibleToOthers(array $events, string $person): array
    {
        return array_values(array_map(
            static fn(array $event): array => $event['payload'],
            array_filter($events, static fn(array $event): bool => ($event['eventType'] ?? null) === 'presence.changed'
                && $event['aggregateId'] === $person && $event['targetPersonIds'] !== [$person]),
        ));
    }

    private function context(): ClientContext
    {
        return new ClientContext(
            ipAddress: '127.0.0.1',
            userAgent: 'Presence test',
            acceptLanguage: 'en-US',
            locale: new LocaleContext(new Locale('en-US'), 'test'),
            reportedTimezone: 'UTC',
            timezone: new ResolvedTimeZone(new TimeZone('UTC'), ResolvedTimeZone::DEFAULT),
            clientHints: new ClientHints(null, 'Test', false),
            device: new DeviceInfo('Test', '1', 'Test', '1', 'desktop', null, 'test', 'Presence test'),
            clientInstanceId: null,
            fingerprintHashHex: null,
            geoLocation: new GeoLocation(null, null, null, null, null),
            requestId: '018f2892-aaaa-7aaa-8aaa-eeeeeeeeeeef',
        );
    }
}
