<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Chat\Application\Calls\CallService;
use App\Chat\Application\Calls\CallStore;
use App\Chat\Application\Calls\MediaProvider;
use App\Chat\Application\Calls\MediaUnavailable;
use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatAfterCommit;
use App\Chat\Application\ChatDiscoveryService;
use App\Chat\Application\ChatMessageComposer;
use App\Chat\Application\ChatMessagePrivacy;
use App\Chat\Application\ChatMessageQueryService;
use App\Chat\Application\ChatMessageService;
use App\Chat\Application\ChatRoomService;
use App\Chat\Application\ChatService;
use App\Chat\Application\DeletedMessageCleanup;
use App\Chat\Console\DeletedTextsCommand;
use App\Chat\Infrastructure\ChatPrivacyContributor;
use App\Chat\Infrastructure\ChatRetention;
use App\Core\Audit\Api\ListAuditEventsAction;
use App\Core\Audit\Application\AuditService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Application\CorePrivacyContributorCoverage;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\LawfulProcessingBasisContributorRegistry;
use App\Core\Privacy\Application\LawfulProcessingBasisResolver;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\PrivacyDeadlinePolicy;
use App\Core\Privacy\Application\ProcessingBlockService;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionDependencyContributorRegistry;
use App\Core\Privacy\Application\RetentionEvaluator;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Core\Time\Application\ClockInterface;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Infrastructure\EducationChatContextPolicy;
use App\Environment;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Realtime\Infrastructure\WebSocketServer;
use App\Shared\Application\HttpError;
use App\Storage\Infrastructure\S3Objects;
use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Predis\ClientInterface;
use ReflectionMethod;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class Platform12ChatRealtimeTest extends TestCase
{
    private \Psr\Container\ContainerInterface $container;
    private ConnectionInterface $db;
    private ClientInterface $redis;
    private ModuleRepository $modules;
    private OrganizationRepository $organizations;
    private PermissionService $permissions;
    private RealtimeChannelAuthorizerInterface $authorizer;
    private RealtimeService $realtime;
    private ChatService $chat;
    private ActivityEngineService $activities;
    private NotificationsService $notifications;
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
        $container = $this->container = $runner->getContainer();

        $this->db = $container->get(ConnectionInterface::class);
        $this->redis = $container->get(ClientInterface::class);
        $this->modules = $container->get(ModuleRepository::class);
        $this->organizations = $container->get(OrganizationRepository::class);
        $this->permissions = $container->get(PermissionService::class);
        $this->authorizer = $container->get(RealtimeChannelAuthorizerInterface::class);
        $this->realtime = $container->get(RealtimeService::class);
        $this->activities = $container->get(ActivityEngineService::class);
        $this->educationPolicy = $container->get(EducationChatContextPolicy::class);

        $this->notifications = $container->get(NotificationsService::class);
        $access = $container->get(ChatAccess::class);
        $afterCommit = new ChatAfterCommit($this->db, $this->realtime);
        $composer = new ChatMessageComposer($this->db, $access);
        $messages = new ChatMessageService($this->db, $access, $this->realtime, $this->notifications, $afterCommit, $composer, $container->get(ChatMessagePrivacy::class));
        $messageQueries = new ChatMessageQueryService($this->db, $access);
        $rooms = new ChatRoomService(
            $this->db,
            $this->permissions,
            $this->realtime,
            $this->educationPolicy,
            $access,
            $messages,
            $afterCommit,
            $container->get(\App\Core\Audit\Application\AuditWriter::class),
            $container->get(\App\Core\Internationalization\Application\TranslationService::class),
            $container->get(\App\Chat\Application\ChatOwnershipRecovery::class),
        );
        $discovery = new ChatDiscoveryService($this->db, $access, $this->educationPolicy);
        $this->chat = new ChatService($rooms, $messages, $messageQueries, $discovery, $container->get(CallService::class));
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
            $params = [':ids' => '{' . implode(',', $this->bulkPersonIds) . '}'];
            $this->db->createCommand(
                'DELETE FROM core.account_roles WHERE account_id IN (SELECT id FROM core.accounts WHERE person_id = ANY(CAST(:ids AS uuid[])))',
                $params,
            )->execute();
            $this->db->createCommand('DELETE FROM core.accounts WHERE person_id = ANY(CAST(:ids AS uuid[]))', $params)->execute();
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
    private function createMember(string $orgId, string $name, string $roleCode, string $locale = 'en-US'): array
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
        $sessionId = (string) $this->db->createCommand(
            "INSERT INTO core.auth_sessions (account_id, session_token_hash, security_stamp, authentication_method, client_type, access_expires_at, expires_at)
             SELECT id, decode(:th, 'hex'), security_stamp, 'password', 'web', now() + interval '1 hour', now() + interval '1 day'
             FROM core.accounts WHERE id = CAST(:a AS uuid) RETURNING id::text",
            [':a' => $accountId, ':th' => $tokenHashHex],
        )->queryScalar();

        $identity = new AuthenticatedIdentity($accountId, $personId, $sessionId, [], [], $locale, 'UTC');
        return ['personId' => $personId, 'accountId' => $accountId, 'sessionId' => $sessionId, 'identity' => $identity];
    }

    /** @param array{accountId:string,personId:string,...} $member */
    private function linkStudentAccount(string $orgId, string $studentId, array $member): void
    {
        $this->db->createCommand(
            'INSERT INTO education.student_accounts (organization_id, student_id, account_id, person_id)
             VALUES (CAST(:org AS uuid), CAST(:student AS uuid), CAST(:account AS uuid), CAST(:person AS uuid))',
            [':org' => $orgId, ':student' => $studentId, ':account' => $member['accountId'], ':person' => $member['personId']],
        )->execute();
    }


    private function callService(?MediaProvider $media): CallService
    {
        $container = $this->container;
        return new CallService(
            $this->db,
            new CallStore($this->db),
            $container->get(ChatAccess::class),
            $container->get(AuthenticationService::class),
            $this->realtime,
            $this->notifications,
            new ChatAfterCommit($this->db, $this->realtime),
            $media,
            $container->get(\App\Core\Settings\Application\OptionalFeatureAccess::class),
        );
    }

    private function expectCallFailure(int $status, string $reason, callable $action): void
    {
        try {
            $action();
            self::fail('Expected call failure: ' . $reason);
        } catch (HttpError $e) {
            self::assertSame($status, $e->status);
            self::assertSame($reason, $e->reason);
        }
    }

    public function testScopedAvailabilityBlocksProviderCallsAndTyping(): void
    {
        $org = $this->createOrg('calls-gated');
        $alice = $this->createMember($org, 'Alice', 'core.admin');
        $media = $this->createMock(MediaProvider::class);
        $media->expects(self::never())->method('open');
        $calls = $this->callService($media);
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "INSERT INTO core.feature_flags(code, enabled, rollout_percent, config) VALUES
                 ('chat.calls.video', true, 100, CAST(:config AS jsonb)),
                 ('chat.calls.audio', false, 100, '{}'), ('activity.platform-typing', false, 100, '{}')",
                [':config' => json_encode(['users' => [$alice['identity']->accountId => false]], JSON_THROW_ON_ERROR)],
            )->execute();
            self::assertSame(['enabled' => false, 'items' => []], $calls->list($alice['identity'], $org));
            foreach (['video', 'audio'] as $kind) {
                $this->expectCallFailure(404, 'calls_disabled', fn() => $calls->start(
                    $alice['identity'],
                    $org,
                    $org,
                    ['kind' => $kind, 'clientKey' => $alice['sessionId']],
                ));
            }
            $container = $this->container;
            $this->db->createCommand("UPDATE core.modules SET enabled=true, enabled_at=now(), disabled_at=NULL WHERE code='activity'")->execute();
            $plugins = $container->get(\App\Activity\Application\ActivityPluginAvailability::class);
            self::assertTrue($plugins->isEnabled($org, 'platform-memory'));
            self::assertFalse($plugins->isEnabled($org, 'platform-typing'));
        } finally {
            $transaction->rollBack();
        }
    }

    public function testAudioCallUsesEachParticipantsCurrentCameraPermissionForEveryTicket(): void
    {
        $org = $this->createOrg('calls-camera');
        $alice = $this->createMember($org, 'Alice', 'core.admin');
        $bob = $this->createMember($org, 'Bob', 'core.admin');
        $room = $this->chat->createRoom($alice['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$bob['personId']],
        ])['id'];
        $media = $this->createMock(MediaProvider::class);
        $media->expects(self::once())->method('open');
        $media->expects(self::exactly(3))->method('credentials')->willReturnCallback(
            static fn(string $id, string $member, bool $camera): array => [
                'provider' => 'test', 'endpoint' => '/test', 'token' => $camera ? 'with-camera' : 'without-camera',
            ],
        );
        $calls = $this->callService($media);
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "INSERT INTO core.feature_flags(code, enabled, rollout_percent, config)
                 VALUES ('chat.calls.video', true, 100, CAST(:config AS jsonb))",
                [':config' => json_encode(['users' => [$alice['accountId'] => false]], JSON_THROW_ON_ERROR)],
            )->execute();
            $start = $calls->start($alice['identity'], $org, $room, ['kind' => 'audio', 'clientKey' => $alice['sessionId']]);
            self::assertSame('without-camera', $start['media']['token']);
            $join = fn() => $calls->join($bob['identity'], $org, $start['call']['id'], ['clientKey' => $bob['sessionId']]);
            self::assertSame('with-camera', $join()['media']['token']);
            $this->db->createCommand("UPDATE core.feature_flags SET enabled = false WHERE code = 'chat.calls.video'")->execute();
            self::assertSame('without-camera', $join()['media']['token']);
        } finally {
            $transaction->rollBack();
        }
    }

    public function testCallClaimIsScopedToTheRoomSessionAndAttempt(): void
    {
        $org = $this->createOrg('calls-direct');
        $alice = $this->createMember($org, 'Alice', 'core.admin');
        $bob = $this->createMember($org, 'Bob', 'core.admin');
        $stranger = $this->createMember($org, 'Uninvited', 'core.admin');
        $otherOrg = $this->createOrg('other-calls');
        $room = $this->chat->createRoom($alice['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$bob['personId']],
        ])['id'];
        $key = ['kind' => 'video', 'clientKey' => $alice['sessionId']];
        $disabled = $this->callService(null);
        self::assertSame(['enabled' => false, 'items' => []], $disabled->list($alice['identity'], $org));
        $this->expectCallFailure(404, 'calls_disabled', fn() => $disabled->start($alice['identity'], $org, $room, $key));

        $media = $this->createMock(MediaProvider::class);
        $media->expects(self::once())->method('open')->with(self::isString(), 2);
        $media->method('credentials')->with(self::isString(), self::isString(), true)->willReturnCallback(static fn(string $id, string $participant): array => [
            'provider' => 'test', 'endpoint' => '/test', 'token' => $id . ':' . $participant,
        ]);
        $media->expects(self::once())->method('close');
        $calls = $this->callService($media);
        $this->expectCallFailure(422, 'invalid_call_kind', fn() => $calls->start($alice['identity'], $org, $room, ['kind' => 'screen'] + $key));
        $this->expectCallFailure(422, 'invalid_uuid', fn() => $calls->start($alice['identity'], $org, $room, ['clientKey' => ''] + $key));
        $this->expectCallFailure(404, 'room_not_found', fn() => $calls->start($alice['identity'], $org, $room, ['contextId' => $org] + $key));
        $this->expectCallFailure(404, 'room_not_found', fn() => $calls->start($stranger['identity'], $org, $room, $key));
        $start = $calls->start($alice['identity'], $org, $room, $key);
        $id = $start['call']['id'];
        self::assertSame('ringing', $start['call']['state']);
        self::assertSame('joined', $start['call']['myStatus']);
        self::assertSame($start, $calls->start($alice['identity'], $org, $room, $key));
        $this->expectCallFailure(409, 'call_key_conflict', fn() => $calls->start($alice['identity'], $org, $room, ['kind' => 'audio'] + $key));
        $this->expectCallFailure(409, 'call_in_progress', fn() => $calls->start($bob['identity'], $org, $room, $key));
        $this->expectCallFailure(403, 'organization_access_denied', fn() => $calls->get($alice['identity'], $otherOrg, $id));
        $this->expectCallFailure(404, 'call_not_found', fn() => $calls->join($stranger['identity'], $org, $id, $key));
        self::assertSame([], $calls->list($stranger['identity'], $org)['items']);
        $invite = $calls->list($bob['identity'], $org)['items'][0];
        self::assertSame('invited', $invite['myStatus']);
        self::assertFalse($invite['canEnd']);
        self::assertArrayNotHasKey('media', $invite);
        self::assertStringNotContainsString($alice['sessionId'], json_encode($invite, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString($alice['accountId'], json_encode($invite, JSON_THROW_ON_ERROR));
        $joined = $calls->join($bob['identity'], $org, $id, $key);
        self::assertSame('active', $joined['call']['state']);
        self::assertNotNull($joined['call']['connectedAt']);
        self::assertNotSame($start['media']['token'], $joined['media']['token']);
        self::assertSame($joined, $calls->join($bob['identity'], $org, $id, $key));
        $this->expectCallFailure(409, 'call_claim_conflict', fn() => $calls->join($bob['identity'], $org, $id, ['clientKey' => $room]));
        $this->expectCallFailure(409, 'call_not_invited', fn() => $calls->respond($bob['identity'], $org, $id, 'decline', []));
        $this->expectCallFailure(409, 'call_claim_conflict', fn() => $calls->respond($bob['identity'], $org, $id, 'leave', ['mediaId' => $room]));
        $this->expectCallFailure(403, 'access_denied', fn() => $calls->respond($bob['identity'], $org, $id, 'end', []));
        $ended = $calls->respond($alice['identity'], $org, $id, 'end', []);
        self::assertSame('hangup', $ended['endReason']);
        self::assertSame($ended, $calls->respond($alice['identity'], $org, $id, 'end', []));
        self::assertSame([], $calls->list($bob['identity'], $org)['items']);
        $this->expectCallFailure(409, 'call_ended', fn() => $calls->join($bob['identity'], $org, $id, $key));
        $history = $this->realtime->sinceSeq($bob['accountId'], $bob['personId'], $org, 'user:' . $bob['personId'], 0);
        $signals = array_values(array_filter($history, static fn(array $event): bool => $event['eventType'] === 'chat.call.updated'));
        self::assertCount(3, $signals);
        foreach ($signals as $index => $event) {
            self::assertEquals(['roomId' => $room, 'callId' => $id, 'revision' => $index + 2], $event['payload']);
        }
    }

    public function testGroupCallRemovesLostAccessAndRejectsLateDepartures(): void
    {
        $org = $this->createOrg('calls-group');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $one = $this->createMember($org, 'One', 'core.admin');
        $two = $this->createMember($org, 'Two', 'core.admin');
        $three = $this->createMember($org, 'Three', 'core.admin');
        $room = $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'title' => 'Anyone', 'memberPersonIds' => [$one['personId'], $two['personId'], $three['personId']],
        ])['id'];
        $media = $this->createMock(MediaProvider::class);
        $media->expects(self::once())->method('open')->with(self::isString(), 4);
        $media->expects(self::exactly(2))->method('remove');
        $media->expects(self::once())->method('close');
        $calls = $this->callService($media);
        $input = ['kind' => 'audio', 'clientKey' => $owner['sessionId']];
        $id = $calls->start($owner['identity'], $org, $room, $input)['call']['id'];
        $other = $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$one['personId']],
        ])['id'];
        $this->expectCallFailure(409, 'call_in_progress', fn() => $calls->start($owner['identity'], $org, $other, $input));
        self::assertSame('ringing', $calls->respond($three['identity'], $org, $id, 'decline', [])['state']);
        $calls->join($one['identity'], $org, $id, $input);
        $calls->join($two['identity'], $org, $id, $input);
        $joined = $calls->join($three['identity'], $org, $id, $input)['call'];
        $previous = array_column($joined['participants'], 'mediaId', 'personId')[$three['personId']];
        $leave = ['mediaId' => $previous];
        self::assertSame('active', $calls->respond($three['identity'], $org, $id, 'leave', $leave)['state']);
        $calls->join($three['identity'], $org, $id, ['clientKey' => $room, 'previousMediaId' => $previous]);
        $this->expectCallFailure(409, 'call_claim_conflict', fn() => $calls->respond($three['identity'], $org, $id, 'leave', $leave));
        $this->chat->updateMember($owner['identity'], $org, $room, $one['personId'], 'readonly');
        $this->expectCallFailure(404, 'call_not_found', fn() => $calls->get($one['identity'], $org, $id));
        $calls->processDue(30);
        $visible = $calls->get($owner['identity'], $org, $id);
        self::assertSame('active', $visible['state']);
        self::assertNotContains($one['personId'], array_column($visible['participants'], 'personId'));
        $this->db->createCommand('UPDATE core.auth_sessions SET revoked_at=now() WHERE id=:id', [':id' => $two['sessionId']])->execute();
        $this->expectCallFailure(403, 'access_denied', fn() => $calls->get($two['identity'], $org, $id));
        $this->chat->removeMember($owner['identity'], $org, $room, $three['personId']);
        $this->db->createCommand('UPDATE chat.calls SET next_check_at=now() WHERE id=:id', [':id' => $id])->execute();
        $calls->processDue(30);
        self::assertSame('access_revoked', $calls->get($owner['identity'], $org, $id)['endReason']);
        $events = $this->realtime->sinceSeq($three['accountId'], $three['personId'], $org, 'user:' . $three['personId'], 0);
        self::assertNotContains('chat.call.updated', array_column($events, 'eventType'));
    }

    public function testTimeoutMissedCallsAndRecoveryAfterProviderFailure(): void
    {
        $org = $this->createOrg('calls-timeout');
        $alice = $this->createMember($org, 'Alice', 'core.admin');
        $bob = $this->createMember($org, 'Bob', 'core.admin');
        $room = $this->chat->createRoom($alice['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$bob['personId']],
        ])['id'];
        $media = $this->createMock(MediaProvider::class);
        $media->method('open')->willReturnOnConsecutiveCalls(self::throwException(new MediaUnavailable()), null, null, null);
        $media->expects(self::exactly(5))->method('close')->willReturnOnConsecutiveCalls(
            self::throwException(new MediaUnavailable()),
            null,
            null,
            null,
            null,
        );
        $calls = $this->callService($media);
        $input = ['kind' => 'audio', 'clientKey' => $org];
        $this->expectCallFailure(503, 'call_media_unavailable', fn() => $calls->start($alice['identity'], $org, $room, $input));
        self::assertSame([], $calls->list($bob['identity'], $org)['items']);
        $calls->processDue(30);
        $id = $calls->start($alice['identity'], $org, $room, ['clientKey' => $room] + $input)['call']['id'];
        $this->db->createCommand("UPDATE chat.calls SET ring_until = now() - interval '1 second' WHERE id=:id", [':id' => $id])->execute();
        $this->expectCallFailure(409, 'call_ended', fn() => $calls->join($bob['identity'], $org, $id, $input));
        $calls->processDue(30);
        $calls->processDue(30);
        self::assertSame('timeout', $calls->get($alice['identity'], $org, $id)['endReason']);
        $missed = fn(): int => (int) $this->db->createCommand(
            "SELECT count(*) FROM notifications.items WHERE organization_id=:org AND kind='chat_call_missed'",
            [':org' => $org],
        )->queryScalar();
        self::assertSame(1, $missed());
        $id = $calls->start($alice['identity'], $org, $room, ['clientKey' => $alice['sessionId']] + $input)['call']['id'];
        self::assertSame('declined', $calls->respond($bob['identity'], $org, $id, 'decline', [])['endReason']);
        self::assertSame(1, $missed());
        $this->db->createCommand("UPDATE chat.members SET muted_until=now()+interval '1 hour' WHERE room_id=:id", [':id' => $room])->execute();
        $id = $calls->start($alice['identity'], $org, $room, ['clientKey' => $bob['sessionId']] + $input)['call']['id'];
        self::assertTrue($calls->get($bob['identity'], $org, $id)['muted']);
        self::assertSame('cancelled', $calls->respond($alice['identity'], $org, $id, 'end', [])['endReason']);
        self::assertSame(1, $missed());
    }

    public function testErasingAChatRoomPreservesOnlyThePendingMediaCleanup(): void
    {
        $org = $this->createOrg('calls-erasure');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $media = $this->createMock(MediaProvider::class);
        $calls = $this->callService($media);
        $id = $calls->start($owner['identity'], $org, $room, ['kind' => 'audio', 'clientKey' => $org])['call']['id'];
        $media->expects(self::exactly(2))->method('close')->with($id)->willReturnOnConsecutiveCalls(
            self::throwException(new MediaUnavailable()),
            null,
        );
        $this->db->createCommand('DELETE FROM chat.rooms WHERE id=:room', [':room' => $room])->execute();
        $this->expectCallFailure(404, 'call_not_found', fn() => $calls->get($peer['identity'], $org, $id));
        $pending = fn(): int => (int) $this->db->createCommand(
            'SELECT count(*) FROM chat.call_media_cleanup WHERE call_id=:id',
            [':id' => $id],
        )->queryScalar();
        $calls->processDue(30);
        self::assertSame(1, $pending());
        $this->db->createCommand('UPDATE chat.call_media_cleanup SET next_check_at=now() WHERE call_id=:id', [':id' => $id])->execute();
        $calls->processDue(30);
        self::assertSame(0, $pending());
        $calls->processDue(30);
    }

    public function testGate04EducationChatIsolationAndMembershipRevocation(): void
    {
        if (getenv('EDUCATION_ENABLED') !== '1' && !$this->db->createCommand(
            "SELECT enabled FROM core.modules WHERE code = 'education'",
        )->queryScalar()) {
            $this->markTestSkipped('Education module is disabled in this environment.');
        }

        $transaction = $this->db->beginTransaction();
        try {
            self::assertSame(1, $this->db->createCommand(
                "UPDATE core.modules SET enabled = true, enabled_at = now(), disabled_at = NULL WHERE code = 'education'",
            )->execute());
            $this->assertEducationChatIsolationAndMembershipRevocation();
        } finally {
            $transaction->rollBack();
        }
    }

    private function assertEducationChatIsolationAndMembershipRevocation(): void
    {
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

        $this->linkStudentAccount($orgId, $s1Id, $student1);
        $this->linkStudentAccount($orgId, $s2Id, $student2);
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

    public function testRealtimeKeepsTheOriginalActivePersonAndSession(): void
    {
        $orgId = $this->createOrg('session');
        $member = $this->createMember($orgId, 'Workspace Member', 'core.member');
        $other = $this->createMember($orgId, 'Another Member', 'core.member');
        $account = $member['accountId'];
        $person = $member['personId'];
        $session = $member['sessionId'];
        self::assertTrue($this->authorizer->canConnect($account, $person, $session, $orgId));
        self::assertFalse($this->authorizer->canConnect($account, $person, '', $orgId));
        self::assertFalse($this->authorizer->canConnect($account, $person, $other['sessionId'], $orgId));
        self::assertFalse($this->authorizer->canConnect($account, $other['personId'], $session, $orgId));

        $tickets = new RealtimeService($this->db, $this->redis, $this->authorizer, 'test-secret');
        $ticket = $tickets->issueWsTicket($member['identity'], $orgId)['ticket'];
        $this->db->createCommand(
            "UPDATE core.accounts SET locked_until = now() + interval '5 minutes' WHERE id = CAST(:id AS uuid)",
            [':id' => $account],
        )->execute();
        self::assertFalse($this->authorizer->canConnect($account, $person, $session, $orgId));
        self::assertNull($tickets->verifyWsTicket($ticket));
        $this->db->createCommand('UPDATE core.accounts SET locked_until = NULL WHERE id = CAST(:id AS uuid)', [':id' => $account])->execute();
        self::assertSame($session, $tickets->verifyWsTicket($ticket)['sessionId'] ?? null);
        self::assertNull($tickets->verifyWsTicket($ticket));

        $this->db->createCommand('UPDATE core.accounts SET security_stamp = uuidv4() WHERE id = CAST(:id AS uuid)', [':id' => $account])->execute();
        self::assertFalse($this->authorizer->canConnect($account, $person, $session, $orgId));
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
        $this->assertTrue($this->authorizer->canConnect($assignedStudent['accountId'], $assignedStudent['personId'], $assignedStudent['sessionId'], $orgId));
        $this->db->createCommand('UPDATE core.auth_sessions SET revoked_at = now() WHERE id = CAST(:s AS uuid)', [':s' => $assignedStudent['sessionId']])->execute();
        $this->assertFalse($this->authorizer->canConnect($assignedStudent['accountId'], $assignedStudent['personId'], $assignedStudent['sessionId'], $orgId));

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

    public function testRelayCompletionCannotOverwriteAnEarlierSuccessfulDispatch(): void
    {
        $org = $this->createOrg('overlapping-delivery');
        $tx = $this->db->beginTransaction();
        try {
            $earlier = $this->realtime->publish($org, 'org:' . $org, 'test.duplicate', []);
            $lostReply = $this->realtime->publish($org, 'org:' . $org, 'test.lost_reply', []);
            $events = [$earlier->seq => $earlier, $lostReply->seq => $lostReply];
            $state = fn(int $seq): ?array => $this->db->createCommand(
                'SELECT dispatched_at, attempts, locked_until, next_retry_at, dead_lettered_at, last_error
                 FROM realtime.outbox_events WHERE seq = :seq',
                [':seq' => $seq],
            )->queryOne();
            $first = [];
            // Interleave real Redis publishes after the relay claims the rows and before it records either outcome.
            $transport = $this->createMock(ClientInterface::class);
            $transport->method('__call')->willReturnCallback(function (string $method, array $args) use ($events, $lostReply, $state, &$first): mixed {
                $payload = $args[1] ?? null;
                if ($method !== 'publish' || !is_string($payload)) {
                    throw new RuntimeException('Unexpected relay command');
                }
                $message = json_decode($payload, true, 512, JSON_THROW_ON_ERROR);
                $seq = is_array($message) ? $message['seq'] ?? null : null;
                if (!is_int($seq)) {
                    throw new RuntimeException('Missing event sequence');
                }
                if (isset($events[$seq]) && !isset($first[$seq])) {
                    $this->realtime->tryPushEvents([$events[$seq]]);
                    $first[$seq] = $state($seq);
                }
                $result = $this->redis->__call($method, $args);
                if ($seq === $lostReply->seq) {
                    throw new RuntimeException('lost_redis_reply');
                }
                return $result;
            });
            $relay = new RealtimeService($this->db, $transport, $this->authorizer);
            $relay->relayPending(500);
            self::assertSame(array_keys($events), array_keys($first));
            self::assertSame(0, $relay->tryPushEvents([$lostReply]));
            foreach ($first as $seq => $sent) {
                self::assertIsArray($sent);
                self::assertIsString($sent['dispatched_at']);
                self::assertNull($sent['locked_until']);
                self::assertNull($sent['next_retry_at']);
                self::assertNull($sent['dead_lettered_at']);
                self::assertNull($sent['last_error']);
                self::assertSame($sent, $state($seq));
            }
        } finally {
            $tx->rollBack();
        }
    }

    public function testChatUsesTheSamePublicNameForContactsRoomsHistoryAndDelivery(): void
    {
        $org = $this->createOrg('personal-name');
        $sender = $this->createMember($org, 'Private account label', 'core.admin');
        $reader = $this->createMember($org, 'Reader', 'core.admin');
        $params = [':person' => $sender['personId']];
        $this->db->createCommand(
            "UPDATE core.persons SET given_name = '', family_name = '', display_name = NULL,
                personal_name_pending = true WHERE id = CAST(:person AS uuid)",
            $params,
        )->execute();
        $contacts = $this->chat->contacts($reader['identity'], $org, null);
        self::assertSame($sender['personId'], $contacts['items'][0]['personId']);
        self::assertSame('', $contacts['items'][0]['name']);
        $room = $this->chat->createRoom($reader['identity'], $org, [
            'roomType' => 'direct', 'memberPersonIds' => [$sender['personId']],
        ]);
        self::assertSame('', $room['peerName']);
        $roomId = (string) $room['id'];
        $message = $this->chat->sendMessage($sender['identity'], $org, $roomId, ['body' => 'Hello']);
        self::assertSame('', $message['senderName']);
        self::assertSame('', $this->db->createCommand(
            "SELECT payload->'message'->>'senderName' FROM realtime.outbox_events
             WHERE organization_id = CAST(:org AS uuid) AND event_type = 'chat.message.created'",
            [':org' => $org],
        )->queryScalar());
        foreach (['' => null, 'First' => null, 'Alias' => 'Alias'] as $expected => $alias) {
            if ($expected !== '') {
                $this->db->createCommand(
                    "UPDATE core.persons SET given_name = 'First', display_name = :alias WHERE id = CAST(:person AS uuid)",
                    $params + [':alias' => $alias],
                )->execute();
            }
            $rooms = $this->chat->listRooms($reader['identity'], $org, []);
            self::assertSame($expected, $rooms['items'][0]['peerName']);
            $history = $this->chat->listMessages($reader['identity'], $org, $roomId, []);
            self::assertSame($expected, $history['items'][0]['senderName']);
            $search = $this->chat->searchMessages($reader['identity'], $org, 'Hello', $roomId);
            self::assertSame($expected, $search['items'][0]['senderName']);
            self::assertSame($expected !== '' ? $expected : $room['title'], $search['items'][0]['roomTitle']);
            self::assertArrayNotHasKey('roomType', $search['items'][0]);
            $this->realtime->setTyping($sender['accountId'], $sender['personId'], $org, $roomId, true);
            self::assertSame($expected, $this->redis->get("typing:room:{$roomId}:person:{$sender['personId']}"));
            $this->realtime->setTyping($sender['accountId'], $sender['personId'], $org, $roomId, false);
        }
        $reply = $this->chat->sendMessage($sender['identity'], $org, $roomId, [
            'body' => 'Reply', 'replyToId' => $message['id'],
        ]);
        self::assertSame('Alias', $reply['senderName']);
        self::assertSame('Alias', $this->chat->searchMessages($reader['identity'], $org, 'Reply')['items'][0]['roomTitle']);
        self::assertSame([$roomId], array_column($this->chat->listRooms($reader['identity'], $org, ['q' => 'Alias'])['items'], 'id'));
        self::assertSame([], $this->chat->listRooms($reader['identity'], $org, ['q' => $room['title']])['items']);
        self::assertSame($message['id'], $reply['replyTo']['id']);
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left', left_at=now()
             WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)",
            $params + [':org' => $org],
        )->execute();
        $this->expectCallFailure(403, 'room_access_denied', fn() =>
            $this->realtime->setTyping($sender['accountId'], $sender['personId'], $org, $roomId, true));
        self::assertNull($this->redis->get("typing:room:{$roomId}:person:{$sender['personId']}"));
        $history = $this->chat->listMessages($reader['identity'], $org, $roomId, []);
        self::assertSame(['Alias', 'Alias'], array_column($history['items'], 'senderName'));
        $search = $this->chat->searchMessages($reader['identity'], $org, 'Hello', $roomId);
        self::assertSame('Alias', $search['items'][0]['senderName']);
    }

    private function erasureItem(array $member, string $type): string
    {
        return (string) $this->db->createCommand(
            "WITH c AS (
                INSERT INTO core.privacy_erasure_cases (subject_person_id, reason_code, status, created_at, updated_at, created_by_account_id)
                VALUES (:person, 'test.request', 'in_progress', now(), now(), :actor) RETURNING id
             )
             INSERT INTO core.privacy_erasure_items
               (case_id, resource_type, resource_id, policy_code, planned_action, status, created_at, updated_at)
             SELECT id, :type, :person, 'test.approved', 'delete', 'in_progress', now(), now() FROM c RETURNING id::text",
            [':person' => $member['personId'], ':actor' => $member['accountId'], ':type' => $type],
        )->queryScalar();
    }

    public function testRealtimeInventoryResolvesAccountOnlyEventsWithoutExposingPayloads(): void
    {
        $org = $this->createOrg('realtime-privacy');
        $user = $this->createMember($org, 'Sender', 'core.admin');
        $subject = $user['personId'];
        $tx = $this->db->beginTransaction();
        try {
            $this->realtime->publish($org, 'org:' . $org, 'activity.modules.changed', ['code' => 'private-value'], $user['accountId']);
            $policies = new RetentionPolicyRegistry([new RetentionPolicyDefinition('test.rt', 'withdrawal', null, 'delete', durationUnit: 'event_only')]);
            $purposes = new ProcessingPurposeRegistry([
                new ProcessingPurposeDefinition('test.rt', 'consent', true, false, ['realtime'], ['person'], 'test.rt', 'operator'),
            ], $this->container->get(DataCategoryRegistry::class), $policies);
            $inventory = new \App\Realtime\Infrastructure\RealtimeRetention(
                $this->db,
                $purposes,
                $policies,
                $this->container->get(\App\Core\Privacy\Application\SubjectAccounts::class),
            );
            self::assertSame([$subject], $inventory->resourceIds($subject));
            $candidates = iterator_to_array($inventory->candidates(1001));
            self::assertContains($subject, array_column($candidates, 'subjectPersonId'));
            $export = $this->container->get(\App\Realtime\Infrastructure\RealtimePrivacyContributor::class)->collect(
                new PersonalDataExportContext($subject, $org, $subject, $user['accountId'], null, new \DateTimeImmutable()),
            );
            self::assertSame(['activity.modules.changed'], array_column($export->records, 'eventType'));
            self::assertStringNotContainsString('private-value', json_encode($export->records, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString($user['accountId'], json_encode($export->records, JSON_THROW_ON_ERROR));
        } finally {
            $tx->rollBack();
        }
    }

    public function testRealtimeReferencesDistinguishPeopleAccountsAndRecipientsDuringErasure(): void
    {
        $org = $this->createOrg('realtime-references');
        $user = $this->createMember($org, 'Subject', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $subject = $user['personId'];
        $person = strtoupper($subject);
        $account = strtoupper($user['accountId']);
        $other = $peer['personId'];
        $tx = $this->db->beginTransaction();
        try {
            $this->db->createCommand('UPDATE core.accounts SET disabled_at = now() WHERE id = :id', [':id' => $account])->execute();
            $fixtures = [
                'actor.person' => ['actor' => $person],
                'actor.account' => ['account' => $account],
                'user.channel' => ['channel' => 'user:' . $person],
                'target.sole' => ['targets' => [$person]],
                'target.shared' => ['targets' => [$other, $person, $subject]],
                'presence.changed' => ['aggregate' => 'presence', 'id' => $person],
                'payload.person' => ['payload' => ['personId' => $person]],
                'payload.sender' => ['payload' => ['senderPersonId' => $person]],
                'payload.account' => ['payload' => ['accountId' => $account]],
                'payload.target' => ['payload' => ['targetAccountId' => $account]],
                'peer.actor' => ['account' => $peer['accountId']],
                'wrong.kind' => ['actor' => $account, 'account' => $person, 'payload' => ['accountId' => $person, 'personId' => $account]],
                'wrong.channel' => ['channel' => 'USER:' . $person],
                'wrong.aggregate' => ['aggregate' => 'session', 'id' => $person],
                'wrong.payload' => ['payload' => ['PersonId' => $person, 'nested' => ['senderPersonId' => $person]]],
                'malformed' => ['payload' => ['personId' => str_repeat('x', 5000)], 'targets' => [null, [], 'no-uuid']],
                'chat.private' => ['actor' => $person, 'account' => $account, 'targets' => [$other]],
            ];
            foreach ($fixtures as $type => $row) {
                $this->db->createCommand(<<<'SQL'
                    INSERT INTO realtime.outbox_events (organization_id, event_type, channel, actor_person_id,
                        actor_account_id, aggregate_type, aggregate_id, target_person_ids, payload)
                    VALUES (:org, :type, :channel, :actor, :account, :aggregate, :id, :targets, :payload)
                    SQL, [
                    ':org' => $org, ':type' => $type, ':channel' => $row['channel'] ?? 'org:' . $org,
                    ':actor' => $row['actor'] ?? null, ':account' => $row['account'] ?? null,
                    ':aggregate' => $row['aggregate'] ?? '', ':id' => $row['id'] ?? '',
                    ':targets' => isset($row['targets']) ? json_encode($row['targets'], JSON_THROW_ON_ERROR) : null,
                    ':payload' => json_encode($row['payload'] ?? new \stdClass(), JSON_THROW_ON_ERROR),
                ])->execute();
            }
            $export = $this->container->get(\App\Realtime\Infrastructure\RealtimePrivacyContributor::class);
            $events = static fn(array $member): array => array_column($export->collect(new PersonalDataExportContext(
                $member['personId'],
                $org,
                $member['personId'],
                $member['accountId'],
                null,
                new DateTimeImmutable(),
            ))->records, 'eventType');
            self::assertSame([
                'actor.account', 'actor.person', 'payload.account', 'payload.person', 'payload.sender',
                'payload.target', 'presence.changed', 'target.shared', 'target.sole', 'user.channel',
            ], $events($user));
            self::assertSame(['peer.actor', 'target.shared'], $events($peer));
            $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('realtime.account', 'delete');
            self::assertNotNull($handler);
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $this->erasureItem($user, 'realtime.account')));
            self::assertSame([], $events($user));
            self::assertSame(['peer.actor', 'target.shared'], $events($peer));
            self::assertSame(array_values(array_diff(array_keys($fixtures), [
                'user.channel', 'target.sole', 'presence.changed', 'payload.target',
            ])), $this->db->createCommand(
                'SELECT event_type FROM realtime.outbox_events WHERE organization_id = :org ORDER BY seq',
                [':org' => $org],
            )->queryColumn());
        } finally {
            $tx->rollBack();
        }
    }

    public function testRealtimeErasurePreservesOtherRecipientsAndRespectsResourceHolds(): void
    {
        $org = $this->createOrg('realtime-erasure');
        $user = $this->createMember($org, 'Sender', 'core.admin');
        $peer = $this->createMember($org, 'Reader', 'core.admin');
        $subject = $user['personId'];
        $account = $user['accountId'];
        $other = $peer['personId'];
        $tx = $this->db->beginTransaction();
        try {
            $channel = 'org:' . $org;
            $shared = $this->realtime->publish(
                $org,
                $channel,
                'game.updated',
                ['personId' => $subject, 'revision' => 4],
                $account,
                $subject,
                [$other, $subject],
            );
            $this->realtime->publish($org, $channel, 'game.updated', [], targetPersonIds: [$subject]);
            $this->realtime->publish($org, 'user:' . $subject, 'notifications.updated', ['targetAccountId' => $account]);
            $actorOnly = $this->realtime->publish($org, $channel, 'activity.modules.changed', [], $account);
            $chat = $this->realtime->publish($org, 'user:' . $subject, 'chat.room.updated', [], $account, $subject);
            $this->db->createCommand(
                'INSERT INTO realtime.connections (organization_id,account_id,person_id,status)
                 VALUES (:org,:account,:subject,\'disconnected\')',
                [':org' => $org, ':account' => $account, ':subject' => $subject],
            )->execute();
            $coverage = $this->container->get(CorePrivacyContributorCoverage::class);
            self::assertContains('realtime.account:retention', $coverage->missingForSubject($subject, []));
            $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('realtime.account', 'delete');
            self::assertNotNull($handler);
            self::assertTrue($handler->owns($subject, $subject));
            self::assertFalse($handler->owns($other, $subject));
            $item = $this->erasureItem($user, 'realtime.account');
            $erase = fn() => $handler->execute($subject, $subject, 'delete', $item);
            $events = fn() => $this->db->createCommand(
                'SELECT seq, actor_person_id, actor_account_id, target_person_ids::text AS targets, payload::text
                 FROM realtime.outbox_events WHERE organization_id = :org ORDER BY seq',
                [':org' => $org],
            )->queryAll();
            $before = $events();
            $holds = $this->container->get(LegalHoldService::class);
            $hold = $holds->create($user['identity'], null, 'resource', null, 'realtime.event', $shared->eventId, 'test.hold');
            try {
                $erase();
                self::fail('A retained event must prevent any erasure.');
            } catch (\DomainException) {
                self::assertSame($before, $events());
                self::assertNull($handler->reconcile($item));
            }
            $holds->release($user['identity'], $hold, 'test.release');
            self::assertSame('deleted', $erase());
            self::assertSame('deleted', $erase());
            self::assertFalse($handler->owns($subject, $subject));
            self::assertTrue($handler->owns($other, $other));
            $after = $events();
            self::assertSame([$shared->seq, $actorOnly->seq, $chat->seq], array_map(intval(...), array_column($after, 'seq')));
            self::assertSame([$other], json_decode($after[0]['targets'], true, 8, JSON_THROW_ON_ERROR));
            self::assertSame(['revision' => 4], json_decode($after[0]['payload'], true, 8, JSON_THROW_ON_ERROR));
            self::assertNull($after[0]['actor_person_id']);
            self::assertNull($after[0]['actor_account_id']);
            self::assertNull($after[1]['actor_account_id']);
            self::assertSame($before[4], $after[2]);
            self::assertNotContains('realtime.account:retention', $coverage->missingForSubject($subject, []));
        } finally {
            $tx->rollBack();
        }
    }

    public function testRealtimeErasureFindsSubjectEventsThroughTheRetentionIndexInALargeOutbox(): void
    {
        $org = $this->createOrg('realtime-erasure-plan');
        $user = $this->createMember($org, 'Sender', 'core.admin');
        $subject = $user['personId'];
        $tx = $this->db->beginTransaction();
        try {
            foreach ([1, 2, 3] as $revision) {
                $this->realtime->publish($org, 'user:' . $subject, 'notifications.updated', ['revision' => $revision]);
            }
            // A batch limit makes walking the primary key look cheap once the planner expects many matches.
            // Column statistics left by an earlier ANALYZE would hide that and add planner probes of the key.
            $this->db->createCommand(<<<'SQL'
                SELECT pg_clear_attribute_stats(schemaname, tablename, attname, inherited) FROM pg_stats
                WHERE schemaname = 'realtime' AND tablename IN ('outbox_events', 'realtime_outbox_retention_idx')
                SQL)->queryAll();
            $this->db->createCommand(<<<'SQL'
                SELECT pg_restore_relation_stats('schemaname', 'realtime', 'relname', 'outbox_events',
                    'relpages', 1::integer, 'reltuples', 5000000::real)
                SQL)->queryScalar();
            $walked = fn(): int => (int) $this->db->createCommand(
                "SELECT pg_stat_get_xact_numscans('realtime.outbox_events_pkey'::regclass)",
            )->queryScalar();
            $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('realtime.account', 'delete');
            self::assertNotNull($handler);
            $before = $walked();
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $this->erasureItem($user, 'realtime.account')));
            self::assertSame($before, $walked(), 'Erasure must not walk the whole outbox in sequence order.');
            self::assertFalse($handler->owns($subject, $subject));
        } finally {
            $tx->rollBack();
        }
    }

    public function testAuthorizedMediaErasureQueuesPersonalAttachmentsWithoutRemovingPeerFilesOrCaptions(): void
    {
        $org = $this->createOrg('attachment-erasure');
        $user = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $subject = $user['personId'];
        $room = $this->chat->createRoom($peer['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$subject],
        ])['id'];
        $tx = $this->db->beginTransaction();
        try {
            $seed = fn(array $member): array => $this->db->createCommand(
                "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind,
                     original_name, original_mime, size_bytes, sha256, storage_key, status)
                 VALUES (:org, :person, :account, 'image', 'personal.png', 'image/png', 10, repeat('a', 64), uuidv7(), 'READY')
                 RETURNING id::text, storage_key::text",
                [':org' => $org, ':person' => $member['personId'], ':account' => $member['accountId']],
            )->queryOne();
            $mine = $seed($user);
            $other = $seed($peer);
            $variant = $this->db->createCommand(
                "INSERT INTO media.variants (asset_id, variant_key, storage_key, mime_type, size_bytes)
                 VALUES (:asset, 'thumb', uuidv7(), 'image/png', 1) RETURNING storage_key::text",
                [':asset' => $mine['id']],
            )->queryScalar();
            $source = $this->chat->sendMessage($user['identity'], $org, $room, [
                'kind' => 'image', 'mediaAssetId' => $mine['id'],
            ])['id'];
            $this->chat->sendMessage($peer['identity'], $org, $room, [
                'forwardedFromMessageId' => $source, 'body' => 'My own caption',
            ]);
            $this->chat->sendMessage($peer['identity'], $org, $room, [
                'kind' => 'image', 'mediaAssetId' => $other['id'],
            ]);
            $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('media.account', 'delete');
            self::assertNotNull($handler);
            $item = $this->erasureItem($user, 'media.account');
            $originalKey = S3Objects::objectKey($mine['storage_key']);
            $variantKey = S3Objects::objectKey($variant);
            $stage = $this->db->createCommand(
                "INSERT INTO media.upload_sessions(asset_id, staging_key, token_hash, expires_at)
                 VALUES (:asset, 'staging/' || uuidv7(), encode(sha256(uuid_send(uuidv7())), 'hex'), now())
                 RETURNING staging_key",
                [':asset' => $mine['id']],
            )->queryScalar();
            $keys = fn(): array => $this->db->createCommand(
                'SELECT object_key FROM storage.object_cleanup WHERE object_key IN (:original, :variant, :stage, :peer)
                   AND completed_at IS NULL',
                [':original' => $originalKey, ':variant' => $variantKey, ':stage' => $stage,
                    ':peer' => S3Objects::objectKey($other['storage_key'])],
            )->queryColumn();
            $rollback = $this->db->beginTransaction();
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
            $rollback->rollBack();
            self::assertNull($handler->reconcile($item));
            self::assertSame([], $keys());
            self::assertTrue($handler->owns($subject, $subject));
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
            self::assertSame('deleted', $handler->reconcile($item));
            $later = $seed($user);
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
            self::assertEqualsCanonicalizing([$originalKey, $variantKey, $stage], $keys());
            self::assertEqualsCanonicalizing([$later['id'], $other['id']], $this->db->createCommand(
                'SELECT id::text FROM media.assets WHERE organization_id = :org',
                [':org' => $org],
            )->queryColumn());
            self::assertSame([$other['id']], $this->db->createCommand(
                'SELECT media_asset_id::text FROM chat.messages WHERE room_id = :room AND media_asset_id IS NOT NULL',
                [':room' => $room],
            )->queryColumn());
            self::assertSame('My own caption', $this->db->createCommand(
                'SELECT body FROM chat.messages WHERE room_id = :room AND body IS NOT NULL AND deleted_at IS NULL',
                [':room' => $room],
            )->queryScalar());
            self::assertSame(0, (int) $this->db->createCommand(
                'SELECT count(*) FROM realtime.outbox_events WHERE organization_id = :org AND payload::text LIKE :asset',
                [':org' => $org, ':asset' => '%' . $mine['id'] . '%'],
            )->queryScalar());
        } finally {
            $tx->rollBack();
        }
    }

    public function testAuthorizedChatErasureRedactsOnlyTheSubjectAndPreservesPeersAndCallHistory(): void
    {
        $org = $this->createOrg('chat-erasure');
        $user = $this->createMember($org, 'Author', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $subject = $user['personId'];
        $room = $this->chat->createRoom($peer['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$subject],
        ])['id'];
        $message = $this->chat->sendMessage($user['identity'], $org, $room, [
            'body' => 'secret-original', 'clientKey' => 'secret-client', 'metadata' => ['name' => 'secret-meta'],
        ])['id'];
        $this->chat->editMessage($user['identity'], $org, $room, $message, 'secret-edited');
        $this->chat->sendMessage($peer['identity'], $org, $room, ['body' => 'Keep reply', 'replyToId' => $message]);
        $this->chat->sendMessage($peer['identity'], $org, $room, ['forwardedFromMessageId' => $message]);
        $this->chat->sendMessage($peer['identity'], $org, $room, ['body' => 'Keep caption', 'forwardedFromMessageId' => $message]);
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('chat.account', 'delete');
        self::assertNotNull($handler);
        $tx = $this->db->beginTransaction();
        try {
            $call = $this->db->createCommand(
                "INSERT INTO chat.calls (organization_id, room_id, initiator_id, client_key, kind, group_call,
                     state, ended_at, end_reason, media_closed_at)
                 VALUES (:org, :room, :subject, uuidv7(), 'audio', true, 'ended', now(), 'hangup', now())
                 RETURNING id::text",
                [':org' => $org, ':room' => $room, ':subject' => $subject],
            )->queryScalar();
            $this->db->createCommand(
                "INSERT INTO chat.call_members(call_id, room_id, person_id, status, left_at)
                 SELECT :call, room_id, person_id, 'missed', now() FROM chat.members WHERE room_id = :room",
                [':call' => $call, ':room' => $room],
            )->execute();
            $item = $this->erasureItem($user, 'chat.account');
            self::assertTrue($handler->owns($subject, $subject));
            self::assertFalse($handler->owns($subject, $peer['personId']));
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
            self::assertSame('deleted', $handler->reconcile($item));
            self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
            self::assertSame([], $this->container->get(\App\Chat\Infrastructure\ChatRetention::class)->resourceIds($subject));
            self::assertSame(['Keep reply', 'Keep caption'], $this->db->createCommand(
                'SELECT body FROM chat.messages WHERE room_id = :room AND body IS NOT NULL ORDER BY seq',
                [':room' => $room],
            )->queryColumn());
            self::assertSame(1, (int) $this->db->createCommand(
                'SELECT count(*) FROM chat.call_members m JOIN chat.calls c ON c.id = m.call_id
                 WHERE c.id = :call AND c.initiator_id IS NULL AND m.person_id = :peer',
                [':call' => $call, ':peer' => $peer['personId']],
            )->queryScalar());
            self::assertSame(0, (int) $this->db->createCommand(
                "SELECT (SELECT count(*) FROM chat.messages m WHERE room_id = :room AND (m::text LIKE '%secret-%' OR sender_account_id = :actor))
                     + (SELECT count(*) FROM notifications.items n WHERE message_id = :message AND (body <> '' OR payload->>'senderPersonId' = :subject))
                     + (SELECT count(*) FROM realtime.outbox_events WHERE organization_id = :org AND event_type LIKE 'chat.%'
                           AND (actor_person_id = CAST(:subject AS uuid) OR payload::text LIKE '%secret-%' OR actor_account_id = :actor))",
                [':room' => $room, ':message' => $message, ':subject' => $subject, ':actor' => $user['accountId'], ':org' => $org],
            )->queryScalar());
        } finally {
            $tx->rollBack();
        }
    }

    public function testCoreErasurePreservesAccessUntilTheSoleOwnerTransfersTheRoom(): void
    {
        $org = $this->createOrg('erasure-access');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $person = $owner['personId'];
        $membershipId = (string) $this->db->createCommand(
            'SELECT id::text FROM core.organization_memberships WHERE organization_id = :org AND person_id = :person',
            [':org' => $org, ':person' => $person],
        )->queryScalar();
        $registry = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        $account = $registry->forAction('core.human_account', 'anonymize');
        $membership = $registry->forAction('core.organization_membership', 'delete');
        self::assertNotNull($account);
        self::assertNotNull($membership);
        self::assertSame(['chat.room.sole_owner'], $registry->blockers($person));
        self::assertSame([], $registry->blockers($peer['personId']));
        $tx = $this->db->beginTransaction();
        try {
            $removeMembership = fn() => $membership->execute($person, $membershipId, 'delete', $membershipId);
            $anonymize = fn() => $account->execute($person, $owner['accountId'], 'anonymize', $owner['accountId']);
            foreach ([$removeMembership, $anonymize] as $erase) {
                try {
                    $erase();
                    self::fail('Erasure must preserve the sole owner’s ability to transfer the room.');
                } catch (\DomainException $e) {
                    self::assertSame('Chat room ownership must be resolved before erasure.', $e->getMessage());
                }
            }
            self::assertTrue($this->organizations->activeMember($person, $org));
            self::assertTrue($this->permissions->hasPermission($owner['accountId'], 'chat.use'));
            self::assertSame('active', $this->db->createCommand(
                'SELECT status::text FROM core.accounts WHERE id = :id',
                [':id' => $owner['accountId']],
            )->queryScalar());
            $this->chat->transferOwnership($owner['identity'], $org, $room, $peer['personId']);
            self::assertSame([], $registry->blockers($person));
            self::assertSame('deleted', $removeMembership());
            self::assertSame('anonymized', $anonymize());
            self::assertSame([$peer['personId']], $this->db->createCommand(
                "SELECT person_id::text FROM chat.members WHERE room_id = :room AND role = 'owner'",
                [':room' => $room],
            )->queryColumn());
        } finally {
            $tx->rollBack();
        }
    }

    public function testChatErasureWaitsForAnExplicitOwnershipDecisionAndRejectsWrongItems(): void
    {
        $org = $this->createOrg('erasure-owner');
        $user = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = $this->chat->createRoom($user['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('chat.account', 'delete');
        self::assertNotNull($handler);
        $tx = $this->db->beginTransaction();
        try {
            $item = $this->erasureItem($user, 'chat.account');
            foreach ([$peer['personId'], $user['personId']] as $person) {
                try {
                    $handler->execute($person, $person, 'delete', $item);
                    self::fail('Erasure must check the case subject and protect a sole owner.');
                } catch (\DomainException) {
                    self::assertNull($handler->reconcile($item));
                }
            }
            self::assertSame($user['personId'], $this->db->createCommand(
                "SELECT person_id::text FROM chat.members WHERE room_id = :room AND role = 'owner'",
                [':room' => $room],
            )->queryScalar());
            $this->chat->transferOwnership($user['identity'], $org, $room, $peer['personId']);
            self::assertSame('deleted', $handler->execute($user['personId'], $user['personId'], 'delete', $item));
        } finally {
            $tx->rollBack();
        }
    }

    public function testDeletedTextsCleanupRequiresConfirmationPolicyAndClearHoldsForTheRightOrganization(): void
    {
        $org = $this->createOrg('deleted-copies');
        $other = $this->createOrg('deleted-other');
        $user = $this->createMember($org, 'Author', 'core.admin');
        $actor = $user['identity'];
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = $this->chat->createRoom($actor, $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $tx = $this->db->beginTransaction();
        try {
            $message = $this->chat->sendMessage($actor, $org, $room, ['body' => 'synthetic-secret'])['id'];
            $this->chat->editMessage($actor, $org, $room, $message, 'synthetic-secret-edited');
            $reply = $this->chat->sendMessage($peer['identity'], $org, $room, ['body' => 'retain', 'replyToId' => $message])['id'];
            $this->chat->editMessage($peer['identity'], $org, $room, $reply, 'retain-edited');
            $this->chat->deleteMessage($actor, $org, $room, $reply, 'for_me');
            $this->db->createCommand(
                'UPDATE chat.messages SET deleted_at = now(), deleted_for_all = true, body = NULL WHERE id = :id',
                [':id' => $message],
            )->execute();
            $edits = fn(string $id): int => (int) $this->db->createCommand(
                'SELECT count(*) FROM chat.message_edits WHERE message_id = :id',
                [':id' => $id],
            )->queryScalar();
            $copies = fn(): int => (int) $this->db->createCommand(
                "SELECT (SELECT count(*) FROM realtime.outbox_events WHERE organization_id = :org AND payload::text LIKE '%synthetic-secret%')
                      + (SELECT count(*) FROM notifications.items WHERE organization_id = :org AND body LIKE '%synthetic-secret%')",
                [':org' => $org],
            )->queryScalar();
            $execute = ['--organization' => $org, '--execute' => true, '--confirm' => $org, '--limit' => '1'];
            $tester = new CommandTester($this->container->get(DeletedTextsCommand::class));
            self::assertSame(0, $tester->execute(['--organization' => $org]));
            self::assertStringContainsString('affected: 1', $tester->getDisplay());
            self::assertStringContainsString('edits: 1', $tester->getDisplay());
            foreach ([$org, $room, $message, $user['personId'], 'synthetic-secret'] as $private) {
                self::assertStringNotContainsString($private, $tester->getDisplay());
            }
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('blocked: 1', $tester->getDisplay());
            $tester = new CommandTester($this->approvedDeletedTextsCommand());
            self::assertSame(2, $tester->execute(['--organization' => $org, '--execute' => true]));
            self::assertSame(2, $tester->execute(['--confirm' => $other] + $execute));
            self::assertSame(2, $tester->execute(['--limit' => '1001'] + $execute));
            self::assertSame(0, $tester->execute(['--organization' => $other]));
            self::assertStringContainsString('affected: 0', $tester->getDisplay());
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('blocked: 1', $tester->getDisplay());
            $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_consents (granted_by_account_id, subject_person_id, granted_by_person_id,
                    purpose_code, consent_code, document_version, document_sha256, locale, source, granted_at, withdrawn_at)
                VALUES (:account, :person, :person, 'test.chat', 'test.chat', 'v1', decode(repeat('ab',32),'hex'),
                    'ru', 'test', '2000-01-01', '2000-01-02')
                SQL, [':account' => $user['accountId'], ':person' => $user['personId']])->execute();
            $holds = $this->container->get(LegalHoldService::class);
            $hold = $holds->create($actor, null, 'resource', null, 'chat.message', $message, 'test.hold');
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('blocked: 1', $tester->getDisplay());
            $holds->release($actor, $hold, 'test.release');
            $blocks = $this->container->get(ProcessingBlockService::class);
            $block = $blocks->createBlock($actor, $user['personId'], 'subject', null, null, null, 'test.block');
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('blocked: 1', $tester->getDisplay());
            $blocks->releaseBlock($actor, $block, 'test.release');
            self::assertSame(1, $edits($message));
            self::assertGreaterThan(0, $copies());
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('cleaned: 1', $tester->getDisplay());
            self::assertSame(0, $copies());
            self::assertSame(0, $edits($message));
            self::assertSame(1, $edits($reply));
            self::assertSame('retain-edited', $this->db->createCommand(
                'SELECT body FROM chat.messages WHERE id = :id',
                [':id' => $reply],
            )->queryScalar());
            self::assertSame(0, $tester->execute($execute));
            self::assertStringContainsString('affected: 0', $tester->getDisplay());
            self::assertSame(1, (int) $this->db->createCommand(
                "SELECT count(*) FROM core.audit_events WHERE resource_id = :id AND action = 'chat.deleted_text.cleaned'",
                [':id' => $message],
            )->queryScalar());
        } finally {
            $tx->rollBack();
        }
    }

    private function approvedDeletedTextsCommand(): DeletedTextsCommand
    {
        $di = $this->container;
        $policies = new RetentionPolicyRegistry([new RetentionPolicyDefinition('test.chat', 'withdrawal', null, 'delete', durationUnit: 'event_only')]);
        $purposes = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition('test.chat', 'consent', true, false, ['chat'], ['person'], 'test.chat', 'operator'),
        ], $di->get(DataCategoryRegistry::class), $policies);
        $holds = $di->get(LegalHoldService::class);
        $evaluator = new RetentionEvaluator(
            $purposes,
            $policies,
            $di->get(PrivacyDeadlinePolicy::class),
            $holds,
            new LawfulProcessingBasisResolver($purposes, $di->get(LawfulProcessingBasisContributorRegistry::class), $this->db),
            $di->get(RetentionDependencyContributorRegistry::class),
            $di->get(ClockInterface::class),
        );
        return new DeletedTextsCommand(new DeletedMessageCleanup(
            $this->db,
            $di->get(ChatMessagePrivacy::class),
            new ChatRetention($this->db, $purposes, $policies),
            $evaluator,
            $holds,
            $di->get(ProcessingBlockService::class),
            $di->get(AuditService::class),
        ));
    }

    public function testDeletingForEveryoneClearsEditHistoryPreviewsAndCopiesInReplay(): void
    {
        $org = $this->createOrg('edited');
        $author = $this->createMember($org, 'Author', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = (string) $this->chat->createRoom($author['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $id = (string) $this->chat->sendMessage($author['identity'], $org, $room, ['body' => 'secret-original'])['id'];
        $this->chat->editMessage($author['identity'], $org, $room, $id, 'secret-edited');
        $this->chat->sendMessage($peer['identity'], $org, $room, ['body' => 'Keep this reply', 'replyToId' => $id]);
        $countEdits = fn(): int => (int) $this->db->createCommand(
            'SELECT count(*) FROM chat.message_edits WHERE message_id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar();
        $copies = fn(): int => (int) $this->db->createCommand(
            "SELECT (SELECT count(*) FROM notifications.items WHERE organization_id = CAST(:org AS uuid) AND body LIKE '%secret-%')
                  + (SELECT count(*) FROM realtime.outbox_events WHERE organization_id = CAST(:org AS uuid) AND payload::text LIKE '%secret-%')",
            [':org' => $org],
        )->queryScalar();
        $this->chat->deleteMessage($peer['identity'], $org, $room, $id);
        self::assertSame(1, $countEdits());
        self::assertGreaterThan(0, $copies());
        $this->expectCallFailure(403, 'cannot_delete_for_all', fn() => $this->chat->deleteMessage($peer['identity'], $org, $room, $id, 'for_all'));
        $this->chat->deleteMessage($author['identity'], $org, $room, $id, 'for_all');
        self::assertSame(0, $countEdits());
        self::assertSame(0, $copies());
        $events = $this->realtime->sinceSeq($peer['accountId'], $peer['personId'], $org, 'room:' . $room, 0);
        self::assertContains('chat.message.deleted', array_column($events, 'eventType'));
        self::assertStringContainsString('Keep this reply', json_encode($events, JSON_THROW_ON_ERROR));
        $this->expectCallFailure(404, 'message_not_found', fn() => $this->chat->editMessage($author['identity'], $org, $room, $id, 'late'));
    }

    public function testRejoiningResetsOldPrivilegeButRetryKeepsAnActiveRole(): void
    {
        $org = $this->createOrg('rejoin');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        foreach (['moderator', 'readonly'] as $role) {
            $this->chat->updateMember($owner['identity'], $org, $room, $peer['personId'], $role);
            $this->chat->updateRoomPreferences($peer['identity'], $org, $room, ['archived' => true]);
            $cursor = $this->realtime->latestSeq($org);
            $this->chat->addMember($owner['identity'], $org, $room, $peer['personId']);
            $active = $this->chat->getRoom($peer['identity'], $org, $room);
            self::assertSame($role, $active['myRole']);
            self::assertNotNull($active['archivedAt']);
            self::assertSame($cursor, $this->realtime->latestSeq($org));
            $this->chat->removeMember($owner['identity'], $org, $room, $peer['personId']);
            $this->chat->addMember($owner['identity'], $org, $room, $peer['personId']);
            $rejoined = $this->chat->getRoom($peer['identity'], $org, $room);
            self::assertSame('member', $rejoined['myRole']);
            self::assertTrue($rejoined['canWrite']);
            self::assertNull($rejoined['archivedAt']);
        }
    }

    public function testRoomIsNotHeldByPeopleWhoLeftTheOrganization(): void
    {
        $org = $this->createOrg('abandoned-room');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Leaver', 'core.admin');
        $create = fn(string $type): string => (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => $type, 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $group = $create('group');
        // A direct room has no transferable ownership, so its creator may simply leave.
        self::assertTrue($this->chat->leaveRoom($owner['identity'], $org, $create('direct'))['left']);
        $close = fn(): array => $this->chat->deleteRoom($owner['identity'], $org, $group, true);
        $this->expectCallFailure(409, 'room_not_empty', $close);
        $this->db->createCommand(
            "UPDATE core.persons SET status='archived', archived_at=now() WHERE id=CAST(:person AS uuid)",
            [':person' => $peer['personId']],
        )->execute();
        // Losing access does not terminate an existing membership for room deletion.
        $this->expectCallFailure(409, 'room_not_empty', $close);
        $this->db->createCommand(
            "UPDATE core.persons SET status='active', archived_at=NULL WHERE id=CAST(:person AS uuid)",
            [':person' => $peer['personId']],
        )->execute();
        $other = $this->createOrg('other-room-tenant');
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (:org, :person)',
            [':org' => $other, ':person' => $peer['personId']],
        )->execute();
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'left', left_at = now()
             WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)",
            [':org' => $org, ':person' => $peer['personId']],
        )->execute();
        self::assertTrue($close()['deleted']);
    }

    private function assertOwnershipAudit(
        string $org,
        string $room,
        AuthenticatedIdentity $actor,
        string $previous,
        string $next,
        bool $recovery,
    ): void {
        $audit = $this->container->get(ListAuditEventsAction::class);
        $auth = $this->container->get(AuthenticationService::class);
        $read = static function (AuthenticatedIdentity $reader) use ($auth, $audit, $actor) {
            $identity = $auth->sessionIdentityFor($reader->accountId, (string) $reader->personId, $reader->sessionId);
            self::assertNotNull($identity);
            $request = (new \HttpSoft\Message\ServerRequest())
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity)
                ->withQueryParams(['action' => 'chat.room.ownership_transferred', 'actorAccountId' => $actor->accountId]);
            return $audit($request);
        };
        self::assertSame(403, $read($actor)->getStatusCode());
        $auditor = $this->createMember($org, 'Auditor', 'core.superadmin');
        $response = $read($auditor['identity']);
        self::assertSame(200, $response->getStatusCode());
        $stream = $response->getBody();
        self::assertInstanceOf(\Yiisoft\DataResponse\DataStream\DataStream::class, $stream);
        $items = $stream->getData()['data']['items'];
        self::assertCount(1, $items);
        $event = $items[0];
        self::assertSame('chat.room.ownership_transferred', $event['action']);
        self::assertSame($actor->accountId, $event['actorAccountId']);
        self::assertSame('chat.room', $event['resourceType']);
        self::assertSame($room, $event['resourceId']);
        $metadata = $event['metadata'];
        self::assertSame($org, $metadata['organizationId']);
        self::assertSame($next, $metadata['personId']);
        self::assertSame($previous, $metadata['previousOwnerPersonId'] ?? null);
        self::assertSame($recovery, $metadata['recovery'] ?? null);
        self::assertCount(4, $metadata);
    }

    public function testManualOwnershipRecoveryRequiresUnavailableOwnerAuthorizedActorAndActiveTarget(): void
    {
        $org = $this->createOrg('recover-owner');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $admin = $this->createMember($org, 'Room admin', 'core.member');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $teacher = $this->createMember($org, 'Teacher', 'education.teacher');
        $outside = $this->createMember($org, 'Non-member', 'core.admin');
        $foreign = $this->createMember($this->createOrg('foreign-room'), 'Other organization', 'core.admin');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$admin['personId'], $target['personId'], $teacher['personId']],
        ])['id'];
        $role = fn(string $role) => $this->db->createCommand(
            'UPDATE chat.members SET role = :role WHERE room_id = :room AND person_id = :admin',
            [':role' => $role, ':room' => $room, ':admin' => $admin['personId']],
        )->execute();
        $role('admin');
        $details = fn(array $member): array => $this->chat->getRoom($member['identity'], $org, $room);
        $recover = fn(array $member, string $id, string $version): array => $this->chat->transferOwnership(
            $member['identity'],
            $org,
            $room,
            $id,
            $version,
        );
        $setAccount = fn(array $member, string $status) => $this->db->createCommand(
            'UPDATE core.accounts SET status = :status, locked_until = NULL WHERE id = :account',
            [':account' => $member['accountId'], ':status' => $status],
        )->execute();
        self::assertArrayNotHasKey('ownershipRecoveryVersion', $details($admin));
        $this->db->createCommand(
            "UPDATE core.accounts SET locked_until = now() + interval '5 minutes' WHERE id = :account",
            [':account' => $owner['accountId']],
        )->execute();
        self::assertArrayNotHasKey('ownershipRecoveryVersion', $details($admin));
        $setAccount($owner, 'disabled');
        $roomData = $details($admin);
        $version = $roomData['ownershipRecoveryVersion'] ?? null;
        self::assertIsString($version);
        self::assertStringNotContainsString($owner['personId'], json_encode($roomData, JSON_THROW_ON_ERROR));
        self::assertArrayNotHasKey('ownershipRecoveryVersion', $details($teacher));
        $id = $target['personId'];
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $this->chat->transferOwnership($admin['identity'], $org, $room, $id));
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $recover($teacher, $id, $version));
        $this->expectCallFailure(403, 'organization_access_denied', fn() => $recover($foreign, $id, $version));
        $this->expectCallFailure(404, 'room_not_found', fn() => $recover($outside, $id, $version));
        $this->expectCallFailure(404, 'room_not_found', fn() => $recover($outside, $outside['personId'], $version));
        $this->expectCallFailure(404, 'member_not_found', fn() => $recover($admin, $outside['personId'], $version));
        $this->expectCallFailure(404, 'member_not_found', fn() => $recover($admin, $foreign['personId'], $version));
        $this->expectCallFailure(409, 'room_ownership_changed', fn() => $recover($admin, $id, str_repeat('0', 64)));
        $setAccount($target, 'disabled');
        $this->expectCallFailure(404, 'member_not_found', fn() => $recover($admin, $id, $version));
        $setAccount($target, 'active');
        $role('member');
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $recover($admin, $id, $version));
        $role('admin');
        $setAccount($owner, 'active');
        $this->expectCallFailure(409, 'room_ownership_changed', fn() => $recover($admin, $id, $version));
        self::assertSame('owner', $details($owner)['myRole']);
        $setAccount($owner, 'disabled');
        $this->chat->leaveRoom($teacher['identity'], $org, $room);
        $this->expectCallFailure(404, 'member_not_found', fn() => $recover($admin, $teacher['personId'], $version));
        $api = function (mixed $revision) use ($org, $room, $admin, $id) {
            $request = (new \HttpSoft\Message\ServerRequest(method: 'POST'))
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $admin['identity'])
                ->withHeader('X-Platform-Organization', $org)
                ->withParsedBody(['personId' => $id, 'ownershipRecoveryVersion' => $revision]);
            $route = new \Yiisoft\Router\CurrentRoute();
            $route->setRouteWithArguments(\Yiisoft\Router\Route::post('/transfer-ownership'), [
                'operation' => 'transfer_ownership', 'id' => $room,
            ]);
            return (new \App\Chat\Api\ChatAction())(
                $request,
                $route,
                $this->chat,
                $this->container->get(\App\Api\Shared\ResponseFactory::class),
                $this->container->get(\App\Core\Security\Application\RateLimiterInterface::class),
            );
        };
        self::assertSame(422, $api([])->getStatusCode());
        $response = $api($version);
        self::assertSame(200, $response->getStatusCode());
        $stream = $response->getBody();
        self::assertInstanceOf(\Yiisoft\DataResponse\DataStream\DataStream::class, $stream);
        self::assertSame(['roomId' => $room, 'ownerPersonId' => $id], $stream->getData()['data']);
        $this->expectCallFailure(409, 'room_ownership_changed', fn() => $recover($admin, $id, $version));
        self::assertArrayNotHasKey('ownershipRecoveryVersion', $details($admin));
        self::assertSame('admin', $details($admin)['myRole']);
        self::assertSame('owner', $details($target)['myRole']);
        $this->expectCallFailure(409, 'room_owner_required', fn() => $this->chat->leaveRoom($target['identity'], $org, $room));
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE resource_id = :room AND actor_account_id = :actor
                AND action = 'chat.room.ownership_transferred'",
            [':room' => $room, ':actor' => $admin['accountId']],
        )->queryScalar());
        self::assertSame([$id], $this->db->createCommand(
            "SELECT payload->>'personId' FROM realtime.outbox_events WHERE aggregate_id = :room AND event_type = 'chat.member.updated'",
            [':room' => $room],
        )->queryColumn());
        $update = $this->db->createCommand(
            "SELECT payload::text FROM realtime.outbox_events WHERE aggregate_id = :room AND event_type = 'chat.member.updated'",
            [':room' => $room],
        )->queryScalar();
        self::assertIsString($update);
        $publicData = [
            $details($target),
            $details($admin),
            $this->chat->listMessages($target['identity'], $org, $room),
            json_decode($update, true, flags: JSON_THROW_ON_ERROR),
        ];
        $public = json_encode($publicData, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($owner['personId'], $public);
        self::assertStringNotContainsString('previousOwnerPersonId', $public);
        self::assertStringNotContainsString('"recovery"', $public);
        $this->assertOwnershipAudit($org, $room, $admin['identity'], $owner['personId'], $id, true);
        $setAccount($owner, 'active');
        self::assertSame('member', $details($owner)['myRole']);
    }

    public function testDelegatedOwnershipUsesAnAssignedModeratorAndNeverTransfersToSelf(): void
    {
        $org = $this->createOrg('moderator-owner');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $moderator = $this->createMember($org, 'Delegate', 'core.member');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$moderator['personId'], $target['personId']],
        ])['id'];
        $this->chat->updateMember($owner['identity'], $org, $room, $moderator['personId'], 'moderator');
        $this->db->createCommand("UPDATE core.accounts SET disabled_at = now() WHERE id = :id", [
            ':id' => $owner['accountId'],
        ])->execute();
        $details = $this->chat->getRoom($moderator['identity'], $org, $room);
        $revision = $details['ownershipRecoveryVersion'] ?? null;
        self::assertIsString($revision);
        $transfer = fn(string $id) => $this->chat->transferOwnership($moderator['identity'], $org, $room, $id, $revision);
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $transfer($moderator['personId']));
        self::assertSame($target['personId'], $transfer($target['personId'])['ownerPersonId']);
        self::assertSame('moderator', $this->chat->getRoom($moderator['identity'], $org, $room)['myRole']);
    }

    public function testDelegatedOwnershipByOrganizationAdminDoesNotGrantRoomAccess(): void
    {
        $org = $this->createOrg('organization-owner');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $admin = $this->createMember($org, 'Administrator', 'core.admin');
        $teacher = $this->createMember($org, 'Teacher', 'education.teacher');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $outsider = $this->createMember($this->createOrg('another-admin'), 'Elsewhere', 'core.admin');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$target['personId']],
        ])['id'];
        $api = function (array $actor, ?array $body = null) use ($org, $room) {
            $request = (new \HttpSoft\Message\ServerRequest(method: $body === null ? 'GET' : 'POST'))
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $actor['identity'])
                ->withHeader('X-Platform-Organization', $org)
                ->withParsedBody($body);
            $route = new \Yiisoft\Router\CurrentRoute();
            $route->setRouteWithArguments($body === null ? \Yiisoft\Router\Route::get('/ownership-recovery') : \Yiisoft\Router\Route::post('/ownership-recovery'), [
                'operation' => $body === null ? 'recovery_version' : 'recover_ownership', 'id' => $room,
            ]);
            return (new \App\Chat\Api\ChatAction())(
                $request,
                $route,
                $this->chat,
                $this->container->get(\App\Api\Shared\ResponseFactory::class),
                $this->container->get(\App\Core\Security\Application\RateLimiterInterface::class),
            );
        };
        $access = fn() => $this->chat->getRoom($admin['identity'], $org, $room);
        $this->expectCallFailure(404, 'room_not_found', $access);
        self::assertSame(404, $api($admin)->getStatusCode());
        $this->db->createCommand("UPDATE core.accounts SET status = 'disabled' WHERE id = :id", [
            ':id' => $owner['accountId'],
        ])->execute();
        self::assertSame(403, $api($outsider)->getStatusCode());
        self::assertSame(403, $api($teacher)->getStatusCode());
        $preview = $api($admin);
        self::assertSame(200, $preview->getStatusCode());
        $stream = $preview->getBody();
        self::assertInstanceOf(\Yiisoft\DataResponse\DataStream\DataStream::class, $stream);
        $revision = $stream->getData()['data'];
        self::assertSame(['ownershipRecoveryVersion'], array_keys($revision));
        $body = ['personId' => $target['personId'], ...$revision];
        self::assertSame(422, $api($admin, ['personId' => $target['personId']])->getStatusCode());
        self::assertSame(403, $api($admin, ['personId' => $admin['personId'], ...$revision])->getStatusCode());
        self::assertSame(403, $api($outsider, $body)->getStatusCode());
        self::assertSame(403, $api($teacher, $body)->getStatusCode());
        self::assertSame(404, $api($admin, ['personId' => $teacher['personId'], ...$revision])->getStatusCode());
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "UPDATE core.account_roles SET expires_at = now() WHERE account_id = :id
                 AND role_id IN (SELECT id FROM core.roles WHERE code = 'core.admin')",
                [':id' => $admin['accountId']],
            )->execute();
            self::assertSame(403, $api($admin, $body)->getStatusCode());
        } finally {
            $transaction->rollBack();
        }
        $response = $api($admin, $body);
        self::assertSame(200, $response->getStatusCode());
        $result = $response->getBody();
        self::assertInstanceOf(\Yiisoft\DataResponse\DataStream\DataStream::class, $result);
        self::assertSame(['roomId' => $room, 'ownerPersonId' => $target['personId']], $result->getData()['data']);
        self::assertSame(409, $api($admin, $body)->getStatusCode());
        self::assertSame('owner', $this->chat->getRoom($target['identity'], $org, $room)['myRole']);
        $this->expectCallFailure(404, 'room_not_found', $access);
        self::assertFalse($this->authorizer->canSubscribe($admin['accountId'], $admin['personId'], $org, 'room:' . $room));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM chat.members WHERE room_id = :room AND person_id = :person',
            [':room' => $room, ':person' => $admin['personId']],
        )->queryScalar());
        $this->assertOwnershipAudit($org, $room, $admin['identity'], $owner['personId'], $target['personId'], true);
    }

    public function testRejoiningTheOrganizationDoesNotReopenAClosedRoomAfterOwnerRecovery(): void
    {
        $org = $this->createOrg('closed-after-recovery');
        $owner = $this->createMember($org, 'Former owner', 'core.admin');
        $admin = $this->createMember($org, 'Administrator', 'core.admin');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$target['personId']],
        ])['id'];
        self::assertNotNull($this->organizations->leave($org, $owner['personId']));
        $version = $this->chat->recoveryVersion($admin['identity'], $org, $room)['ownershipRecoveryVersion'];
        $this->chat->transferOwnership($admin['identity'], $org, $room, $target['personId'], $version, true);
        $message = $this->chat->sendMessage($target['identity'], $org, $room, ['body' => 'After departure']);
        self::assertTrue($this->chat->deleteRoom($target['identity'], $org, $room, true)['deleted']);
        self::assertNotNull($this->organizations->addMember($org, $owner['personId']));

        self::assertSame([], $this->authorizer->visibleMessageIds($org, $owner['personId'], $room, [$message['id']]));
        self::assertSame([], $this->chat->searchMessages($owner['identity'], $org, 'departure', $room)['items']);
        $this->expectCallFailure(404, 'room_not_found', fn() => $this->chat->listMessages($owner['identity'], $org, $room));
        $this->expectCallFailure(404, 'room_not_found', fn() => $this->chat->getRoom($owner['identity'], $org, $room));
        self::assertSame([], $this->chat->listRooms($owner['identity'], $org, ['tab' => 'archived'])['items']);
        self::assertFalse($this->authorizer->canSubscribe($owner['accountId'], $owner['personId'], $org, 'room:' . $room));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM chat.messages WHERE room_id = :room',
            [':room' => $room],
        )->queryScalar());
    }

    public function testLastOwnerMustTransferBeforeLeavingAndCannotBypassViaSelfRemoval(): void
    {
        $org = $this->createOrg('ownership');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $other = $this->createMember($org, 'Non-member', 'core.admin');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $this->expectCallFailure(
            409,
            'room_owner_required',
            fn() => $this->chat->leaveRoom($owner['identity'], $org, $room),
        );
        $this->expectCallFailure(
            409,
            'room_owner_required',
            fn() => $this->chat->removeMember($owner['identity'], $org, $room, $owner['personId']),
        );
        $this->expectCallFailure(
            409,
            'room_not_empty',
            fn() => $this->chat->deleteRoom($owner['identity'], $org, $room, true),
        );
        $transfer = fn(array $actor, string $target) => $this->chat->transferOwnership($actor['identity'], $org, $room, $target);
        $this->expectCallFailure(422, 'invalid_uuid', fn() => $transfer($owner, ''));
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $transfer($peer, $owner['personId']));
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $transfer($owner, $owner['personId']));
        $this->expectCallFailure(404, 'member_not_found', fn() => $transfer($owner, $other['personId']));
        $this->chat->updateMember($owner['identity'], $org, $room, $peer['personId'], 'readonly');
        $transfer($owner, $peer['personId']);
        $details = $this->chat->getRoom($peer['identity'], $org, $room);
        self::assertSame('owner', $details['myRole']);
        self::assertTrue($details['canWrite']);
        self::assertSame('member', $this->chat->getRoom($owner['identity'], $org, $room)['myRole']);
        $this->expectCallFailure(403, 'cannot_update_member', fn() => $transfer($owner, $peer['personId']));
        self::assertTrue($this->chat->leaveRoom($owner['identity'], $org, $room)['left']);
        $this->expectCallFailure(404, 'member_not_found', fn() => $transfer($peer, $owner['personId']));
        $this->expectCallFailure(409, 'room_owner_required', fn() => $this->chat->leaveRoom($peer['identity'], $org, $room));
        $this->expectCallFailure(
            422,
            'confirmation_required',
            fn() => $this->chat->deleteRoom($peer['identity'], $org, $room, false),
        );
        self::assertTrue($this->chat->deleteRoom($peer['identity'], $org, $room, true)['deleted']);
        $this->assertOwnershipAudit($org, $room, $owner['identity'], $owner['personId'], $peer['personId'], false);
        self::assertSame(2, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE resource_id = :id
               AND action IN ('chat.room.ownership_transferred', 'chat.room.deleted')",
            [':id' => $room],
        )->queryScalar());
        $this->expectCallFailure(404, 'room_not_found', fn() => $this->chat->getRoom($peer['identity'], $org, $room));
        self::assertFalse($this->authorizer->canSubscribe($peer['accountId'], $peer['personId'], $org, 'room:' . $room));
    }

    public function testReadonlyMemberCannotEditOrReactUntilWriteAccessIsRestored(): void
    {
        $org = $this->createOrg('readonly');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $id = (string) $this->chat->sendMessage($peer['identity'], $org, $room, ['body' => 'original'])['id'];
        $this->chat->updateMember($owner['identity'], $org, $room, $peer['personId'], 'readonly');
        $edit = fn(): array => $this->chat->editMessage($peer['identity'], $org, $room, $id, 'changed');
        $react = fn(): array => $this->chat->toggleReaction($peer['identity'], $org, $room, $id, '👍');
        $this->expectCallFailure(403, 'room_read_only', $edit);
        $this->expectCallFailure(403, 'room_read_only', $react);
        $this->chat->updateMember($owner['identity'], $org, $room, $peer['personId'], 'member');
        self::assertSame('changed', $edit()['body']);
        self::assertTrue($react()['reacted']);
        $this->chat->deleteMessage($peer['identity'], $org, $room, $id);
        $this->expectCallFailure(404, 'message_not_found', $react);
        $this->chat->removeMember($owner['identity'], $org, $room, $peer['personId']);
        $this->expectCallFailure(404, 'room_not_found', $edit);
        $this->expectCallFailure(404, 'room_not_found', $react);
    }

    public function testReconnectRescansTheChannelForCommitsBelowCursor(): void
    {
        $org = $this->createOrg('late-commit');
        $member = $this->createMember($org, 'Reconnect', 'core.admin');
        $channel = 'user:' . $member['personId'];
        $other = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer()->get(RealtimeService::class);
        $tx = $this->db->beginTransaction();
        try {
            $late = $this->realtime->publish($org, $channel, 'test.late', []);
            $other->publish($org, $channel, 'test.hidden', [], targetPersonIds: [$org]);
            $cursor = $other->publish($org, $channel, 'test.cursor', []);
            $first = $other->sinceSeq($member['accountId'], $member['personId'], $org, $channel, 0);
            self::assertSame([$cursor->eventId], array_column($first, 'eventId'));
            $tx->commit();
        } catch (\Throwable $error) {
            $tx->rollBack();
            throw $error;
        }
        $new = $this->realtime->publish($org, $channel, 'test.new', []);
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        try {
            $subscribe = new ReflectionMethod(WebSocketServer::class, 'handleJsonCommand');
            $subscribe->invoke($server, (int) $serverSock, json_encode([
                'type' => 'subscribe', 'channel' => $channel, 'sinceSeq' => $cursor->seq,
            ], JSON_THROW_ON_ERROR));
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringContainsString($late->eventId, $raw);
            self::assertStringNotContainsString('test.hidden', $raw);
            self::assertStringContainsString($new->eventId, $raw);
            $next = $this->realtime->sinceSeq($member['accountId'], $member['personId'], $org, $channel, $cursor->seq);
            self::assertSame([$new->eventId], array_column($next, 'eventId'));
        } finally {
            fclose($serverSock);
            fclose($clientSock);
        }
    }

    public function testReconnectWithAnErasedCursorDoesNotReplayTheWholeHistory(): void
    {
        $org = $this->createOrg('erased-cursor');
        $member = $this->createMember($org, 'Reconnect', 'core.admin');
        $channel = 'user:' . $member['personId'];
        [$old, $late, $before, $cursor, $new] = array_map(
            fn(string $type) => $this->realtime->publish($org, $channel, $type, []),
            ['test.old', 'test.late', 'test.before', 'test.cursor', 'test.new'],
        );
        foreach ([[$old, '5 days', '5 days'], [$late, '3 days', '0 days'], [$before, '2 days', '2 days']] as [$event, $created, $sent]) {
            $this->db->createCommand(
                'UPDATE realtime.outbox_events SET created_at = now() - CAST(:created AS interval),
                    dispatched_at = now() - CAST(:sent AS interval) WHERE seq = :seq',
                [':created' => $created, ':sent' => $sent, ':seq' => $event->seq],
            )->execute();
        }
        $this->db->createCommand('DELETE FROM realtime.outbox_events WHERE seq = :seq', [':seq' => $cursor->seq])->execute();
        self::assertSame([$late->eventId, $before->eventId, $new->eventId], array_column($this->realtime->sinceSeq(
            $member['accountId'],
            $member['personId'],
            $org,
            $channel,
            0,
            resumeSeq: $cursor->seq,
        ), 'eventId'));
    }

    public function testReconnectRecoversACommitBeforeHundredsOfAlreadyDeliveredEvents(): void
    {
        $org = $this->createOrg('delayed-dispatch');
        $member = $this->createMember($org, 'Reconnect', 'core.admin');
        $channel = 'user:' . $member['personId'];
        $other = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer()->get(RealtimeService::class);
        $tx = $this->db->beginTransaction();
        try {
            $late = $this->realtime->publish($org, $channel, 'test.late', []);
            $pending = $this->realtime->publish($org, $channel, 'test.pending', []);
            $other->publishBatch(array_fill(0, 600, [
                'organizationId' => $org, 'channel' => $channel, 'eventType' => 'test.earlier', 'payload' => [],
            ]));
            $cursor = $other->publish($org, $channel, 'test.cursor', []);
            $tx->commit();
        } catch (\Throwable $error) {
            $tx->rollBack();
            throw $error;
        }
        // One late commit already reached Redis during the disconnect. The other still awaits the relay.
        self::assertSame(1, $this->realtime->tryPushEvents([$late]));
        $new = $this->realtime->publish($org, $channel, 'test.next', []);
        $replay = $this->realtime->sinceSeq(
            $member['accountId'],
            $member['personId'],
            $org,
            $channel,
            0,
            resumeSeq: $cursor->seq,
        );
        self::assertSame([$late->eventId, $pending->eventId, $cursor->eventId, $new->eventId], array_column($replay, 'eventId'));
        $next = $this->realtime->sinceSeq(
            $member['accountId'],
            $member['personId'],
            $org,
            $channel,
            $pending->seq,
            resumeSeq: $cursor->seq,
        );
        self::assertSame([$cursor->eventId, $new->eventId], array_column($next, 'eventId'));
    }

    public function testReconnectUsesActualDispatchTimeEvenWhenRelayAndCursorTransactionsStartedEarlier(): void
    {
        $org = $this->createOrg('early-relay');
        $member = $this->createMember($org, 'Early relay', 'core.admin');
        $channel = 'user:' . $member['personId'];
        $publisher = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer();
        $relay = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer();
        $relayDb = $relay->get(ConnectionInterface::class);
        $relayTx = $relayDb->beginTransaction();
        try {
            $relayStart = $relayDb->createCommand('SELECT now()::text')->queryScalar();
            $cursorTx = $publisher->get(ConnectionInterface::class)->beginTransaction();
            $lateTx = $this->db->beginTransaction();
            try {
                $late = $this->realtime->publish($org, $channel, 'test.late', []);
                $cursor = $publisher->get(RealtimeService::class)->publish($org, $channel, 'test.cursor', []);
                $cursorTx->commit();
                $lateTx->commit();
            } finally {
                if ($cursorTx->isActive()) {
                    $cursorTx->rollBack();
                }
                if ($lateTx->isActive()) {
                    $lateTx->rollBack();
                }
            }
            self::assertSame(1, $relay->get(RealtimeService::class)->tryPushEvents([$late]));
            self::assertTrue((bool) $relayDb->createCommand(
                'SELECT dispatched_at > CAST(:started AS timestamptz) FROM realtime.outbox_events WHERE seq = :seq',
                [':started' => $relayStart, ':seq' => $late->seq],
            )->queryScalar());
            $relayTx->commit();
        } finally {
            if ($relayTx->isActive()) {
                $relayTx->rollBack();
            }
        }
        $replay = $this->realtime->sinceSeq(
            $member['accountId'],
            $member['personId'],
            $org,
            $channel,
            0,
            resumeSeq: $cursor->seq,
        );
        self::assertSame([$late->eventId, $cursor->eventId], array_column($replay, 'eventId'));
    }

    public function testSingleAndBatchNotificationsPreserveTheSameContentAndDeduplicationRules(): void
    {
        $org = $this->createOrg('notices');
        $member = $this->createMember($org, 'Recipient', 'core.admin');
        $person = $member['personId'];
        $title = str_repeat('Ж', 265);
        $group = str_repeat('Я', 180);
        $one = $this->notifications->notify(
            $org,
            $person,
            new NotificationRequest(
                'invalid',
                'storage_file_conflict',
                $title,
                'body',
                resourceType: 'storage.file',
                resourceId: $org,
                resourcePath: '/drive',
                eventKey: 'one',
                priority: 'invalid',
                payload: ['version' => 2],
                accountId: $member['accountId'],
                groupKey: $group,
            ),
        );
        self::assertIsArray($one);
        $events = $this->notifications->notifyBatch(
            $org,
            [$person, $person],
            new NotificationRequest(
                'invalid',
                'storage_file_conflict',
                $title,
                'body',
                resourceType: 'storage.file',
                resourceId: $org,
                resourcePath: '/drive',
                eventKey: 'batch',
                priority: 'invalid',
                payload: ['version' => 2],
                accountId: $member['accountId'],
                groupKey: $group,
            ),
        );
        self::assertCount(1, $events);
        self::assertNull($this->notifications->notify(
            $org,
            $person,
            new NotificationRequest(
                'storage',
                'storage_file_conflict',
                'duplicate',
                eventKey: 'batch',
            ),
        ));
        $rows = $this->db->createCommand(
            "SELECT account_id::text AS account, category, kind, title, body, group_key, priority,
                    resource_type, resource_id::text, resource_path, payload->>'version' AS version
             FROM notifications.items WHERE organization_id = CAST(:org AS uuid)
               AND person_id = CAST(:person AS uuid) AND event_key IN ('one', 'batch')",
            [':org' => $org, ':person' => $person],
        )->queryAll();
        self::assertSame(array_fill(0, 2, [
            'account' => $member['accountId'], 'category' => 'storage', 'kind' => 'storage_file_conflict',
            'title' => str_repeat('Ж', 255), 'body' => 'body', 'group_key' => str_repeat('Я', 160),
            'priority' => 'high', 'resource_type' => 'storage.file', 'resource_id' => $org,
            'resource_path' => '/drive', 'version' => '2',
        ]), $rows);
    }

    public function testEmailOutboxFailureDoesNotAbortNotificationOrParentTransaction(): void
    {
        $org = $this->createOrg('email');
        $member = $this->createMember($org, 'Recipient', 'core.admin');
        $other = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer()->get(ConnectionInterface::class);
        $previousBase = getenv('NOTIFICATIONS_EMAIL_LINK_BASE');
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE=https://platform.test');
        $outer = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "UPDATE core.accounts SET locale = 'ru-RU' WHERE id = CAST(:account AS uuid)",
                [':account' => $member['accountId']],
            )->execute();
            $this->db->createCommand(
                "INSERT INTO core.auth_identifiers (account_id, identifier_type, value, normalized_value, is_primary, can_login, can_recover, verified_at)
                 VALUES (CAST(:account AS uuid), 'email', 'rollback@example.test', 'rollback@example.test', true, true, true, now())",
                [':account' => $member['accountId']],
            )->execute();
            $this->db->createCommand(
                "INSERT INTO notifications.preferences (account_id, organization_id, category, in_app, realtime, web_push, email, sound)
                 VALUES (CAST(:account AS uuid), CAST(:org AS uuid), 'homework', true, true, false, true, false)",
                [':account' => $member['accountId'], ':org' => $org],
            )->execute();
            $this->db->createCommand("SET LOCAL lock_timeout = '100ms'")->execute();
            $notify = fn(string $key): ?array => $this->notifications->notify(
                $org,
                $member['personId'],
                new NotificationRequest(
                    'homework',
                    'homework_published',
                    'Algebra',
                    eventKey: $key,
                    accountId: $member['accountId'],
                ),
            );
            $lock = $other->beginTransaction();
            try {
                $other->createCommand('LOCK TABLE core.outbox_events IN SHARE MODE NOWAIT')->execute();
                $during = $notify('mail:during');
                self::assertIsArray($during);
            } finally {
                $lock->rollBack();
            }
            $after = $notify('mail:after');
            self::assertIsArray($after);
            self::assertSame(2, (int) $this->db->createCommand(
                'SELECT count(*) FROM notifications.items WHERE organization_id = CAST(:org AS uuid)',
                [':org' => $org],
            )->queryScalar());
            self::assertSame([$after['id']], $this->db->createCommand(
                "SELECT aggregate_id FROM core.outbox_events WHERE event_type = 'communication.email.requested'
                 AND aggregate_id IN (:during, :after)",
                [':during' => $during['id'], ':after' => $after['id']],
            )->queryColumn());
            self::assertSame(['title' => 'Опубликовано домашнее задание', 'body' => 'Algebra'], $this->db->createCommand(
                "SELECT payload #>> '{variables,title}' AS title, payload #>> '{variables,body}' AS body
                 FROM core.outbox_events WHERE aggregate_id = :id",
                [':id' => $after['id']],
            )->queryOne());
        } finally {
            $outer->rollBack();
            putenv($previousBase === false ? 'NOTIFICATIONS_EMAIL_LINK_BASE' : 'NOTIFICATIONS_EMAIL_LINK_BASE=' . $previousBase);
        }
    }

    public function testChatAttachmentMetadataRequiresAReadyAssetInTheRoomOrganization(): void
    {
        $org = $this->createOrg('attachments');
        $owner = $this->createMember($org, 'Uploader', 'core.admin');
        $peer = $this->createMember($org, 'Reader', 'core.admin');
        $foreign = $this->createOrg('attachments-other');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$peer['personId']],
        ])['id'];
        $tx = $this->db->beginTransaction();
        try {
            $asset = (string) $this->db->createCommand(
                "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                   original_mime, size_bytes, sha256, storage_key, status)
                 VALUES (CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'image',
                   'Example.png', 'image/png', 10, repeat('5',64), uuidv7(), 'READY') RETURNING id::text",
                [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId']],
            )->queryScalar();
            $input = ['kind' => 'image', 'mediaAssetId' => $asset];
            $send = fn(): array => $this->chat->sendMessage($owner['identity'], $org, $room, $input);
            $sent = $send();
            self::assertSame('Example.png', $sent['media']['name']);
            $read = fn(): array => $this->chat->listMessages($peer['identity'], $org, $room)['items'][0];
            self::assertSame($sent['media'], $read()['media']);
            $this->expectCallFailure(403, 'media_asset_unavailable', fn() => $this->chat->sendMessage($peer['identity'], $org, $room, $input));
            $this->db->createCommand(
                'UPDATE media.assets SET deleted_at = now() WHERE id = CAST(:asset AS uuid)',
                [':asset' => $asset],
            )->execute();
            self::assertNull($read()['media']);
            $this->expectCallFailure(403, 'media_asset_unavailable', $send);
            $this->db->createCommand(
                'UPDATE media.assets SET organization_id = CAST(:foreign AS uuid), deleted_at = NULL WHERE id = CAST(:asset AS uuid)',
                [':asset' => $asset, ':foreign' => $foreign],
            )->execute();
            self::assertNull($read()['media']);
            $this->expectCallFailure(403, 'media_asset_unavailable', $send);
        } finally {
            $tx->rollBack();
        }
    }

    public function testRoomReadNotificationCursorDoesNotConsumeLaterOrHiddenMessages(): void
    {
        $org = $this->createOrg('notices');
        $sender = $this->createMember($org, 'Sender', 'core.admin');
        $reader = $this->createMember($org, 'Reader', 'core.admin');
        $room = (string) $this->chat->createRoom($sender['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$reader['personId']],
        ])['id'];
        $send = fn(string $body): string => (string) $this->chat->sendMessage($sender['identity'], $org, $room, ['body' => $body])['id'];
        $hidden = $send('hidden');
        $seen = $send('seen');
        $new = $send('new');
        $this->chat->deleteMessage($reader['identity'], $org, $room, $hidden);
        $this->chat->markRead($reader['identity'], $org, $room, $seen);
        $readIds = fn(): array => $this->db->createCommand(
            'SELECT message_id::text FROM notifications.items
             WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid) AND read_at IS NOT NULL',
            [':org' => $org, ':person' => $reader['personId']],
        )->queryColumn();
        self::assertSame([$seen], $readIds());
        $this->chat->markRead($reader['identity'], $org, $room, $new);
        self::assertEqualsCanonicalizing([$new, $seen], $readIds());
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

        $channel = 'room:' . $room;
        $cursor = $this->realtime->latestSeq($org);
        $otherRoom = (string) $this->chat->createRoom($sender['identity'], $org, [
            'roomType' => 'group', 'title' => 'Other conversation',
        ])['id'];
        $otherMessage = $this->chat->sendMessage($sender['identity'], $org, $otherRoom, ['body' => 'Other room']);
        foreach ([$sent['id'], $otherMessage['id'], 'invalid'] as $hidden) {
            $this->realtime->publish($org, $channel, 'chat.message.updated', ['roomId' => $room], aggregateId: $hidden);
        }
        $visible = $this->chat->sendMessage($sender['identity'], $org, $room, ['body' => 'Visible after hidden messages']);
        $page = $this->realtime->sinceSeq($reader['accountId'], $reader['personId'], $org, $channel, $cursor, 1);
        self::assertSame([$visible['id']], array_column($page, 'aggregateId'));
    }

    public function testChatOrganizationsIgnoreFormerRoomAndRevokedChatPermission(): void
    {
        $first = $this->createOrg('a-first');
        $second = $this->createOrg('b-room');
        $member = $this->createMember($first, 'Chat Discovery', 'core.member');
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:org AS uuid), CAST(:person AS uuid))',
            [':org' => $second, ':person' => $member['personId']],
        )->execute();
        $room = $this->chat->createRoom($member['identity'], $second, [
            'roomType' => 'group',
            'title' => 'Chat discovery group',
            'memberPersonIds' => [],
        ]);
        $roomId = (string) $room['id'];
        $ids = fn(): array => array_column($this->chat->myOrganizations($member['identity'], $roomId)['items'], 'id');
        self::assertSame([$second, $first], $ids());
        $this->db->createCommand(
            'DELETE FROM core.organization_memberships WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)',
            [':org' => $second, ':person' => $member['personId']],
        )->execute();
        self::assertSame([$first], $ids());
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id = CAST(:id AS uuid)', [':id' => $member['accountId']])->execute();
        self::assertFalse($this->authorizer->canConnect($member['accountId'], $member['personId'], $member['sessionId'], $first));
        try {
            $ids();
            self::fail('Chat discovery must honor the latest chat.use decision.');
        } catch (HttpError $e) {
            self::assertSame(403, $e->status);
        }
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
        $this->linkStudentAccount($orgId, $sid, $student);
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

        // Verify batch mget presence for people who share it
        foreach ([$teacher, $student] as $member) {
            $this->db->createCommand(
                "INSERT INTO core.account_settings (account_id, settings, schema_version)
                 VALUES (CAST(:account AS uuid), '{\"privacy\":{\"show_online_status\":true}}'::jsonb, 2)",
                [':account' => $member['accountId']],
            )->execute();
        }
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

    /** @param list<string> $personIds */
    private function contactAccounts(array $personIds): void
    {
        array_push($this->bulkPersonIds, ...$personIds);
        $this->db->createCommand(
            "WITH accounts AS (
                INSERT INTO core.accounts (person_id, account_type, status, label)
                SELECT person_id::uuid, 'human', 'active', 'Directory fixture'
                FROM jsonb_array_elements_text(CAST(:ids AS jsonb)) AS ids(person_id)
                RETURNING id
             )
             INSERT INTO core.account_roles(account_id, role_id)
             SELECT a.id, r.id FROM accounts a CROSS JOIN core.roles r WHERE r.code = 'core.member'",
            [':ids' => json_encode($personIds, JSON_THROW_ON_ERROR)],
        )->execute();
    }

    private function createContactMembers(string $org, int $count): void
    {
        $ids = $this->db->createCommand(
            "WITH inserted AS (
                INSERT INTO core.persons (given_name, family_name, display_name)
                SELECT 'Массовый', 'Контакт', 'Массовый Контакт' FROM generate_series(1, CAST(:count AS integer))
                RETURNING id
             )
             INSERT INTO core.organization_memberships (organization_id, person_id)
             SELECT CAST(:org AS uuid), inserted.id FROM inserted
             RETURNING person_id::text",
            [':org' => $org, ':count' => $count],
        )->queryColumn();
        $this->contactAccounts(array_values(array_map(static fn(mixed $id): string => (string) $id, $ids)));
    }

    public function testGeneratedRoomNamesUseTheCreatorLocaleAndNotificationsKeepTheStoredTitle(): void
    {
        foreach (['en-US' => ['Organization channel', 'Direct chat'], 'ru-RU' => ['Канал организации', 'Личный чат']] as $locale => $titles) {
            $org = $this->createOrg('room-title');
            $owner = $this->createMember($org, 'Owner', 'core.admin', $locale);
            $peer = $this->createMember($org, 'Peer', 'core.admin', $locale === 'en-US' ? 'ru-RU' : 'en-US');
            foreach (['organization' => $titles[0], 'direct' => $titles[1], 'group' => 'New message'] as $type => $expected) {
                $room = $this->chat->createRoom($owner['identity'], $org, [
                    'roomType' => $type, 'memberPersonIds' => [$peer['personId']],
                    'title' => $type === 'group' ? $expected : '',
                ]);
                self::assertSame($expected, $this->db->createCommand(
                    'SELECT title FROM chat.rooms WHERE id = :id',
                    [':id' => $room['id']],
                )->queryScalar());
                $message = $this->chat->sendMessage($owner['identity'], $org, $room['id'], ['body' => 'Hello']);
                self::assertSame($expected, $this->db->createCommand(
                    'SELECT title FROM notifications.items WHERE message_id = :id AND person_id = :peer',
                    [':id' => $message['id'], ':peer' => $peer['personId']],
                )->queryScalar());
            }
        }
    }

    public function testMissingRoomDoesNotPublishOrBlockSubsequentMessages(): void
    {
        $org = $this->createOrg('missing-room');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $send = fn(string $room) => $this->chat->sendMessage($owner['identity'], $org, $room, ['body' => 'Hello', 'clientKey' => 'repeat']);
        $this->expectCallFailure(404, 'room_not_found', fn() => $send($org));
        $this->expectCallFailure(404, 'room_not_found', fn() => $send($org));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM realtime.outbox_events WHERE organization_id = :org',
            [':org' => $org],
        )->queryScalar());
        $room = $this->chat->createRoom($owner['identity'], $org, ['roomType' => 'direct', 'recipientPersonId' => $peer['personId']]);
        self::assertSame($send($room['id'])['id'], $send($room['id'])['id']);
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM notifications.items WHERE organization_id = :org',
            [':org' => $org],
        )->queryScalar());
    }

    public function testOrganizationRoomIncludesAllEligibleContactsAcrossBatches(): void
    {
        $org = $this->createOrg('channel');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $this->createContactMembers($org, 521);
        $ineligible = $this->createMember($org, 'Removed', 'core.member');
        $this->db->createCommand(
            'DELETE FROM core.account_roles WHERE account_id = CAST(:id AS uuid)',
            [':id' => $ineligible['accountId']],
        )->execute();
        $input = ['roomType' => 'organization', 'includeAllOrgMembers' => true, 'clientKey' => 'whole-org'];
        $room = $this->chat->createRoom($owner['identity'], $org, $input);
        self::assertSame($room['id'], $this->chat->createRoom($owner['identity'], $org, $input)['id']);
        $expected = [$owner['personId'], ...$this->bulkPersonIds];
        self::assertEqualsCanonicalizing($expected, array_column($room['members'], 'personId'));
        $channels = $this->db->createCommand(
            "SELECT channel FROM realtime.outbox_events
             WHERE organization_id = CAST(:org AS uuid) AND event_type = 'chat.room.created'",
            [':org' => $org],
        )->queryColumn();
        self::assertEqualsCanonicalizing(array_map(static fn(string $id): string => 'user:' . $id, $expected), $channels);
    }

    public function testContactPaginationScalesToTenThousandMembers(): void
    {
        $org = $this->createOrg('contacts-10k');
        $actor = $this->createMember($org, 'Scale Actor', 'core.admin');
        $this->createContactMembers($org, 10000);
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
        $this->contactAccounts([$personId]);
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

    /**
     * @param list<array{0:string,1:string,2:string,3?:string,4?:string}> $operations
     * @return list<array{id?:string,error?:string}>
     */
    private function raceRooms(string $orgId, array $operations): array
    {
        $startAt = (int) (microtime(true) * 1_000_000) + 1_500_000;
        $workers = [];
        foreach ($operations as $operation) {
            $pipes = [];
            $process = proc_open(
                [
                    PHP_BINARY,
                    dirname(__DIR__) . '/Support/chat-direct-room-race-worker.php',
                    $orgId,
                    (string) $startAt,
                    ...$operation,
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

    public function testConcurrentOwnershipRecoveryAfterOrganizationDepartureHasOneWinner(): void
    {
        $org = $this->createOrg('owner-race');
        $owner = $this->createMember($org, 'Former member', 'core.admin');
        $one = $this->createMember($org, 'Admin one', 'core.member');
        $two = $this->createMember($org, 'Admin two', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$one['personId'], $two['personId']],
        ])['id'];
        $this->db->createCommand("UPDATE chat.members SET role = 'admin' WHERE room_id = :room AND role = 'member'", [
            ':room' => $room,
        ])->execute();
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'left', left_at = now()
             WHERE organization_id = :org AND person_id = :owner",
            [':org' => $org, ':owner' => $owner['personId']],
        )->execute();
        $operations = [];
        foreach ([[$one, $two], [$two, $one]] as [$admin, $target]) {
            $details = $this->chat->getRoom($admin['identity'], $org, $room);
            $revision = $details['ownershipRecoveryVersion'] ?? null;
            self::assertIsString($revision);
            $operations[] = [$admin['personId'], $admin['accountId'], $target['personId'], $room, $revision];
        }
        $results = $this->raceRooms($org, $operations);
        $winners = array_column($results, 'id');
        self::assertCount(1, $winners);
        self::assertContains($winners[0], [$one['personId'], $two['personId']]);
        self::assertSame(['room_ownership_changed'], array_column($results, 'error'));
        self::assertSame($winners, $this->db->createCommand(
            "SELECT person_id FROM chat.members WHERE room_id = :room AND role = 'owner'",
            [':room' => $room],
        )->queryColumn());
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE resource_id = :room AND action = 'chat.room.ownership_transferred'",
            [':room' => $room],
        )->queryScalar());
    }

    /** Start a transfer in another process and return once it finishes or waits for a lock held by this connection. */
    private function startTransfer(string $org, array $actor, string $target, string $room, ?string $version): array
    {
        $pipes = [];
        $process = proc_open(
            [PHP_BINARY, dirname(__DIR__) . '/Support/chat-direct-room-race-worker.php', $org, '0',
                $actor['personId'], $actor['accountId'], $target, $room, ...($version === null ? [] : [$version])],
            [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']],
            $pipes,
        );
        self::assertIsResource($process);
        fclose($pipes[0]);
        for ($attempt = 0; $attempt < 300; ++$attempt) {
            if ($this->db->createCommand(
                'SELECT EXISTS (SELECT 1 FROM pg_locks WHERE NOT granted AND pg_backend_pid() = ANY(pg_blocking_pids(pid)))',
            )->queryScalar() === true || !proc_get_status($process)['running']) {
                return [$process, $pipes];
            }
            usleep(20_000);
        }
        proc_terminate($process);
        throw new RuntimeException('The transfer neither finished nor waited.');
    }

    /** @return array{id?:string,error?:string} */
    private function transferResult(array $worker): array
    {
        [$process, $pipes] = $worker;
        $output = (string) stream_get_contents($pipes[1]);
        $errors = (string) stream_get_contents($pipes[2]);
        fclose($pipes[1]);
        fclose($pipes[2]);
        proc_close($process);
        self::assertSame('', $errors);
        return json_decode($output, true, flags: JSON_THROW_ON_ERROR);
    }

    public function testRecoveryAndErasureOfTheOwnerNeverDeadlock(): void
    {
        $org = $this->createOrg('recovery-erasure');
        $owner = $this->createMember($org, 'Disabled owner', 'core.admin');
        $moderator = $this->createMember($org, 'Moderator', 'core.member');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$moderator['personId'], $target['personId']],
        ])['id'];
        $this->chat->updateMember($owner['identity'], $org, $room, $moderator['personId'], 'moderator');
        $this->db->createCommand("UPDATE core.accounts SET status = 'disabled' WHERE id = :id", [':id' => $owner['accountId']])->execute();
        $version = $this->chat->getRoom($moderator['identity'], $org, $room)['ownershipRecoveryVersion'] ?? null;
        self::assertIsString($version);
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('chat.account', 'delete');
        self::assertNotNull($handler);

        $erasure = $this->db->beginTransaction();
        try {
            // ErasureExecutor locks the subject before running the handler that locks their rooms.
            $this->db->createCommand('SELECT id FROM core.persons WHERE id = :id FOR UPDATE', [':id' => $owner['personId']])->queryScalar();
            $item = $this->erasureItem($owner, 'chat.account');
            $worker = $this->startTransfer($org, $moderator, $target['personId'], $room, $version);
            try {
                $handler->execute($owner['personId'], $owner['personId'], 'delete', $item);
                self::fail('Erasure must wait for a new owner.');
            } catch (\DomainException $e) {
                self::assertSame('Chat room ownership must be resolved before erasure.', $e->getMessage());
            }
        } finally {
            $erasure->rollBack();
        }
        self::assertSame(['id' => $target['personId']], $this->transferResult($worker));
        self::assertSame([$target['personId']], $this->db->createCommand(
            "SELECT person_id::text FROM chat.members WHERE room_id = :room AND role = 'owner'",
            [':room' => $room],
        )->queryColumn());
    }

    public function testRecoveryWaitingForARoomDoesNotBlockReferencesToItsPeople(): void
    {
        $org = $this->createOrg('recovery-reference');
        $owner = $this->createMember($org, 'Disabled owner', 'core.admin');
        $moderator = $this->createMember($org, 'Moderator', 'core.member');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$moderator['personId'], $target['personId']],
        ])['id'];
        $this->chat->updateMember($owner['identity'], $org, $room, $moderator['personId'], 'moderator');
        $this->db->createCommand("UPDATE core.accounts SET status = 'disabled' WHERE id = :id", [':id' => $owner['accountId']])->execute();
        $version = $this->chat->getRoom($moderator['identity'], $org, $room)['ownershipRecoveryVersion'] ?? null;
        self::assertIsString($version);
        $revocation = $this->db->beginTransaction();
        try {
            // Revoking a family relationship locks the room, then records history that references the person.
            $this->db->createCommand('SELECT id FROM chat.rooms WHERE id = :id FOR UPDATE', [':id' => $room])->queryScalar();
            $worker = $this->startTransfer($org, $moderator, $target['personId'], $room, $version);
            $this->db->createCommand('SELECT id FROM core.persons WHERE id = :id FOR KEY SHARE', [':id' => $target['personId']])->queryScalar();
        } finally {
            $revocation->rollBack();
        }
        self::assertSame(['id' => $target['personId']], $this->transferResult($worker));
    }

    #[\PHPUnit\Framework\Attributes\TestWith([false])]
    #[\PHPUnit\Framework\Attributes\TestWith([true])]
    public function testOwnerDecisionAndAccountErasureNeverDeadlock(bool $delete): void
    {
        $org = $this->createOrg('decision-erasure');
        $owner = $this->createMember($org, 'Active owner', 'core.admin');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => $delete ? [] : [$target['personId']],
        ])['id'];
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('core.human_account', 'anonymize');
        self::assertNotNull($handler);

        $erasure = $this->db->beginTransaction();
        try {
            // ErasureExecutor locks the subject, and the ownership check locks the account before the handler runs.
            $this->db->createCommand('SELECT id FROM core.persons WHERE id = :id FOR UPDATE', [':id' => $owner['personId']])->queryScalar();
            self::assertTrue($handler->owns($owner['personId'], $owner['accountId']));
            $worker = $this->startTransfer($org, $owner, $delete ? '' : $target['personId'], $room, null);
            try {
                $handler->execute($owner['personId'], $owner['accountId'], 'anonymize', $owner['accountId']);
                self::fail('Erasure must wait for the owner’s decision.');
            } catch (\DomainException $e) {
                self::assertSame('Chat room ownership must be resolved before erasure.', $e->getMessage());
            }
        } finally {
            $erasure->rollBack();
        }
        self::assertSame(['id' => $delete ? $room : $target['personId']], $this->transferResult($worker));
    }

    /** @return iterable<string,array{?string, bool}> */
    public static function ownershipProcessingBlocks(): iterable
    {
        yield 'whole subject after disabling account' => [null, false];
        yield 'room after organization departure' => ['chat.room', true];
        yield 'education thread after disabling account' => ['education.thread', false];
    }

    #[\PHPUnit\Framework\Attributes\DataProvider('ownershipProcessingBlocks')]
    public function testRestrictedOwnerCannotBeRecoveredEvenWithAnEarlierVersion(?string $type, bool $left): void
    {
        $org = $this->createOrg('restricted-owner');
        $owner = $this->createMember($org, 'Owner', 'core.admin');
        $admin = $this->createMember($org, 'Administrator', 'core.admin');
        $moderator = $this->createMember($org, 'Moderator', 'core.member');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$moderator['personId'], $target['personId']],
        ])['id'];
        $this->chat->updateMember($owner['identity'], $org, $room, $moderator['personId'], 'moderator');
        if ($left) {
            $this->db->createCommand(
                "UPDATE core.organization_memberships SET status = 'left', left_at = now() WHERE organization_id = :org AND person_id = :person",
                [':org' => $org, ':person' => $owner['personId']],
            )->execute();
        } else {
            $this->db->createCommand("UPDATE core.accounts SET status = 'disabled' WHERE id = :id", [':id' => $owner['accountId']])->execute();
        }
        $preview = fn() => $this->chat->recoveryVersion($admin['identity'], $org, $room);
        $details = fn() => $this->chat->getRoom($moderator['identity'], $org, $room);
        $adminVersion = $preview()['ownershipRecoveryVersion'];
        $moderatorVersion = $details()['ownershipRecoveryVersion'] ?? null;
        self::assertIsString($moderatorVersion);
        $tx = $this->db->beginTransaction();
        try {
            $this->db->createCommand(<<<'SQL'
                INSERT INTO core.privacy_processing_blocks
                    (subject_person_id, scope_type, resource_type, resource_id, reason_code, started_at)
                VALUES (:subject, :scope, :type, :resource, 'privacy_review', now() - interval '1 minute')
                SQL, [
                ':subject' => $owner['personId'], ':scope' => $type === null ? 'subject' : 'resource',
                ':type' => $type, ':resource' => $type === null ? null : $room,
            ])->execute();
            foreach ([[$admin, $adminVersion, true], [$moderator, $moderatorVersion, false]] as [$actor, $version, $outside]) {
                $this->expectCallFailure(409, 'room_ownership_changed', fn() => $this->chat->transferOwnership(
                    $actor['identity'],
                    $org,
                    $room,
                    $target['personId'],
                    $version,
                    $outside,
                ));
            }
            $this->expectCallFailure(404, 'room_not_found', $preview);
            self::assertArrayNotHasKey('ownershipRecoveryVersion', $details());
            self::assertSame([$owner['personId']], $this->db->createCommand(
                "SELECT person_id::text FROM chat.members WHERE room_id = :room AND role = 'owner' AND left_at IS NULL",
                [':room' => $room],
            )->queryColumn());
            self::assertSame(0, (int) $this->db->createCommand(
                "SELECT count(*) FROM core.audit_events WHERE resource_id = :room AND action = 'chat.room.ownership_transferred'",
                [':room' => $room],
            )->queryScalar());
        } finally {
            $tx->rollBack();
        }
        self::assertSame($adminVersion, $preview()['ownershipRecoveryVersion']);
    }

    public function testOwnershipRecoveryVersionCannotConfirmAGuessedOwner(): void
    {
        $org = $this->createOrg('recovery-version');
        $owner = $this->createMember($org, 'Hidden owner', 'core.admin');
        $admin = $this->createMember($org, 'Administrator', 'core.admin');
        $target = $this->createMember($org, 'Successor', 'core.member');
        $room = (string) $this->chat->createRoom($owner['identity'], $org, [
            'roomType' => 'group', 'memberPersonIds' => [$target['personId']],
        ])['id'];
        $this->db->createCommand("UPDATE core.accounts SET status = 'disabled' WHERE id = :id", [':id' => $owner['accountId']])->execute();
        $version = $this->chat->recoveryVersion($admin['identity'], $org, $room)['ownershipRecoveryVersion'];
        // The administrator knows every other input, so an unkeyed digest identifies the owner among known people.
        foreach ([$owner, $admin, $target] as $candidate) {
            self::assertNotSame(
                hash('sha256', implode(':', [$org, $room, $admin['personId'], $candidate['personId']])),
                $version,
            );
        }
        self::assertSame($version, $this->chat->recoveryVersion($admin['identity'], $org, $room)['ownershipRecoveryVersion']);
    }

    public function testConcurrentDirectRoomCreationReturnsOneRoom(): void
    {
        $org = $this->createOrg('direct-race');
        $actorA = $this->createMember($org, 'Direct Race A', 'core.admin');
        $actorB = $this->createMember($org, 'Direct Race B', 'core.admin');

        $results = $this->raceRooms($org, [
            [$actorA['personId'], $actorA['accountId'], $actorB['personId']],
            [$actorB['personId'], $actorB['accountId'], $actorA['personId']],
        ]);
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

    /** @return array{WebSocketServer, resource, resource} */
    private function connectedUserSocket(string $org, array $member): array
    {
        $server = new WebSocketServer($this->realtime, $this->authorizer);
        $pair = stream_socket_pair(PHP_OS_FAMILY === 'Windows' ? STREAM_PF_INET : STREAM_PF_UNIX, STREAM_SOCK_STREAM, STREAM_IPPROTO_IP);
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
        return [$server, $serverSock, $clientSock];
    }

    public function testInboxFiltersDeletedMessagesBeforeCountsAndPagingAndStillWorksWithoutChat(): void
    {
        $org = $this->createOrg('notice-visibility');
        $sender = $this->createMember($org, 'Sender', 'core.admin');
        $reader = $this->createMember($org, 'Reader', 'core.member');
        $room = (string) $this->chat->createRoom($sender['identity'], $org, [
            'roomType' => 'group', 'title' => 'Inbox', 'memberPersonIds' => [$reader['personId']],
        ])['id'];
        $first = $this->chat->sendMessage($sender['identity'], $org, $room, ['body' => 'First entry']);
        $second = $this->chat->sendMessage($sender['identity'], $org, $room, ['body' => 'Private second entry']);
        $page = fn() => $this->notifications->listNotifications(
            $reader['identity'],
            $org,
            ['category' => 'message', 'limit' => 1, 'includeTotal' => true],
        );
        $before = $page();
        self::assertSame(2, $before['total']);
        self::assertSame([$second['id']], array_column($before['items'], 'messageId'));
        $this->chat->deleteMessage($reader['identity'], $org, $room, $second['id']);
        $after = $page();
        self::assertSame(1, $after['total']);
        self::assertSame([$first['id']], array_column($after['items'], 'messageId'));
        self::assertFalse($after['hasMore']);
        self::assertSame($before['unreadCount'] - 1, $after['unreadCount']);

        $transaction = $this->db->beginTransaction();
        try {
            $this->modules->setEnabled('chat', false);
            self::assertSame(0, $page()['total']);
            $notice = $this->notifications->notify($org, $reader['personId'], new NotificationRequest('system', 'fixture', 'Service update'));
            self::assertIsArray($notice);
            $system = $this->notifications->listNotifications($reader['identity'], $org, ['category' => 'system']);
            self::assertContains($notice['id'], array_column($system['items'], 'id'));
        } finally {
            $transaction->rollBack();
        }
        self::assertSame(1, $page()['total']);
    }

    public function testMissingEducationalResourcesDoNotBlockTheNextAuthorizedPrivateEvent(): void
    {
        $org = $this->createOrg('private-resources');
        $member = $this->createMember($org, 'Subscriber', 'core.member');
        $person = $member['personId'];
        $channel = 'user:' . $person;
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        $transaction = $this->db->beginTransaction();
        try {
            $start = $this->realtime->latestSeq($org);
            $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
            $emit = fn(string $type, array $payload) => $this->realtime->publish($org, $channel, $type, $payload, targetPersonIds: [$person]);
            $hidden = [
                $emit('classroom.session.updated', ['deviceId' => $org, 'sessionId' => $person]),
                $emit('classroom.device.updated', ['deviceId' => $org]),
                $emit('storage.file.changed', ['fileId' => $person]),
                $emit('classroom.session.updated', []),
                $emit('storage.file.changed', ['fileId' => 'invalid']),
            ];
            $allowed = $emit('workspace.trash.updated', ['action' => 'moved', 'trashId' => $org]);
            foreach ([...$hidden, $allowed] as $event) {
                $dispatch->invoke($server, $event->toArray());
            }
            $raw = (string) stream_get_contents($clientSock);
            foreach ($hidden as $private) {
                self::assertStringNotContainsString($private->eventId, $raw);
            }
            self::assertStringNotContainsString('unsubscribed', $raw);
            self::assertStringContainsString($allowed->eventId, $raw);
            $history = $this->realtime->sinceSeq($member['accountId'], $person, $org, $channel, $start, 1);
            self::assertSame([$allowed->eventId], array_column($history, 'eventId'));
        } finally {
            $transaction->rollBack();
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            fclose($clientSock);
        }
    }

    public function testNotificationRolloutIsDecidedForTheRecipientNotTheSender(): void
    {
        $org = $this->createOrg('notification-pilot');
        $pilot = $this->createMember($org, 'Pilot', 'core.admin');
        $outside = $this->createMember($org, 'Outside', 'core.admin');
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (code, enabled, rollout_percent, config)
                 VALUES ('module.notifications', true, 0, CAST(:config AS jsonb))",
                [':config' => json_encode(['users' => [$pilot['accountId'] => true]], JSON_THROW_ON_ERROR)],
            )->execute();
            // No request is open here, exactly as in the scheduler and other background tasks.
            $request = new NotificationRequest(kind: 'system_notice', category: 'system', title: 'Rollout', body: '');
            $this->notifications->notifyBatch($org, [$pilot['personId'], $outside['personId']], $request);
            self::assertSame([$pilot['personId']], $this->db->createCommand(
                'SELECT person_id::text FROM notifications.items WHERE organization_id = CAST(:org AS uuid)',
                [':org' => $org],
            )->queryColumn());
            self::assertNotNull($this->notifications->notify($org, $pilot['personId'], $request));
            self::assertNull($this->notifications->notify($org, $outside['personId'], $request));
        } finally {
            $transaction->rollBack();
        }
    }

    public function testScopedModulesApplyToSubscriptionsOpenSocketsAndReplay(): void
    {
        $org = $this->createOrg('scoped-switches');
        $member = $this->createMember($org, 'Subscriber', 'core.admin');
        $account = $member['accountId'];
        $person = $member['personId'];
        $channel = 'user:' . $person;
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        $transaction = $this->db->beginTransaction();
        try {
            $room = $this->chat->createRoom($member['identity'], $org, ['roomType' => 'group', 'title' => 'Scoped']);
            self::assertTrue($this->authorizer->canSubscribe($account, $person, $org, 'room:' . $room['id']));
            $start = $this->realtime->latestSeq($org);
            $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
            $draft = $this->realtime->publish($org, $channel, 'chat.draft.updated', ['roomId' => $room['id'], 'draftText' => 'Private draft'], targetPersonIds: [$person]);
            $other = $this->realtime->publish($org, $channel, 'notification.created', ['category' => 'system'], targetPersonIds: [$person]);
            $disable = fn(string $code, array $config) => $this->db->createCommand(
                "INSERT INTO core.feature_flags (code, enabled, rollout_percent, config)
                 VALUES (:code, true, 100, CAST(:config AS jsonb))",
                [':code' => 'module.' . $code, ':config' => json_encode($config, JSON_THROW_ON_ERROR)],
            )->execute();
            $disable('chat', ['users' => [$account => false]]);
            self::assertFalse($this->authorizer->canSubscribe($account, $person, $org, 'room:' . $room['id']));
            self::assertNotContains($account, $this->authorizer->roomEventRecipients($org, $room['id'], null)[$person] ?? []);
            foreach ([$draft, $other] as $event) {
                $dispatch->invoke($server, $event->toArray());
            }
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringNotContainsString($draft->eventId, $raw);
            self::assertStringContainsString($other->eventId, $raw);
            $history = fn() => $this->realtime->sinceSeq($account, $person, $org, $channel, $start, 10);
            self::assertSame([$other->eventId], array_column($history(), 'eventId'));
            $disable('notifications', ['organizations' => [$org => false]]);
            self::assertSame([], $history());
            $disable('realtime', ['users' => [$account => false]]);
            self::assertFalse($this->authorizer->canSubscribe($account, $person, $org, $channel));
        } finally {
            $transaction->rollBack();
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            fclose($clientSock);
        }
    }

    public function testOpenUserChannelSuppressesDisabledModulesButKeepsOtherEvents(): void
    {
        $org = $this->createOrg('module-switches');
        $member = $this->createMember($org, 'Subscriber', 'core.admin');
        $person = $member['personId'];
        $channel = 'user:' . $person;
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        $transaction = $this->db->beginTransaction();
        try {
            $room = $this->chat->createRoom($member['identity'], $org, ['roomType' => 'group', 'title' => 'Saved draft']);
            $start = $this->realtime->latestSeq($org);
            $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
            $emit = fn(string $type, array $payload) => $this->realtime->publish($org, $channel, $type, $payload, targetPersonIds: [$person]);
            $draft = $emit('chat.draft.updated', ['roomId' => $room['id'], 'draftText' => 'Private draft']);
            $message = $emit('notification.created', ['category' => 'message']);
            $read = $emit('notifications.updated', ['action' => 'room_read']);
            $other = $emit('notification.created', ['category' => 'system']);
            $this->modules->setEnabled('chat', false);
            foreach ([$draft, $message, $read, $other] as $event) {
                $dispatch->invoke($server, $event->toArray());
            }
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringNotContainsString('Private draft', $raw);
            self::assertStringNotContainsString('room_read', $raw);
            self::assertStringNotContainsString($message->eventId, $raw);
            self::assertStringContainsString($other->eventId, $raw);
            $this->modules->setEnabled('notifications', false);
            $delayed = $emit('notification.read', []);
            $workspace = $emit('workspace.trash.updated', ['action' => 'moved', 'trashId' => $room['id']]);
            foreach ([$delayed, $workspace] as $event) {
                $dispatch->invoke($server, $event->toArray());
            }
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringNotContainsString('notification.read', $raw);
            self::assertStringNotContainsString('unsubscribed', $raw);
            self::assertStringContainsString($workspace->eventId, $raw);
            $history = fn() => $this->realtime->sinceSeq($member['accountId'], $person, $org, $channel, $start, 1);
            self::assertSame([$workspace->eventId], array_column($history(), 'eventId'));
            $this->modules->setEnabled('chat', true);
            self::assertSame([$draft->eventId], array_column($history(), 'eventId'));
            $dispatch->invoke($server, $draft->toArray());
            self::assertStringContainsString('Private draft', (string) stream_get_contents($clientSock));
        } finally {
            $transaction->rollBack();
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            fclose($clientSock);
        }
    }

    public function testAnOpenUserChannelDropsDelayedActivityAfterLeavingItsRoom(): void
    {
        $org = $this->createOrg('activity-events');
        $owner = $this->createMember($org, 'Room owner', 'core.admin');
        $member = $this->createMember($org, 'Subscriber', 'education.teacher');
        $person = $member['personId'];
        $channel = 'user:' . $person;
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        $transaction = $this->db->beginTransaction();
        try {
            $room = $this->chat->createRoom($owner['identity'], $org, [
                'roomType' => 'group', 'title' => 'Activity group', 'memberPersonIds' => [$person],
            ]);
            $activity = $this->activities->createActivity($owner['identity'], $org, [
                'pluginCode' => 'platform-typing', 'title' => 'Private typing activity', 'visibility' => 'private', 'publish' => true,
            ]);
            $start = $this->realtime->latestSeq($org);
            $assignment = $this->activities->assignActivity(
                $owner['identity'],
                $org,
                $activity['id'],
                ['targetType' => 'room', 'targetId' => $room['id']],
            );
            $history = fn() => $this->realtime->sinceSeq($member['accountId'], $person, $org, $channel, $start);
            $events = array_values(array_filter($history(), static fn(array $e): bool => $e['eventType'] === 'activity.assigned'));
            self::assertCount(1, $events);
            $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
            $dispatch->invoke($server, $events[0]);
            self::assertStringContainsString($assignment['id'], (string) stream_get_contents($clientSock));
            $delayed = $this->realtime->publish(
                $org,
                $channel,
                'activity.assigned',
                $events[0]['payload'],
                $owner['accountId'],
                $owner['personId'],
                [$person],
                'activity_assignment',
                $assignment['id'],
            );

            $this->chat->leaveRoom($member['identity'], $org, $room['id']);
            self::assertTrue($this->authorizer->canSubscribe($member['accountId'], $person, $org, $channel));
            self::assertNotContains('activity.assigned', array_column($history(), 'eventType'));
            $dispatch->invoke($server, $delayed->toArray());
            $next = $this->realtime->publish($org, $channel, 'notification.read', [], targetPersonIds: [$person]);
            $dispatch->invoke($server, $next->toArray());
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringNotContainsString('activity.assigned', $raw);
            self::assertStringNotContainsString($assignment['id'], $raw);
            self::assertStringNotContainsString('unsubscribed', $raw);
            self::assertStringContainsString('notification.read', $raw);
        } finally {
            $transaction->rollBack();
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            fclose($clientSock);
        }
    }

    public function testWorkspaceEventsRespectCurrentPermissionOnReplayAndAnOpenConnection(): void
    {
        $org = $this->createOrg('workspace-events');
        $member = $this->createMember($org, 'Workspace subscriber', 'education.teacher');
        $owner = $this->createMember($org, 'Room owner', 'core.admin');
        $account = $member['accountId'];
        $person = $member['personId'];
        $channel = 'user:' . $person;
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
        $transaction = $this->db->beginTransaction();
        try {
            $room = $this->chat->createRoom($owner['identity'], $org, [
                'roomType' => 'group', 'title' => 'Shared channel', 'memberPersonIds' => [$person],
            ]);
            $start = $this->realtime->latestSeq($org);
            $operationId = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
            $private = [
                'id' => $operationId, 'organizationId' => $org, 'actionKey' => 'workspace.preference.set',
                'status' => 'undoable', 'revision' => 3, 'canCancel' => false, 'canRetry' => false,
                'accountId' => $account, 'personId' => $person,
                'payload' => ['value' => 'private input'], 'result' => ['previousValue' => 'private value'],
                'errorMessage' => 'private diagnostic',
            ];
            $event = $this->realtime->publish(
                $org,
                $channel,
                'workspace.operation.updated',
                $private,
                $account,
                $person,
                [$person],
            );
            self::assertSame($operationId, $event->payload['id']);
            self::assertSame(3, $event->payload['revision']);
            self::assertFalse($event->payload['canCancel']);
            self::assertFalse($event->payload['canRetry']);
            foreach (['payload', 'result', 'accountId', 'personId'] as $field) {
                self::assertArrayNotHasKey($field, $event->payload);
            }
            self::assertNull($event->payload['errorMessage']);

            $common = [
                'organizationId' => $org, 'channel' => $channel, 'actorAccountId' => $account,
                'actorPersonId' => $person, 'targetPersonIds' => [$person],
            ];
            [$trash, $chat] = $this->realtime->publishBatch([
                $common + [
                    'eventType' => 'workspace.trash.updated',
                    'payload' => ['action' => 'moved', 'trashItem' => ['id' => $operationId, 'title' => 'private file']],
                ],
                $common + ['eventType' => 'chat.room.updated', 'payload' => ['roomId' => $room['id']]],
            ]);
            self::assertSame('moved', $trash->payload['action']);
            self::assertSame($operationId, $trash->payload['trashId']);
            self::assertArrayNotHasKey('trashItem', $trash->payload);

            // Replay an event written before the compact projection was introduced.
            $this->db->createCommand(
                'UPDATE realtime.outbox_events SET payload=CAST(:data AS jsonb) WHERE seq=:seq',
                [':data' => json_encode(['operation' => $private], JSON_THROW_ON_ERROR), ':seq' => $event->seq],
            )->execute();
            $history = fn(int $limit): array => $this->realtime->sinceSeq($account, $person, $org, $channel, $start, $limit);
            $visible = $history(3);
            self::assertCount(3, $visible);
            self::assertSame($room['id'], $visible[2]['payload']['roomId']);
            $stored = $event->payload;
            $replayed = $visible[0]['payload'];
            ksort($stored);
            ksort($replayed);
            self::assertSame($stored, $replayed);
            self::assertNull($visible[0]['actorAccountId']);
            self::assertNull($visible[0]['actorPersonId']);
            self::assertStringNotContainsString('private', json_encode($visible, JSON_THROW_ON_ERROR));
            $dispatch = new ReflectionMethod(WebSocketServer::class, 'dispatchEventToClients');
            $old = $event->toArray();
            $old['payload'] = $private;
            $dispatch->invoke($server, $old);
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringContainsString('workspace.operation.updated', $raw);
            self::assertStringNotContainsString('private', $raw);

            // Keep the subscription, session, organization membership and Chat permission.
            $role = $this->db->createCommand(
                "INSERT INTO core.roles(code,name) VALUES(:code,'Realtime and Chat') RETURNING id::text",
                [':code' => 'test.chat.' . bin2hex(random_bytes(6))],
            )->queryScalar();
            self::assertSame(2, $this->db->createCommand(
                "INSERT INTO core.role_permissions(role_id,permission_id) SELECT CAST(:role AS uuid),id
                 FROM core.permissions WHERE code IN ('realtime.connect','chat.use')",
                [':role' => $role],
            )->execute());
            $this->db->createCommand(
                'UPDATE core.account_roles SET role_id=CAST(:role AS uuid) WHERE account_id=CAST(:account AS uuid)',
                [':role' => $role, ':account' => $account],
            )->execute();
            self::assertFalse($this->authorizer->canReceiveWorkspaceEvents($account, $org));
            self::assertTrue($this->authorizer->canSubscribe($account, $person, $org, $channel));
            self::assertSame(['chat.room.updated'], array_column($history(1), 'eventType'));
            $dispatch->invoke($server, $trash->toArray());
            $dispatch->invoke($server, $chat->toArray());
            $raw = (string) stream_get_contents($clientSock);
            self::assertStringNotContainsString('workspace.', $raw);
            self::assertStringNotContainsString('unsubscribed', $raw);
            self::assertStringContainsString('chat.room.updated', $raw);
        } finally {
            $transaction->rollBack();
            if (is_resource($serverSock)) {
                fclose($serverSock);
            }
            fclose($clientSock);
        }
    }

    public function testDuplicateRealtimeEventIsDeliveredOncePerConnection(): void
    {
        $org = $this->createOrg('dedupe');
        $member = $this->createMember($org, 'Dedupe Member', 'core.admin');
        [$server, $serverSock, $clientSock] = $this->connectedUserSocket($org, $member);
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
        fclose($serverSock);
        fclose($clientSock);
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
