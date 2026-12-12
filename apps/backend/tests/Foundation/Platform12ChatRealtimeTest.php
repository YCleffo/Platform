<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatAfterCommit;
use App\Chat\Application\ChatDiscoveryService;
use App\Chat\Application\ChatMessageComposer;
use App\Chat\Application\ChatMessageQueryService;
use App\Chat\Application\ChatMessageService;
use App\Chat\Application\ChatRoomService;
use App\Chat\Application\ChatService;
use App\Chat\Infrastructure\ChatPrivacyContributor;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Infrastructure\EducationChatContextPolicy;
use App\Environment;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Realtime\Infrastructure\WebSocketServer;
use App\Shared\Application\HttpError;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class Platform12ChatRealtimeTest extends TestCase
{
    private ConnectionInterface $db;
    private ClientInterface $redis;
    private OrganizationRepository $organizations;
    private PermissionService $permissions;
    private RealtimeChannelAuthorizerInterface $authorizer;
    private RealtimeService $realtime;
    private ChatService $chat;
    private EducationChatContextPolicy $educationPolicy;

    /** @var list<string> */
    private array $createdOrgIds = [];
    /** @var list<string> */
    private array $createdPersonIds = [];
    /** @var list<string> */
    private array $bulkPersonIds = [];
    /** @var list<string> */
    private array $createdAccountIds = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $runner = new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv());
        $container = $runner->getContainer();

        $this->db = $container->get(ConnectionInterface::class);
        $this->redis = $container->get(ClientInterface::class);
        $this->organizations = $container->get(OrganizationRepository::class);
        $this->permissions = $container->get(PermissionService::class);
        $this->authorizer = $container->get(RealtimeChannelAuthorizerInterface::class);
        $this->realtime = $container->get(RealtimeService::class);
        $this->educationPolicy = $container->get(EducationChatContextPolicy::class);

        $notifications = $container->get(NotificationsService::class);
        $access = new ChatAccess($this->db, $this->organizations, $this->permissions);
        $afterCommit = new ChatAfterCommit($this->db, $this->realtime);
        $composer = new ChatMessageComposer($this->db, $access);
        $messages = new ChatMessageService($this->db, $access, $this->realtime, $notifications, $afterCommit, $composer);
        $messageQueries = new ChatMessageQueryService($this->db, $access);
        $rooms = new ChatRoomService(
            $this->db,
            $this->permissions,
            $this->realtime,
            $this->educationPolicy,
            $access,
            $messages,
            $afterCommit,
        );
        $discovery = new ChatDiscoveryService($this->db, $access, $this->educationPolicy);
        $this->chat = new ChatService($rooms, $messages, $messageQueries, $discovery);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ($this->createdOrgIds as $orgId) {
            $this->db->createCommand('DELETE FROM realtime.outbox_events WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM notifications.items WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.reactions WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.messages WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.members WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.rooms WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.attempts WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.assignments WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.items WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.group_students WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.group_teachers WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.groups WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.parent_accounts WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.student_guardians WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.student_accounts WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.students WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.teachers WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM core.organization_memberships WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM core.organizations WHERE id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
        }
        foreach ($this->createdAccountIds as $aid) {
            $this->db->createCommand('DELETE FROM core.auth_sessions WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.accounts WHERE id = CAST(:a AS uuid)', [':a' => $aid])->execute();
        }
        if ($this->bulkPersonIds !== []) {
            $this->db->createCommand(
                'DELETE FROM core.persons WHERE id = ANY(CAST(:ids AS uuid[]))',
                [':ids' => '{' . implode(',', $this->bulkPersonIds) . '}'],
            )->execute();
        }
        foreach ($this->createdPersonIds as $pid) {
            $this->db->createCommand('DELETE FROM core.persons WHERE id = CAST(:p AS uuid)', [':p' => $pid])->execute();
        }
    }

    private function createOrg(string $suffix): string
    {
        $orgId = (string) $this->db->createCommand(
            'INSERT INTO core.organizations (code, name) VALUES (:code, :name) RETURNING id::text',
            [':code' => 'p12.' . $suffix . '.' . bin2hex(random_bytes(4)), ':name' => 'P12 Org ' . $suffix],
        )->queryScalar();
        $this->createdOrgIds[] = $orgId;
        return $orgId;
    }

    /** @return array{personId: string, accountId: string, sessionId: string, identity: AuthenticatedIdentity} */
    private function createMember(string $orgId, string $name, string $roleCode): array
    {
        $personId = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name, display_name) VALUES (:g, 'Test', :d) RETURNING id::text",
            [':g' => $name, ':d' => $name],
        )->queryScalar();
        $this->createdPersonIds[] = $personId;

        $accountId = (string) $this->db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status, label) VALUES (CAST(:p AS uuid), 'human', 'active', :l) RETURNING id::text",
            [':p' => $personId, ':l' => $name],
        )->queryScalar();
        $this->createdAccountIds[] = $accountId;

        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:o AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':p' => $personId],
        )->execute();

        $this->db->createCommand(
            'INSERT INTO core.account_roles (account_id, role_id) SELECT CAST(:a AS uuid), id FROM core.roles WHERE code = :r ON CONFLICT DO NOTHING',
            [':a' => $accountId, ':r' => $roleCode],
        )->execute();

        $tokenHashHex = bin2hex(random_bytes(32));
        $securityStamp = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        $sessionId = (string) $this->db->createCommand(
            "INSERT INTO core.auth_sessions (account_id, session_token_hash, security_stamp, authentication_method, client_type, access_expires_at, expires_at)
             VALUES (CAST(:a AS uuid), decode(:th, 'hex'), CAST(:ss AS uuid), 'password', 'web', now() + interval '1 hour', now() + interval '1 day') RETURNING id::text",
            [':a' => $accountId, ':th' => $tokenHashHex, ':ss' => $securityStamp],
        )->queryScalar();

        $identity = new AuthenticatedIdentity($accountId, $personId, $sessionId, [], [], 'en-US', 'UTC');
        return ['personId' => $personId, 'accountId' => $accountId, 'sessionId' => $sessionId, 'identity' => $identity];
    }

    public function testGate04EducationChatIsolationAndMembershipRevocation(): void
    {
        $enabled = (bool) $this->db->createCommand("SELECT enabled FROM core.modules WHERE code = 'education'")->queryScalar();
        if (!$enabled) {
            $this->markTestSkipped('Education module is disabled in this environment.');
        }

        $orgId = $this->createOrg('gate04');
        $teacher1 = $this->createMember($orgId, 'Teacher One', 'education.teacher');
        $teacher2 = $this->createMember($orgId, 'Teacher Two', 'education.teacher');
        $student1 = $this->createMember($orgId, 'Student One', 'education.student');
        $student2 = $this->createMember($orgId, 'Student Two', 'education.student');
        $parent1 = $this->createMember($orgId, 'Parent One', 'education.parent');
        $parent2 = $this->createMember($orgId, 'Parent Two', 'education.parent');
        $arbitraryMember = $this->createMember($orgId, 'Arbitrary Org Member', 'education.student');

        $this->db->createCommand(
            'INSERT INTO education.teachers (organization_id, account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':a' => $teacher1['accountId'], ':p' => $teacher1['personId']],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO education.teachers (organization_id, account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':a' => $teacher2['accountId'], ':p' => $teacher2['personId']],
        )->execute();

        $s1Id = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgId, ':a' => $teacher1['accountId'], ':p' => $student1['personId']],
        )->queryScalar();
        $s2Id = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgId, ':a' => $teacher2['accountId'], ':p' => $student2['personId']],
        )->queryScalar();

        $group1Id = (string) $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'Group 1') RETURNING id::text",
            [':o' => $orgId, ':a' => $teacher1['accountId'], ':p' => $teacher1['personId']],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO education.group_students (group_id, student_id, organization_id, owner_account_id) VALUES (CAST(:g AS uuid), CAST(:s AS uuid), CAST(:o AS uuid), CAST(:a AS uuid))',
            [':g' => $group1Id, ':s' => $s1Id, ':o' => $orgId, ':a' => $teacher1['accountId']],
        )->execute();

        $group2Id = (string) $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'Group 2') RETURNING id::text",
            [':o' => $orgId, ':a' => $teacher2['accountId'], ':p' => $teacher2['personId']],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO education.group_students (group_id, student_id, organization_id, owner_account_id) VALUES (CAST(:g AS uuid), CAST(:s AS uuid), CAST(:o AS uuid), CAST(:a AS uuid))',
            [':g' => $group2Id, ':s' => $s2Id, ':o' => $orgId, ':a' => $teacher2['accountId']],
        )->execute();

        $this->db->createCommand(
            "INSERT INTO education.student_guardians (organization_id, student_id, guardian_person_id, relationship, status, confirmed_at, confirmed_by_account_id)
             VALUES (CAST(:o AS uuid), CAST(:s AS uuid), CAST(:p AS uuid), 'mother', 'confirmed', now(), CAST(:c AS uuid))",
            [':o' => $orgId, ':s' => $s1Id, ':p' => $parent1['personId'], ':c' => $teacher1['accountId']],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO education.parent_accounts (organization_id, guardian_person_id, account_id, activated_at)
             VALUES (CAST(:o AS uuid), CAST(:p AS uuid), CAST(:a AS uuid), now())',
            [':o' => $orgId, ':p' => $parent1['personId'], ':a' => $parent1['accountId']],
        )->execute();

        $this->db->createCommand(
            "INSERT INTO education.student_guardians (organization_id, student_id, guardian_person_id, relationship, status, confirmed_at, confirmed_by_account_id)
             VALUES (CAST(:o AS uuid), CAST(:s AS uuid), CAST(:p AS uuid), 'father', 'confirmed', now(), CAST(:c AS uuid))",
            [':o' => $orgId, ':s' => $s2Id, ':p' => $parent2['personId'], ':c' => $teacher2['accountId']],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO education.parent_accounts (organization_id, guardian_person_id, account_id, activated_at)
             VALUES (CAST(:o AS uuid), CAST(:p AS uuid), CAST(:a AS uuid), now())',
            [':o' => $orgId, ':p' => $parent2['personId'], ':a' => $parent2['accountId']],
        )->execute();

        // 1. Teacher1 sees colleague Teacher2, Student1, Parent1 — NOT Student2, NOT Parent2, NOT ArbitraryMember
        $t1Contacts = array_column($this->educationPolicy->listAvailableContacts($teacher1['identity'], $orgId), 'personId');
        $this->assertContains($teacher2['personId'], $t1Contacts);
        $this->assertContains($student1['personId'], $t1Contacts);
        $this->assertContains($parent1['personId'], $t1Contacts);
        $this->assertNotContains($student2['personId'], $t1Contacts);
        $this->assertNotContains($parent2['personId'], $t1Contacts);
        $this->assertNotContains($arbitraryMember['personId'], $t1Contacts);

        $firstPage = $this->educationPolicy->listAvailableContacts($teacher1['identity'], $orgId, null, null, null, 2, 0);
        $secondPage = $this->educationPolicy->listAvailableContacts($teacher1['identity'], $orgId, null, null, null, 2, 2);
        $this->assertCount(2, $firstPage);
        $this->assertCount(count($t1Contacts) - 2, $secondPage);
        $this->assertSame(
            $t1Contacts,
            array_merge(array_column($firstPage, 'personId'), array_column($secondPage, 'personId')),
        );

        // 2. Student1 sees ONLY Teacher1 — NOT Student2, NOT Teacher2, NOT Parent1, NOT ArbitraryMember
        $s1Contacts = array_column($this->educationPolicy->listAvailableContacts($student1['identity'], $orgId), 'personId');
        $this->assertSame([$teacher1['personId']], $s1Contacts);
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($student1['identity'], $orgId, 'direct', [$student2['personId']]));
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($student1['identity'], $orgId, 'direct', [$teacher2['personId']]));
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($student1['identity'], $orgId, 'direct', [$arbitraryMember['personId']]));
        $this->assertTrue($this->educationPolicy->canCreateRoomWith($student1['identity'], $orgId, 'direct', [$teacher1['personId']]));

        // 3. Parent1 sees ONLY Teacher1 — NOT Teacher2, NOT Parent2, NOT Student2
        $p1Contacts = array_column($this->educationPolicy->listAvailableContacts($parent1['identity'], $orgId), 'personId');
        $this->assertSame([$teacher1['personId']], $p1Contacts);
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($parent1['identity'], $orgId, 'direct', [$teacher2['personId']]));
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($parent1['identity'], $orgId, 'direct', [$parent2['personId']]));

        // 4. Arbitrary non-teacher/non-enrolled org member sees 0 contacts and cannot create rooms
        $arbContacts = $this->educationPolicy->listAvailableContacts($arbitraryMember['identity'], $orgId);
        $this->assertSame([], $arbContacts);
        $this->assertFalse($this->educationPolicy->canCreateRoomWith($arbitraryMember['identity'], $orgId, 'direct', [$teacher1['personId']]));

        // 5. Room creation, messaging, membership removal & immediate revocation
        $room = $this->chat->createRoom($teacher1['identity'], $orgId, [
            'roomType' => 'group',
            'title' => 'Math Study',
            'memberPersonIds' => [$student1['personId'], $teacher2['personId']],
            'body' => 'Hello group!',
        ]);
        $roomId = (string) $room['id'];

        $this->assertTrue($this->authorizer->canSubscribe($student1['accountId'], $student1['personId'], $orgId, 'room:' . $roomId));
        $this->chat->removeMember($teacher1['identity'], $orgId, $roomId, $student1['personId']);

        // Student1 access is immediately revoked
        $this->assertFalse($this->authorizer->canSubscribe($student1['accountId'], $student1['personId'], $orgId, 'room:' . $roomId));
        $removedEventCount = (int) $this->db->createCommand(
            "SELECT count(*) FROM realtime.outbox_events
             WHERE organization_id = CAST(:o AS uuid)
               AND channel = :ch
               AND event_type = 'chat.member.removed'",
            [':o' => $orgId, ':ch' => 'room:' . $roomId],
        )->queryScalar();
        $this->assertGreaterThanOrEqual(1, $removedEventCount);

        try {
            $this->chat->sendMessage($student1['identity'], $orgId, $roomId, ['body' => 'Should fail']);
            $this->fail('Removed member must not be able to send messages');
        } catch (HttpError $e) {
            $this->assertSame(404, $e->status);
        }

    }

    public function testEducationMessengerTablesAreRetired(): void
    {
        foreach (['threads', 'thread_members', 'messages', 'message_reactions', 'notifications'] as $table) {
            self::assertNull($this->db->createCommand(
                'SELECT to_regclass(:table)::text',
                [':table' => 'education.' . $table],
            )->queryScalar());
        }
    }

    public function testGate05ChannelAuthorizerAndSessionRevocationAndWebSocketLimits(): void
    {
        $orgId = $this->createOrg('gate05');
        $teacher = $this->createMember($orgId, 'Author Teacher', 'education.teacher');
        $assignedStudent = $this->createMember($orgId, 'Assigned Student', 'education.student');
        $otherStudent = $this->createMember($orgId, 'Other Student', 'education.student');

        $activityId = (string) $this->db->createCommand(
            "INSERT INTO activity.items (organization_id, plugin_code, author_person_id, title, status)
             VALUES (CAST(:o AS uuid), 'platform-typing', CAST(:p AS uuid), 'Typing Test', 'PUBLISHED') RETURNING id::text",
            [':o' => $orgId, ':p' => $teacher['personId']],
        )->queryScalar();
        $versionId = (string) $this->db->createCommand(
            "INSERT INTO activity.versions (activity_id, version_number, title)
             VALUES (CAST(:a AS uuid), 1, 'v1') RETURNING id::text",
            [':a' => $activityId],
        )->queryScalar();
        $this->db->createCommand(
            "INSERT INTO activity.assignments (organization_id, activity_id, version_id, assigned_by_person_id, target_type, target_id, status)
             VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:v AS uuid), CAST(:by AS uuid), 'person', CAST(:target AS uuid), 'ACTIVE')",
            [':o' => $orgId, ':a' => $activityId, ':v' => $versionId, ':by' => $teacher['personId'], ':target' => $assignedStudent['personId']],
        )->execute();

        // Author and assigned student allowed; arbitrary other student DENIED
        $this->assertTrue($this->authorizer->canSubscribe($teacher['accountId'], $teacher['personId'], $orgId, 'activity:' . $activityId));
        $this->assertTrue($this->authorizer->canSubscribe($assignedStudent['accountId'], $assignedStudent['personId'], $orgId, 'activity:' . $activityId));
        $this->assertFalse($this->authorizer->canSubscribe($otherStudent['accountId'], $otherStudent['personId'], $orgId, 'activity:' . $activityId));
        $this->assertFalse($this->authorizer->canSubscribe($otherStudent['accountId'], $otherStudent['personId'], $orgId, 'assessment:' . $activityId));

        $this->assertTrue($this->authorizer->canSubscribe($assignedStudent['accountId'], $assignedStudent['personId'], $orgId, 'assessment:' . $activityId));
        $this->db->createCommand('UPDATE activity.items SET deleted_at = now() WHERE id = CAST(:id AS uuid)', [':id' => $activityId])->execute();
        foreach (['activity:', 'assessment:'] as $channel) {
            $this->assertFalse($this->authorizer->canSubscribe($teacher['accountId'], $teacher['personId'], $orgId, $channel . $activityId));
            $this->assertFalse($this->authorizer->canSubscribe($assignedStudent['accountId'], $assignedStudent['personId'], $orgId, $channel . $activityId));
        }

        // Session revocation check
        $this->assertTrue($this->realtime->isConnectionStillAuthorized($assignedStudent['accountId'], $assignedStudent['personId'], $assignedStudent['sessionId'], $orgId));
        $this->db->createCommand('UPDATE core.auth_sessions SET revoked_at = now() WHERE id = CAST(:s AS uuid)', [':s' => $assignedStudent['sessionId']])->execute();
        $this->assertFalse($this->realtime->isConnectionStillAuthorized($assignedStudent['accountId'], $assignedStudent['personId'], $assignedStudent['sessionId'], $orgId));

        // WebSocketServer limits & RFC 6455 close 1009 / 4001 over socket pair
        $this->assertSame(2000, WebSocketServer::MAX_CLIENTS);
        $this->assertSame(16384, WebSocketServer::MAX_HANDSHAKE_BYTES);
        $this->assertSame(65536, WebSocketServer::MAX_FRAME_BYTES);
        $this->assertSame(2097152, WebSocketServer::MAX_WRITE_BUFFER_BYTES);
        $this->assertSame(200, WebSocketServer::MAX_CHANNELS_PER_CLIENT);

        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        $this->assertIsArray($pair);
        [$serverSock, $clientSock] = $pair;
        stream_set_blocking($serverSock, false);
        stream_set_blocking($clientSock, false);

        $wsServer = new WebSocketServer($this->realtime, $this->authorizer);
        $clientsProp = new ReflectionProperty(WebSocketServer::class, 'clients');
        $cid = (int) $serverSock;
        $clientsProp->setValue($wsServer, [
            $cid => [
                'socket' => $serverSock,
                'handshaked' => true,
                'buffer' => '',
                'writeBuffer' => '',
                'accountId' => $teacher['accountId'],
                'personId' => $teacher['personId'],
                'sessionId' => $teacher['sessionId'],
                'org' => $orgId,
                'channels' => ['org:' . $orgId => true, 'user:' . $teacher['personId'] => true],
                'seenSeq' => [],
                'lastPingAt' => microtime(true),
                'lastPongAt' => microtime(true),
                'lastAuthCheckAt' => microtime(true),
            ],
        ]);

        // Simulate auth.session.revoked event -> must emit error + close 4001 and drop client
        $dispatchMethod = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
        $dispatchMethod->invoke($wsServer, [
            'organizationId' => $orgId,
            'channel' => 'user:' . $teacher['personId'],
            'eventType' => 'auth.session.revoked',
            'seq' => 0,
            'payload' => ['sessionId' => $teacher['sessionId'], 'accountId' => $teacher['accountId']],
        ]);

        $this->assertArrayNotHasKey($cid, $clientsProp->getValue($wsServer));
        $rawOut = (string) stream_get_contents($clientSock);
        $this->assertStringContainsString('session_revoked', $rawOut);
        $this->assertStringContainsString(pack('n', 4001), $rawOut);
        @fclose($clientSock);
    }

    public function testGate06TransactionalOutboxLeaseBackoffDeadLetterAndOutOfOrderCommits(): void
    {
        $orgId = $this->createOrg('gate06');

        // Mock Redis that throws on publish
        $failingRedis = $this->createMock(ClientInterface::class);
        $failingRedis->method('__call')->willReturnCallback(static function (string $name): mixed {
            if ($name === 'publish') {
                throw new RuntimeException('redis_unavailable');
            }
            return null;
        });

        $failingRealtime = new RealtimeService($this->db, $failingRedis, $this->authorizer, 'test-secret');

        // Run inside an outer transaction (nested savepoints) so the live platform-backend-realtime daemon
        // on its separate DB connection cannot race our deterministic failure/out-of-order assertions.
        $tx = $this->db->beginTransaction();
        try {
            $ev = $failingRealtime->publish($orgId, 'org:' . $orgId, 'test.outbox', ['k' => 'v']);

            // Set max_attempts = 2 for this test row so we can verify backoff AND dead-lettering
            $this->db->createCommand('UPDATE realtime.outbox_events SET max_attempts = 2 WHERE seq = :s', [':s' => $ev->seq])->execute();

            // Attempt 1 fails -> dispatched_at MUST stay NULL, locked_until NULL, next_retry_at > now(), dead_lettered_at NULL
            $relayed = $failingRealtime->relayPending(50);
            $this->assertSame(0, $relayed);
            $row1 = $this->db->createCommand(
                'SELECT dispatched_at, locked_until, attempts, next_retry_at, dead_lettered_at, last_error
                 FROM realtime.outbox_events WHERE seq = :s',
                [':s' => $ev->seq],
            )->queryOne();
            $this->assertIsArray($row1);
            $this->assertNull($row1['dispatched_at']);
            $this->assertNull($row1['locked_until']);
            $this->assertSame(1, (int) $row1['attempts']);
            $this->assertNotNull($row1['next_retry_at']);
            $this->assertNull($row1['dead_lettered_at']);
            $this->assertStringContainsString('redis_unavailable', (string) $row1['last_error']);

            // Fast-forward next_retry_at -> Attempt 2 hits max_attempts=2 -> dead_lettered_at is set!
            $this->db->createCommand("UPDATE realtime.outbox_events SET next_retry_at = now() - interval '1 second' WHERE seq = :s", [':s' => $ev->seq])->execute();
            $failingRealtime->relayPending(50);
            $row2 = $this->db->createCommand(
                'SELECT dispatched_at, attempts, dead_lettered_at FROM realtime.outbox_events WHERE seq = :s',
                [':s' => $ev->seq],
            )->queryOne();
            $this->assertIsArray($row2);
            $this->assertNull($row2['dispatched_at']);
            $this->assertSame(2, (int) $row2['attempts']);
            $this->assertNotNull($row2['dead_lettered_at']);

            // Out-of-order commit simulation: seqB dispatched first, seqA remains undispatched -> healthy relayPending picks up seqA!
            $evA = $this->realtime->publish($orgId, 'org:' . $orgId, 'test.ooo', ['order' => 1]);
            $evB = $this->realtime->publish($orgId, 'org:' . $orgId, 'test.ooo', ['order' => 2]);
            $this->assertSame(1, $this->realtime->tryPushEvents([$evB]));
            $dispA = $this->db->createCommand('SELECT dispatched_at FROM realtime.outbox_events WHERE seq = :s', [':s' => $evA->seq])->queryScalar();
            $this->assertNull($dispA);

            $this->realtime->relayPending(100);
            $dispAAfter = $this->db->createCommand('SELECT dispatched_at FROM realtime.outbox_events WHERE seq = :s', [':s' => $evA->seq])->queryScalar();
            $this->assertNotNull($dispAAfter);
        } finally {
            $tx->rollBack();
        }
    }

    public function testLargeHistoryUsesStableCursorsAndKeepsDeletedMessagesOutOfReplay(): void
    {
        $org = $this->createOrg('history');
        $sender = $this->createMember($org, 'History author', 'core.admin');
        $reader = $this->createMember($org, 'History recipient', 'core.admin');
        $room = (string) $this->chat->createRoom($sender['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$reader['personId']],
        ])['id'];
        $this->db->createCommand(
            "INSERT INTO chat.messages(room_id, organization_id, sender_person_id, body, created_at)
             SELECT CAST(:room AS uuid), CAST(:org AS uuid), CAST(:sender AS uuid), 'Message ' || part,
                    '2025-01-01T00:00:00Z'::timestamptz + part * interval '1 second'
             FROM generate_series(1, 2400) part",
            [':room' => $room, ':org' => $org, ':sender' => $sender['personId']],
        )->execute();

        $first = $this->chat->listMessages($reader['identity'], $org, $room, ['limit' => 50]);
        $second = $this->chat->listMessages($reader['identity'], $org, $room, [
            'limit' => 50, 'beforeSeq' => $first['items'][49]['seq'],
        ]);
        self::assertSame('Message 2400', $first['items'][0]['body']);
        self::assertFalse($first['hasNewer']);
        self::assertTrue($first['hasMore']);
        self::assertSame('Message 2350', $second['items'][0]['body']);
        self::assertTrue($second['hasNewer']);
        $target = $second['items'][30]['id'];
        $around = $this->chat->listMessages($reader['identity'], $org, $room, ['aroundMessageId' => $target, 'limit' => 30]);
        self::assertContains($target, array_column($around['items'], 'id'));
        self::assertCount(30, $around['items']);
        self::assertTrue($around['hasMore']);
        self::assertTrue($around['hasNewer']);

        $anchorSeq = (int) $second['items'][0]['seq'];
        $newer = $this->chat->listMessages($reader['identity'], $org, $room, [
            'limit' => 10, 'afterSeq' => $anchorSeq,
        ]);
        self::assertCount(10, $newer['items']);
        self::assertGreaterThan($anchorSeq, (int) $newer['items'][0]['seq']);
        self::assertTrue($newer['hasNewer']);
        self::assertTrue($newer['hasMore']);

        $found = $this->chat->searchMessages($reader['identity'], $org, 'Message 2399', $room);
        self::assertNotEmpty($found['items']);
        self::assertSame('Message 2399', $found['items'][0]['body']);
        $partial = $this->chat->searchMessages($reader['identity'], $org, '239', $room);
        self::assertNotEmpty($partial['items']);

        $sent = $this->chat->sendMessage($sender['identity'], $org, $room, ['body' => 'Shared message']);
        $this->chat->acknowledgeDelivery($reader['identity'], $org, $room, $sent['id']);
        $latest = $this->chat->listMessages($sender['identity'], $org, $room, ['limit' => 1])['items'][0];
        self::assertTrue($latest['isDeliveredToPeer']);
        self::assertFalse($latest['isReadByPeer']);
        $this->chat->deleteMessage($reader['identity'], $org, $room, $sent['id']);
        $history = $this->realtime->sinceSeq($reader['accountId'], $reader['personId'], $org, 'room:' . $room, 0);
        self::assertNotContains('chat.message.created', array_column($history, 'eventType'));
        self::assertSame('Message 2400', $this->chat->listMessages($reader['identity'], $org, $room, ['limit' => 1])['items'][0]['body']);
    }

    public function testGateChatMembershipRequiresActiveOrganizationMember(): void
    {
        $orgA = $this->createOrg('acl-a');
        $orgB = $this->createOrg('acl-b');
        $actor = $this->createMember($orgA, 'Acl Actor', 'core.admin');
        $foreign = $this->createMember($orgB, 'Foreign Actor', 'core.admin');

        try {
            $this->chat->createRoom($actor['identity'], $orgA, [
                'roomType' => 'direct',
                'memberPersonIds' => [$foreign['personId']],
            ]);
            $this->fail('A direct room must not include a person from another organization');
        } catch (HttpError $e) {
            $this->assertSame(403, $e->status);
        }

        $room = $this->chat->createRoom($actor['identity'], $orgA, [
            'roomType' => 'group',
            'title' => 'ACL group',
            'memberPersonIds' => [],
        ]);

        try {
            $this->chat->addMember($actor['identity'], $orgA, (string) $room['id'], $foreign['personId']);
            $this->fail('A foreign organization member must not be added to a group');
        } catch (HttpError $e) {
            $this->assertSame(403, $e->status);
        }

        try {
            $this->chat->addMember($actor['identity'], $orgA, (string) $room['id'], $actor['personId']);
            $this->fail('Adding the caller again must be rejected');
        } catch (HttpError $e) {
            $this->assertSame(422, $e->status);
        }
    }

    public function testGate07ChatSendMessageAndListRoomsLateralAndBatchPresence(): void
    {
        $orgId = $this->createOrg('gate07');
        $teacher = $this->createMember($orgId, 'Perf Teacher', 'education.teacher');
        $student = $this->createMember($orgId, 'Perf Student', 'education.student');

        $this->db->createCommand(
            'INSERT INTO education.teachers (organization_id, account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->execute();
        $sid = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $student['personId']],
        )->queryScalar();
        $gid = (string) $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'Perf Group') RETURNING id::text",
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO education.group_students (group_id, student_id, organization_id, owner_account_id) VALUES (CAST(:g AS uuid), CAST(:s AS uuid), CAST(:o AS uuid), CAST(:a AS uuid))',
            [':g' => $gid, ':s' => $sid, ':o' => $orgId, ':a' => $teacher['accountId']],
        )->execute();

        $room = $this->chat->createRoom($teacher['identity'], $orgId, [
            'roomType' => 'direct',
            'title' => 'Perf Chat',
            'memberPersonIds' => [$student['personId']],
        ]);
        $roomId = (string) $room['id'];

        $sent = $this->chat->sendMessage($teacher['identity'], $orgId, $roomId, ['body' => 'Fast message 1']);
        $this->assertSame('Fast message 1', $sent['body']);

        // Verify outbox events created by sendMessage were immediately pushed without full-table relayPending
        $undispatched = (int) $this->db->createCommand(
            'SELECT count(*) FROM realtime.outbox_events WHERE organization_id = CAST(:o AS uuid) AND dispatched_at IS NULL',
            [':o' => $orgId],
        )->queryScalar();
        $this->assertSame(0, $undispatched);

        // Verify listRooms LATERAL query returns exact peer, unreadCount, and lastMessage fields
        $studentRooms = $this->chat->listRooms($student['identity'], $orgId, ['tab' => 'unread']);
        $this->assertCount(1, $studentRooms['items']);
        $item = $studentRooms['items'][0];
        $this->assertSame($roomId, $item['id']);
        $this->assertSame(2, $item['memberCount']);
        $this->assertSame($teacher['personId'], $item['peerPersonId']);
        $this->assertSame('Fast message 1', $item['lastMessageBody']);
        $this->assertSame(1, $item['unreadCount']);

        $this->chat->markRead($student['identity'], $orgId, $roomId, (string) $sent['id']);
        $this->chat->markRead($student['identity'], $orgId, $roomId, (string) $sent['id']);
        $invalidations = $this->db->createCommand(
            "SELECT channel, payload::text, target_person_ids::text, dispatched_at::text
             FROM realtime.outbox_events
             WHERE organization_id=CAST(:org AS uuid) AND event_type='notifications.updated'",
            [':org' => $orgId],
        )->queryAll();
        $this->assertCount(1, $invalidations);
        $invalidation = $invalidations[0];
        $this->assertSame('user:' . $student['personId'], $invalidation['channel']);
        $this->assertSame([$student['personId']], json_decode($invalidation['target_person_ids'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertEquals(['action' => 'room_read', 'unreadCount' => 0, 'targetAccountId' => $student['accountId']], json_decode($invalidation['payload'], true, flags: JSON_THROW_ON_ERROR));
        $this->assertIsString($invalidation['dispatched_at']);

        // Verify batch mget presence
        $this->realtime->setPresence($orgId, $teacher['personId'], true);
        $presences = $this->realtime->getPresences($orgId, [$teacher['personId'], $student['personId']]);
        $this->assertCount(2, $presences);
        $this->assertSame('online', $presences[0]['status']);
        $this->assertSame('offline', $presences[1]['status']);

        $longMessage = str_repeat('Ж', 5000);
        $this->chat->sendMessage($teacher['identity'], $orgId, $roomId, ['body' => $longMessage]);
        $contributor = new ChatPrivacyContributor($this->db);
        $teacherData = $contributor->collect(new PersonalDataExportContext(
            $teacher['personId'],
            'request',
            $teacher['personId'],
            $teacher['accountId'],
            null,
            new DateTimeImmutable(),
        ));
        $studentData = $contributor->collect(new PersonalDataExportContext(
            $student['personId'],
            'request',
            $student['personId'],
            $student['accountId'],
            null,
            new DateTimeImmutable(),
        ));
        $this->assertSame(['membership'], array_column($studentData->records, 'type'));
        $messages = array_filter($teacherData->records, static fn(array $row): bool => $row['type'] === 'message');
        $exportedText = array_map(static fn(array $row): string => implode('', $row['textParts']), $messages);
        $this->assertContains('Fast message 1', $exportedText);
        $this->assertContains($longMessage, $exportedText);
    }

    public function testMessageSearchPaginationIsStableAndBounded(): void
    {
        $org = $this->createOrg('search-pages');
        $teacher = $this->createMember($org, 'Search Teacher', 'core.admin');
        $student = $this->createMember($org, 'Search Student', 'core.admin');
        $room = $this->chat->createRoom($teacher['identity'], $org, [
            'roomType' => 'direct',
            'memberPersonIds' => [$student['personId']],
        ]);
        $roomId = (string) $room['id'];
        for ($i = 0; $i < 25; $i++) {
            $this->chat->sendMessage($teacher['identity'], $org, $roomId, [
                'body' => 'paginationtoken message ' . $i,
            ]);
        }
        $this->chat->sendMessage($teacher['identity'], $org, $roomId, ['body' => 'unrelated message']);

        $first = $this->chat->searchMessages($teacher['identity'], $org, 'paginationtoken', $roomId, [
            'limit' => 10,
            'offset' => 0,
        ]);
        $firstAgain = $this->chat->searchMessages($teacher['identity'], $org, 'paginationtoken', $roomId, [
            'limit' => 10,
            'offset' => 0,
        ]);
        self::assertCount(10, $first['items']);
        self::assertTrue($first['hasMore']);
        self::assertSame(
            array_column($first['items'], 'id'),
            array_column($firstAgain['items'], 'id'),
        );
        $second = $this->chat->searchMessages($teacher['identity'], $org, 'paginationtoken', $roomId, [
            'limit' => 10,
            'offset' => 10,
        ]);
        $third = $this->chat->searchMessages($teacher['identity'], $org, 'paginationtoken', $roomId, [
            'limit' => 10,
            'offset' => 20,
        ]);
        self::assertCount(5, $third['items']);
        self::assertFalse($third['hasMore']);
        $ids = [
            ...array_column($first['items'], 'id'),
            ...array_column($second['items'], 'id'),
            ...array_column($third['items'], 'id'),
        ];
        self::assertCount(25, $ids);
        self::assertSame(count($ids), count(array_unique($ids)));
        self::assertSame(
            [],
            $this->chat->searchMessages($teacher['identity'], $org, 'missingtoken', $roomId)['items'],
        );
    }

    public function testContactPaginationScalesToTenThousandMembers(): void
    {
        $org = $this->createOrg('contacts-10k');
        $actor = $this->createMember($org, 'Scale Actor', 'core.admin');
        $ids = $this->db->createCommand(
            "WITH inserted AS (
                INSERT INTO core.persons (given_name, family_name, display_name)
                SELECT 'Массовый', 'Контакт', 'Массовый Контакт' FROM generate_series(1, 10000)
                RETURNING id
             )
             INSERT INTO core.organization_memberships (organization_id, person_id)
             SELECT CAST(:org AS uuid), inserted.id FROM inserted
             RETURNING person_id::text",
            [':org' => $org],
        )->queryColumn();
        $this->bulkPersonIds = array_values(array_map(static fn(mixed $id): string => (string) $id, $ids));
        self::assertCount(10000, $this->bulkPersonIds);

        $first = $this->chat->contacts($actor['identity'], $org, null, ['limit' => 100, 'offset' => 0]);
        $firstAgain = $this->chat->contacts($actor['identity'], $org, null, ['limit' => 100, 'offset' => 0]);
        self::assertCount(100, $first['items']);
        self::assertTrue($first['hasMore']);
        self::assertSame(
            array_column($first['items'], 'personId'),
            array_column($firstAgain['items'], 'personId'),
        );
        $last = $this->chat->contacts($actor['identity'], $org, null, [
            'limit' => 100,
            'offset' => 9900,
        ]);
        self::assertCount(100, $last['items']);
        self::assertFalse($last['hasMore']);
        self::assertSame(
            [],
            array_intersect(
                array_column($first['items'], 'personId'),
                array_column($last['items'], 'personId'),
            ),
        );
        $searchLast = $this->chat->contacts($actor['identity'], $org, 'массовый', [
            'limit' => 100,
            'offset' => 9900,
        ]);
        self::assertCount(100, $searchLast['items']);
        self::assertFalse($searchLast['hasMore']);
        self::assertNotContains($actor['personId'], array_column($last['items'], 'personId'));
    }

    private function createContactPerson(
        string $orgId,
        string $displayName,
        string $givenName,
        string $familyName,
    ): string {
        $personId = (string) $this->db->createCommand(
            'INSERT INTO core.persons (given_name, family_name, display_name) VALUES (:g, :f, :d) RETURNING id::text',
            [':g' => $givenName, ':f' => $familyName, ':d' => $displayName],
        )->queryScalar();
        $this->createdPersonIds[] = $personId;
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:o AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':p' => $personId],
        )->execute();
        return $personId;
    }

    /** @return list<array<string, mixed>> */
    private function collectContactPages(
        AuthenticatedIdentity $identity,
        string $orgId,
        ?string $query,
        int $limit,
    ): array {
        $items = [];
        $offset = 0;
        do {
            $page = $this->chat->contacts($identity, $orgId, $query, [
                'limit' => $limit,
                'offset' => $offset,
            ]);
            foreach ($page['items'] as $item) {
                $items[] = $item;
            }
            $offset += $limit;
        } while ($page['hasMore']);
        return $items;
    }

    public function testContactSearchAndPaginationStayStableBeyondFirstPage(): void
    {
        $org = $this->createOrg('contacts');
        $actor = $this->createMember($org, 'Contacts Actor', 'core.admin');
        $otherOrg = $this->createOrg('contacts-other');
        $foreign = $this->createContactPerson($otherOrg, 'Foreign Only', 'Foreign', 'Only');

        $sameName = [];
        for ($i = 0; $i < 130; $i++) {
            $sameName[] = $this->createContactPerson($org, 'Одно Имя', 'Одно', 'Имя');
        }
        $alice = $this->createContactPerson($org, 'ALICE Example', 'Alice', 'Example');
        $ivan = $this->createContactPerson($org, 'Иван Пример', 'Иван', 'Пример');
        $john = $this->createContactPerson($org, 'J. Smith', 'John', 'Smith');
        $percent = $this->createContactPerson($org, '100% Ready', 'Сто', 'Процентов');

        $first = $this->chat->contacts($actor['identity'], $org, null, ['limit' => 25, 'offset' => 0]);
        $firstAgain = $this->chat->contacts($actor['identity'], $org, null, ['limit' => 25, 'offset' => 0]);
        self::assertTrue($first['hasMore']);
        self::assertSame(
            array_column($first['items'], 'personId'),
            array_column($firstAgain['items'], 'personId'),
            'The first contact page must be deterministic across identical requests.',
        );

        $all = $this->collectContactPages($actor['identity'], $org, null, 25);
        $ids = array_column($all, 'personId');
        self::assertCount(134, $all);
        self::assertSame(count($ids), count(array_unique($ids)));
        self::assertSame($all, $this->collectContactPages($actor['identity'], $org, null, 25));
        self::assertNotContains($actor['personId'], $ids);
        self::assertNotContains($foreign, $ids);
        foreach ([...$sameName, $alice, $ivan, $john, $percent] as $personId) {
            self::assertContains($personId, $ids);
        }

        $sameNameMatches = $this->collectContactPages($actor['identity'], $org, 'одно', 25);
        self::assertCount(130, $sameNameMatches);
        self::assertSame(
            array_values(array_intersect($ids, array_column($sameNameMatches, 'personId'))),
            array_column($sameNameMatches, 'personId'),
        );
        $beyondFirstPage = $this->chat->contacts($actor['identity'], $org, 'ОДНО', [
            'limit' => 20,
            'offset' => 120,
        ]);
        self::assertCount(10, $beyondFirstPage['items']);
        self::assertFalse($beyondFirstPage['hasMore']);
        self::assertSame(
            array_slice(array_column($sameNameMatches, 'personId'), 120),
            array_column($beyondFirstPage['items'], 'personId'),
        );

        $aliceMatches = $this->chat->contacts($actor['identity'], $org, 'aLiCe', ['limit' => 100]);
        self::assertSame([$alice], array_column($aliceMatches['items'], 'personId'));
        $ivanMatches = $this->chat->contacts($actor['identity'], $org, 'иВаН', ['limit' => 100]);
        self::assertSame([$ivan], array_column($ivanMatches['items'], 'personId'));
        $johnMatches = $this->chat->contacts($actor['identity'], $org, 'john  smith', ['limit' => 100]);
        self::assertSame([$john], array_column($johnMatches['items'], 'personId'));
        $percentMatches = $this->chat->contacts($actor['identity'], $org, '100%', ['limit' => 100]);
        self::assertSame([$percent], array_column($percentMatches['items'], 'personId'));
        $wildcardMatches = $this->chat->contacts($actor['identity'], $org, '%', ['limit' => 100]);
        self::assertSame([$percent], array_column($wildcardMatches['items'], 'personId'));
        $underscoreMatches = $this->chat->contacts($actor['identity'], $org, '_', ['limit' => 100]);
        self::assertSame([], $underscoreMatches['items']);
        $foreignMatches = $this->chat->contacts($actor['identity'], $org, 'Foreign Only', ['limit' => 100]);
        self::assertSame([], $foreignMatches['items']);
        $emptyPage = $this->chat->contacts($actor['identity'], $org, null, [
            'limit' => 100,
            'offset' => 500,
        ]);
        self::assertSame([], $emptyPage['items']);
        self::assertFalse($emptyPage['hasMore']);
    }

    public function testInvalidChatListParametersAreRejected(): void
    {
        $org = $this->createOrg('invalid-params');
        $actor = $this->createMember($org, 'Invalid Params', 'core.admin');
        foreach ([
            fn() => $this->chat->contacts($actor['identity'], $org, null, ['contextType' => 'group']),
            fn() => $this->chat->searchMessages($actor['identity'], $org, 'query', null, ['contextId' => '01a25138-0000-7000-8000-000000000000']),
            fn() => $this->chat->listRooms($actor['identity'], $org, ['tab' => 'unknown']),
        ] as $call) {
            try {
                $call();
                self::fail('Expected a rejected chat list parameter combination.');
            } catch (HttpError $error) {
                self::assertSame(422, $error->status);
            }
        }
    }

    /** @return list<array{id?: string, error?: string}> */
    private function raceDirectRooms(
        string $orgId,
        string $actorA,
        string $accountA,
        string $actorB,
        string $accountB,
    ): array {
        $startAt = (int) (microtime(true) * 1_000_000) + 1_500_000;
        $workers = [];
        foreach ([[$actorA, $accountA, $actorB], [$actorB, $accountB, $actorA]] as [$actor, $account, $peer]) {
            $pipes = [];
            $process = proc_open(
                [
                    PHP_BINARY,
                    dirname(__DIR__) . '/Support/chat-direct-room-race-worker.php',
                    $orgId,
                    $actor,
                    $account,
                    $peer,
                    (string) $startAt,
                ],
                [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
                $pipes,
            );
            if (!is_resource($process)) {
                throw new RuntimeException('Could not start chat direct room race worker.');
            }
            fclose($pipes[0]);
            $workers[] = [$process, $pipes];
        }
        $results = [];
        foreach ($workers as [$process, $pipes]) {
            $stdout = stream_get_contents($pipes[1]);
            $stderr = stream_get_contents($pipes[2]);
            fclose($pipes[1]);
            fclose($pipes[2]);
            if (proc_close($process) !== 0 || !is_string($stdout)) {
                throw new RuntimeException('Chat direct room race worker failed: ' . $stderr);
            }
            $result = json_decode(trim($stdout), true, flags: JSON_THROW_ON_ERROR);
            if (!is_array($result)) {
                throw new RuntimeException('Chat direct room race worker returned invalid JSON.');
            }
            $results[] = $result;
        }
        return $results;
    }

    public function testConcurrentDirectRoomCreationReturnsOneRoom(): void
    {
        $org = $this->createOrg('direct-race');
        $actorA = $this->createMember($org, 'Direct Race A', 'core.admin');
        $actorB = $this->createMember($org, 'Direct Race B', 'core.admin');

        $results = $this->raceDirectRooms(
            $org,
            $actorA['personId'],
            $actorA['accountId'],
            $actorB['personId'],
            $actorB['accountId'],
        );
        self::assertArrayHasKey('id', $results[0]);
        self::assertArrayHasKey('id', $results[1]);
        self::assertSame($results[0]['id'], $results[1]['id']);

        $count = (int) $this->db->createCommand(
            'SELECT count(*) FROM chat.rooms room
             WHERE room.organization_id = CAST(:org AS uuid) AND room.room_type = \'direct\'
               AND EXISTS (SELECT 1 FROM chat.active_members member
                   WHERE member.room_id = room.id AND member.person_id = CAST(:a AS uuid))
               AND EXISTS (SELECT 1 FROM chat.active_members member
                   WHERE member.room_id = room.id AND member.person_id = CAST(:b AS uuid))',
            [':org' => $org, ':a' => $actorA['personId'], ':b' => $actorB['personId']],
        )->queryScalar();
        self::assertSame(1, $count);
    }

    public function testDuplicateRealtimeEventIsDeliveredOncePerConnection(): void
    {
        $org = $this->createOrg('dedupe');
        $member = $this->createMember($org, 'Dedupe Member', 'core.admin');
        $server = new WebSocketServer($this->realtime, $this->authorizer);
        $pair = stream_socket_pair(STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
        self::assertIsArray($pair);
        [$serverSock, $clientSock] = $pair;
        stream_set_blocking($serverSock, false);
        stream_set_blocking($clientSock, false);
        $clientsProperty = new ReflectionProperty(WebSocketServer::class, 'clients');
        $cid = (int) $serverSock;
        $clientsProperty->setValue($server, [
            $cid => [
                'socket' => $serverSock,
                'handshaked' => true,
                'buffer' => '',
                'writeBuffer' => '',
                'accountId' => $member['accountId'],
                'personId' => $member['personId'],
                'sessionId' => $member['sessionId'],
                'org' => $org,
                'channels' => ['user:' . $member['personId'] => true],
                'seenSeq' => [],
                'lastPingAt' => microtime(true),
                'lastPongAt' => microtime(true),
                'lastAuthCheckAt' => microtime(true),
            ],
        ]);
        $event = [
            'organizationId' => $org,
            'channel' => 'user:' . $member['personId'],
            'eventType' => 'chat.test.dedupe',
            'seq' => 424242,
            'payload' => ['marker' => 'dedupe'],
        ];
        $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
        $dispatch->invoke($server, $event);
        $dispatch->invoke($server, $event);
        usleep(10_000);
        $raw = (string) stream_get_contents($clientSock);
        self::assertSame(1, substr_count($raw, 'chat.test.dedupe'));
        @fclose($clientSock);
    }

    public function testWebSocketSubscriberAuthenticatesAndSubscribes(): void
    {
        $server = new WebSocketServer(
            $this->realtime,
            $this->authorizer,
            (string) getenv('REDIS_HOST'),
            (int) getenv('REDIS_PORT'),
            (int) (getenv('REDIS_DATABASE') ?: 0),
            (string) (getenv('REDIS_PASSWORD') ?: ''),
        );
        $connect = new ReflectionMethod(WebSocketServer::class, 'connectRedisSubscriber');
        $handle = new ReflectionMethod(WebSocketServer::class, 'handleRedisData');
        $ready = new ReflectionProperty(WebSocketServer::class, 'redisReady');

        $connect->invoke($server);
        $deadline = microtime(true) + 5.0;
        while (!$ready->getValue($server) && microtime(true) < $deadline) {
            usleep(20_000);
            $handle->invoke($server);
        }

        $this->assertTrue(
            $ready->getValue($server),
            'The realtime subscriber must authenticate with Redis and confirm its subscription.',
        );
    }
}
