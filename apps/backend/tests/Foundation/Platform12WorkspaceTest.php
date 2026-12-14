<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Api\Shared\ResponseFactory;
use App\Chat\Application\ChatService;
use App\Chat\Infrastructure\ChatMediaAccessAuthorizer;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataExporter;
use App\Core\Rbac\Application\PermissionService;
use App\Environment;
use App\Media\Api\MediaAction;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Media\Domain\MediaStatus;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\WebPushDelivery;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\StorageScope;
use App\Storage\Application\StorageService;
use App\Storage\Application\StorageStore;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspacePreferencesService;
use App\Workspace\Api\WorkspaceAction;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use App\Workspace\Infrastructure\WorkspaceErasureHandler;
use DateTimeImmutable;
use HttpSoft\Message\ServerRequest;
use Minishlink\WebPush\VAPID;
use Psr\Http\Message\ResponseInterface;
use PHPUnit\Framework\TestCase;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\Route;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class Platform12WorkspaceTest extends TestCase
{
    private ConnectionInterface $db;
    private ModuleRepository $modules;
    private WorkspaceDashboardService $dashboard;
    private WorkspaceSearchService $search;
    private WorkspaceOperationService $operations;
    private WorkspaceTrashService $trash;
    private WorkspacePreferencesService $preferences;
    private NotificationsService $notifications;
    private PermissionService $permissions;
    private MediaService $media;
    private ResponseFactory $responses;
    private StorageService $storageService;
    private StorageStore $storageStore;
    private StorageFileAdapter $storageAdapter;
    private ChatService $chat;
    private ActivityEngineService $activity;
    private PersonalDataExporter $exporter;
    private WorkspaceErasureHandler $erasureHandler;

    /** @var list<string> */
    private array $createdOrgIds = [];
    /** @var list<string> */
    private array $createdPersonIds = [];
    /** @var list<string> */
    private array $createdAccountIds = [];
    /** @var list<string> */
    private array $createdStorageKeys = [];
    /** @var list<string> */
    private array $enabledForTest = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $runner = new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv());
        $container = $runner->getContainer();

        $this->db = $container->get(ConnectionInterface::class);
        $this->modules = $container->get(ModuleRepository::class);
        $this->dashboard = $container->get(WorkspaceDashboardService::class);
        $this->search = $container->get(WorkspaceSearchService::class);
        $this->operations = $container->get(WorkspaceOperationService::class);
        $this->trash = $container->get(WorkspaceTrashService::class);
        $this->preferences = $container->get(WorkspacePreferencesService::class);
        $this->notifications = $container->get(NotificationsService::class);
        $this->permissions = $container->get(PermissionService::class);
        $this->media = $container->get(MediaService::class);
        $this->responses = $container->get(ResponseFactory::class);
        $this->storageService = $container->get(StorageService::class);
        $this->storageStore = $container->get(StorageStore::class);
        $this->storageAdapter = $container->get(StorageFileAdapter::class);
        $this->chat = $container->get(ChatService::class);
        $this->activity = $container->get(ActivityEngineService::class);
        $this->exporter = $container->get(PersonalDataExporter::class);
        $this->erasureHandler = $container->get(WorkspaceErasureHandler::class);
    }

    protected function tearDown(): void
    {
        if (!isset($this->db)) {
            return;
        }
        foreach ($this->enabledForTest as $code) {
            $this->modules->setEnabled($code, false);
        }
        foreach ($this->createdStorageKeys as $key) {
            try {
                if ($this->storageAdapter->exists($key)) {
                    $this->storageAdapter->delete($key);
                }
            } catch (\Throwable) {
            }
        }
        foreach ($this->createdOrgIds as $orgId) {
            $this->db->createCommand('DELETE FROM workspace.trash_items WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM workspace.operations WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM workspace.preferences WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM realtime.outbox_events WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM notifications.push_subscriptions WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM notifications.items WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.reactions WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.messages WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.members WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM chat.rooms WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM media.upload_sessions WHERE asset_id IN (SELECT id FROM media.assets WHERE organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM media.variants WHERE asset_id IN (SELECT id FROM media.assets WHERE organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM media.assets WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM storage.tickets WHERE space_id IN (SELECT id FROM storage.spaces WHERE organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('UPDATE storage.files SET current_version_id = NULL WHERE space_id IN (SELECT id FROM storage.spaces WHERE organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM storage.versions WHERE file_id IN (SELECT f.id FROM storage.files f JOIN storage.spaces s ON s.id = f.space_id WHERE s.organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM storage.files WHERE space_id IN (SELECT id FROM storage.spaces WHERE organization_id = CAST(:o AS uuid))', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM storage.spaces WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.attempts WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.assignments WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.items WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM activity.question_bank WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM device_management.devices WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
            $this->db->createCommand('DELETE FROM education.lessons WHERE organization_id = CAST(:o AS uuid)', [':o' => $orgId])->execute();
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
            $this->db->createCommand('DELETE FROM notifications.preferences WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM workspace.preferences WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM workspace.operations WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM workspace.trash_items WHERE deleted_by_account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.audit_events WHERE actor_account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.auth_sessions WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id = CAST(:a AS uuid)', [':a' => $aid])->execute();
            $this->db->createCommand('DELETE FROM core.accounts WHERE id = CAST(:a AS uuid)', [':a' => $aid])->execute();
        }
        foreach ($this->createdPersonIds as $pid) {
            $this->db->createCommand('DELETE FROM core.persons WHERE id = CAST(:p AS uuid)', [':p' => $pid])->execute();
        }
    }

    private function enableModule(string $code): void
    {
        $module = $this->modules->findByCode($code);
        self::assertNotNull($module);
        if (!$module->enabled) {
            self::assertNotNull($this->modules->setEnabled($code, true));
            $this->enabledForTest[] = $code;
        }
    }

    private function createOrg(string $suffix): string
    {
        $cleanSuffix = strtolower(preg_replace('/[^a-z0-9._-]+/i', '', $suffix) ?: 'org');
        $orgId = (string) $this->db->createCommand(
            'INSERT INTO core.organizations (code, name) VALUES (:code, :name) RETURNING id::text',
            [':code' => 'ws.' . $cleanSuffix . '.' . bin2hex(random_bytes(4)), ':name' => 'Workspace Org ' . $suffix],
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

        /** @var list<string> $perms */
        $perms = $this->db->createCommand(
            'SELECT DISTINCT p.code FROM core.account_roles ar
             JOIN core.role_permissions rp ON rp.role_id = ar.role_id
             JOIN core.permissions p ON p.id = rp.permission_id
             WHERE ar.account_id = CAST(:a AS uuid)',
            [':a' => $accountId],
        )->queryColumn();

        $identity = new AuthenticatedIdentity($accountId, $personId, $sessionId, [$roleCode], $perms, 'ru-RU', 'UTC');
        return ['personId' => $personId, 'accountId' => $accountId, 'sessionId' => $sessionId, 'identity' => $identity];
    }

    public function testWorkspacePreferencesHaveAnAccountScopeWithoutAnOrganization(): void
    {
        $org = $this->createOrg('preferences');
        $otherOrg = $this->createOrg('preferences-other');
        $owner = $this->createMember($org, 'Preference Owner', 'core.superadmin')['identity'];
        $other = $this->createMember($org, 'Preference Other', 'core.superadmin')['identity'];
        $key = 'collections.admin.organizations.pagination';

        $global = ['size' => 50, 'offset' => 100];
        $local = ['size' => 25, 'offset' => 25];
        $handle = function (ServerRequest $request, string $operation): ResponseInterface {
            $route = new CurrentRoute();
            $route->setRouteWithArguments(Route::get('/api/workspace/preferences'), ['operation' => $operation]);
            return (new WorkspaceAction())($request, $route, $this->dashboard, $this->search, $this->operations, $this->trash, $this->preferences, $this->responses);
        };
        $put = (new ServerRequest(method: 'PUT'))->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $owner)
            ->withParsedBody(['key' => $key, 'value' => $global, 'scope' => 'global']);
        self::assertSame(200, $handle($put, 'preferences_set')->getStatusCode());
        $this->preferences->set($owner, $org, ['key' => $key, 'value' => $local]);

        $get = (new ServerRequest())->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $owner);
        $response = $handle($get, 'preferences_get');
        self::assertSame(200, $response->getStatusCode());
        $body = $response->getBody();
        self::assertInstanceOf(DataStream::class, $body);
        self::assertSame($global, $body->getData()['data']['preferences'][$key]);
        self::assertSame($local, $this->preferences->getAll($owner, $org)['preferences'][$key]);
        self::assertArrayNotHasKey($key, $this->preferences->getAll($other, null)['preferences']);
        foreach ([[$otherOrg, 'global', 403], [null, 'organization', 400]] as [$scope, $kind, $status]) {
            try {
                $this->preferences->set($owner, $scope, ['key' => $key, 'value' => true, 'scope' => $kind]);
                self::fail('The write must be refused.');
            } catch (HttpError $error) {
                self::assertSame($status, $error->status);
            }
        }
        self::assertSame($global, $this->preferences->getAll($owner, null)['preferences'][$key]);
    }

    public function testDashboardRoleAndModuleFiltering(): void
    {
        $this->enableModule('education');
        $this->enableModule('device_management');
        $orgId = $this->createOrg('dash');
        $teacher = $this->createMember($orgId, 'Teacher Dash', 'education.teacher');
        $student = $this->createMember($orgId, 'Student Dash', 'education.student');

        $this->db->createCommand(
            'INSERT INTO education.teachers (organization_id, account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->execute();

        $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $student['personId']],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO education.student_accounts (student_id, organization_id, account_id, person_id, activated_at)
             SELECT id, organization_id, CAST(:a AS uuid), person_id, now() FROM education.students
             WHERE organization_id = CAST(:o AS uuid) AND person_id = CAST(:p AS uuid)',
            [':o' => $orgId, ':a' => $student['accountId'], ':p' => $student['personId']],
        )->execute();

        $this->db->createCommand(
            "INSERT INTO device_management.devices (organization_id, owner_account_id, owner_person_id, name, number, status)
             VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'Lab PC 01', '01', 'ERROR')",
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->execute();

        $this->notifications->notify($orgId, $student['personId'], 'homework', 'homework_published', 'New Algebra HW');

        $teacherDash = $this->dashboard->getDashboard($teacher['identity'], $orgId);
        $teacherWidgetIds = array_column($teacherDash['widgets'], 'id');
        self::assertContains('education.overview', $teacherWidgetIds);
        self::assertContains('workspace.operations', $teacherWidgetIds);
        self::assertContains('device_management.alerts', $teacherWidgetIds);
        self::assertSame(1, $teacherDash['summary']['deviceAlerts'] ?? null);

        $studentDash = $this->dashboard->getDashboard($student['identity'], $orgId);
        $studentWidgetIds = array_column($studentDash['widgets'], 'id');
        self::assertContains('notifications.unread', $studentWidgetIds);
        self::assertContains('education.overview', $studentWidgetIds);
        self::assertNotContains('device_management.alerts', $studentWidgetIds);
        self::assertArrayNotHasKey('deviceAlerts', $studentDash['summary']);
        self::assertSame(1, $studentDash['summary']['unreadNotifications']);

        $studentPortal = $this->dashboard->getDashboard($student['identity'], $orgId, studentView: true);
        $portalWidgets = array_column($studentPortal['widgets'], null, 'id');
        self::assertCount(2, $portalWidgets);
        self::assertSame(1, $portalWidgets['notifications.unread']['data']['unreadCount']);
        self::assertNull($portalWidgets['education.student']['data']['nextLesson']);
        self::assertSame([], $portalWidgets['education.student']['data']['assessments']);
        self::assertSame(0, $portalWidgets['education.student']['data']['homeworkOverview']['progress']['assigned']);

        $this->db->createCommand(
            'UPDATE education.student_accounts SET revoked_at = now() WHERE organization_id = CAST(:o AS uuid)',
            [':o' => $orgId],
        )->execute();
        $afterRevoke = $this->dashboard->getDashboard($student['identity'], $orgId);
        self::assertFalse($afterRevoke['roleContext']['education']['student']);
        try {
            $this->dashboard->getDashboard($student['identity'], $orgId, studentView: true);
            self::fail('Revoked accounts must be denied the student dashboard.');
        } catch (HttpError $error) {
            self::assertSame(403, $error->status);
        }
    }

    public function testUniversalSearchRuEnAndZeroCrossTenantAndAclLeakage(): void
    {
        // Exercise all three providers even on a fresh installation with optional modules disabled.
        $this->enableModule('education');
        $this->enableModule('chat');
        $this->enableModule('activity');
        $orgA = $this->createOrg('srchA');
        $orgB = $this->createOrg('srchB');
        $teacher = $this->createMember($orgA, 'Преподаватель Алгебры', 'education.teacher');
        $student1 = $this->createMember($orgA, 'Иван Ученик', 'education.student');
        $student2 = $this->createMember($orgA, 'Скрытый Студент', 'education.student');
        $outsiderB = $this->createMember($orgB, 'Внешний Преподаватель', 'education.teacher');

        $this->db->createCommand(
            'INSERT INTO education.teachers (organization_id, account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgA, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->execute();

        $s1Id = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgA, ':a' => $teacher['accountId'], ':p' => $student1['personId']],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid))',
            [':o' => $orgA, ':a' => $teacher['accountId'], ':p' => $student2['personId']],
        )->execute();

        $groupId = (string) $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'Алгебра 8А Quantum') RETURNING id::text",
            [':o' => $orgA, ':a' => $teacher['accountId'], ':p' => $teacher['personId']],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO education.group_students (group_id, student_id, organization_id, owner_account_id) VALUES (CAST(:g AS uuid), CAST(:s AS uuid), CAST(:o AS uuid), CAST(:a AS uuid))',
            [':g' => $groupId, ':s' => $s1Id, ':o' => $orgA, ':a' => $teacher['accountId']],
        )->execute();

        // Secret chat room in Org A where student1 is NOT a member
        $secretRoom = $this->chat->createRoom($teacher['identity'], $orgA, [
            'roomType' => 'group',
            'title' => 'Teacher Secret Quantum Room',
            'memberPersonIds' => [$teacher['personId']],
        ]);
        $this->chat->sendMessage($teacher['identity'], $orgA, (string) $secretRoom['id'], [
            'body' => 'Top secret quantum answer key',
        ]);

        // Draft activity by teacher (must NOT leak to student1)
        $draftAct = $this->activity->createActivity($teacher['identity'], $orgA, [
            'pluginCode' => 'platform-assessment',
            'title' => 'Quantum Exam Draft',
            'description' => 'Hidden exam quantum test',
            'publish' => false,
            'content' => [
                'questions' => [
                    ['id' => 'q1', 'questionType' => 'short_text', 'content' => ['prompt' => '2+2'], 'answerKey' => '4'],
                ],
            ],
        ]);

        // Org B group (must NOT leak to Org A members even in scope=global)
        $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid), 'OrgB Quantum Secret') RETURNING id::text",
            [':o' => $orgB, ':a' => $outsiderB['accountId'], ':p' => $outsiderB['personId']],
        )->queryScalar();

        // Russian + typo-tolerant search as teacher
        $ruRes = $this->search->search($teacher['identity'], $orgA, ['q' => 'Алгебра']);
        self::assertGreaterThanOrEqual(1, $ruRes['total']);
        $titles = array_column($ruRes['items'], 'title');
        self::assertContains('Алгебра 8А Quantum', $titles);

        // Typo-tolerant pg_trgm search ('Алгбра' missing 'е')
        $typoRes = $this->search->search($teacher['identity'], $orgA, ['q' => 'Алгбра']);
        self::assertGreaterThanOrEqual(1, $typoRes['total']);

        // Student1 searches 'Quantum' in scope=global -> sees own group, NEVER secret chat room, NEVER draft activity, NEVER OrgB!
        $stuRes = $this->search->search($student1['identity'], $orgA, ['q' => 'Quantum', 'scope' => 'global']);
        $stuTitles = array_column($stuRes['items'], 'title');
        self::assertContains('Алгебра 8А Quantum', $stuTitles);
        self::assertNotContains('Teacher Secret Quantum Room', $stuTitles);
        self::assertNotContains('Quantum Exam Draft', $stuTitles);
        self::assertNotContains('OrgB Quantum Secret', $stuTitles);

        // Student1 searches for student2 by name -> zero leakage!
        $leakRes = $this->search->search($student1['identity'], $orgA, ['q' => 'Скрытый']);
        self::assertSame(0, $leakRes['total']);
        self::assertSame([], $leakRes['items']);

        // Sections search in RU
        $secRes = $this->search->search($student1['identity'], $orgA, ['q' => 'корзина', 'category' => 'sections']);
        self::assertGreaterThanOrEqual(1, $secRes['total']);

        $secondaryMembership = $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id)
             VALUES (CAST(:org AS uuid), CAST(:person AS uuid)) RETURNING id::text',
            [':org' => $orgB, ':person' => $teacher['personId']],
        )->queryScalar();
        self::assertIsString($secondaryMembership);
        $groupSearch = ['q' => 'Quantum', 'scope' => 'global', 'category' => 'groups', 'limit' => 1];
        // Give the teacher a legitimate group membership in each organization before restricting one.
        $this->db->createCommand(
            "INSERT INTO education.groups (organization_id, owner_account_id, owner_person_id, name)
             VALUES (CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), 'Secondary Quantum Group')",
            [':org' => $orgB, ':account' => $teacher['accountId'], ':person' => $teacher['personId']],
        )->execute();
        $pageOne = $this->search->search($teacher['identity'], $orgA, $groupSearch);
        $pageTwo = $this->search->search($teacher['identity'], $orgA, [...$groupSearch, 'offset' => 1]);
        self::assertSame(2, $pageOne['total']);
        self::assertSame(2, $pageTwo['total']);
        self::assertTrue($pageOne['hasMore']);
        self::assertFalse($pageTwo['hasMore']);
        self::assertNotSame($pageOne['items'][0]['id'], $pageTwo['items'][0]['id']);

        $block = $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks
                (subject_person_id, scope_type, resource_type, resource_id, reason_code, created_by_account_id, started_at)
             VALUES (CAST(:person AS uuid), 'resource', 'core.organization_membership', CAST(:membership AS uuid),
                'subject_request', CAST(:account AS uuid), now() - interval '1 minute') RETURNING id::text",
            [':person' => $teacher['personId'], ':membership' => $secondaryMembership, ':account' => $teacher['accountId']],
        )->queryScalar();
        self::assertIsString($block);
        try {
            $restricted = $this->search->search($teacher['identity'], $orgA, $groupSearch);
            self::assertSame(1, $restricted['total']);
            self::assertSame([$orgA], array_column($restricted['items'], 'organizationId'));
        } finally {
            $this->db->createCommand('DELETE FROM core.privacy_processing_blocks WHERE id = CAST(:id AS uuid)', [':id' => $block])->execute();
        }
    }

    public function testActionModesImmediateReversibleDeferredConfirmedAndSecurityGuard(): void
    {
        $orgId = $this->createOrg('actions');
        $user = $this->createMember($orgId, 'Action User', 'core.admin');

        // 1. Immediate preference set
        $imm = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'immediate',
            'payload' => ['key' => 'theme', 'value' => 'dark'],
        ]);
        self::assertSame('completed', $imm['status']);
        $prefs = $this->preferences->getAll($user['identity'], $orgId);
        self::assertSame('dark', $prefs['preferences']['theme']);

        // 2. Reversible preference set -> Undo within 10s restores previous value!
        $rev = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'reversible',
            'payload' => ['key' => 'theme', 'value' => 'light'],
        ]);
        self::assertSame('undoable', $rev['status']);
        self::assertSame('light', $this->preferences->getAll($user['identity'], $orgId)['preferences']['theme']);

        $undone = $this->operations->undo($user['identity'], $orgId, (string) $rev['id']);
        self::assertSame('undone', $undone['status']);
        self::assertSame('dark', $this->preferences->getAll($user['identity'], $orgId)['preferences']['theme']);

        // 3. Expired undo deadline -> 409 undo_window_expired
        $expiredOp = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'reversible',
            'payload' => ['key' => 'density', 'value' => 'compact'],
        ]);
        $this->db->createCommand(
            "UPDATE workspace.operations SET undo_deadline = now() - interval '2 seconds' WHERE id = CAST(:id AS uuid)",
            [':id' => $expiredOp['id']],
        )->execute();

        try {
            $this->operations->undo($user['identity'], $orgId, (string) $expiredOp['id']);
            self::fail('Expected 409 undo_window_expired.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('undo_window_expired', $e->reason);
        }

        // 4. Confirmed mode rejects without confirmDangerous=true
        try {
            $this->operations->execute($user['identity'], $orgId, [
                'actionKey' => 'workspace.preference.set',
                'mode' => 'confirmed',
                'payload' => ['key' => 'danger', 'value' => true],
                'confirmDangerous' => false,
            ]);
            self::fail('Expected 422 confirmation_required.');
        } catch (HttpError $e) {
            self::assertSame(422, $e->status);
            self::assertSame('confirmation_required', $e->reason);
        }

        // 5. Security/auth/finance NEVER deferred or reversible
        foreach (['auth.logout', 'security.session.revoke_all', 'finance.transfer'] as $highRisk) {
            foreach (['reversible', 'deferred'] as $badMode) {
                try {
                    $this->operations->execute($user['identity'], $orgId, [
                        'actionKey' => $highRisk,
                        'mode' => $badMode,
                        'confirmDangerous' => true,
                    ]);
                    self::fail("Expected 422 for {$highRisk} in {$badMode}");
                } catch (HttpError $e) {
                    self::assertSame(422, $e->status);
                    self::assertSame('action_mode_not_allowed', $e->reason);
                }
            }
        }

        // 6. Deferred executes on processDue and can be cancelled before due
        $defCancel = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'deferred',
            'delaySeconds' => 60,
            'payload' => ['key' => 'deferredCancel', 'value' => 1],
        ]);
        self::assertSame('pending', $defCancel['status']);
        $cancelled = $this->operations->cancel($user['identity'], $orgId, (string) $defCancel['id']);
        self::assertSame('cancelled', $cancelled['status']);

        $defDue = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'deferred',
            'delaySeconds' => 10,
            'payload' => ['key' => 'deferredDone', 'value' => 42],
        ]);
        $this->db->createCommand(
            "UPDATE workspace.operations SET execute_at = now() - interval '1 second' WHERE id = CAST(:id AS uuid)",
            [':id' => $defDue['id']],
        )->execute();
        $processed = $this->operations->processDue(20);
        self::assertGreaterThanOrEqual(1, $processed);
        self::assertSame(42, $this->preferences->getAll($user['identity'], $orgId)['preferences']['deferredDone']);
    }

    public function testConcurrentQuestionImportsInsertEachRowOnce(): void
    {
        $org = $this->createOrg('bank-race');
        $teacher = $this->createMember($org, 'Question Author', 'education.teacher');
        $questions = [
            ['questionType' => 'true_false', 'content' => ['prompt' => 'The earth rotates'], 'answerKey' => true],
            ['questionType' => 'long_text', 'content' => ['prompt' => 'Explain your reasoning']],
        ];
        $this->assertConcurrentWrite(
            $org,
            $teacher,
            fn() => $this->activity->importQuestionBank($teacher['identity'], $org, ['items' => $questions]),
            [json_encode(['items' => array_reverse($questions)], JSON_THROW_ON_ERROR), '', 'import'],
            '0 imported, 2 skipped',
        );
        self::assertCount(2, $this->activity->listQuestionBank($teacher['identity'], $org)['items']);
    }

    /** @param list<string> $arguments */
    private function assertConcurrentWrite(string $org, array $teacher, callable $writeFirst, array $arguments, string $expected): array
    {
        $transaction = $this->db->beginTransaction();
        $worker = null;
        try {
            $winner = $writeFirst();
            $worker = proc_open([
                PHP_BINARY, dirname(__DIR__) . '/Support/workspace-write-race-worker.php',
                $org, $teacher['accountId'], $teacher['personId'], $teacher['sessionId'],
                ...$arguments,
            ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
            self::assertIsResource($worker);
            $read = [$pipes[1]];
            $write = $except = null;
            self::assertSame(1, stream_select($read, $write, $except, 10), 'Worker did not connect');
            $pid = (int) fgets($pipes[1]);
            self::assertGreaterThan(0, $pid);

            // Release the first writer only after PostgreSQL confirms real contention.
            $deadline = microtime(true) + 10;
            do {
                $blocked = (int) $this->db->createCommand(
                    'SELECT 1 WHERE pg_backend_pid() = ANY(pg_blocking_pids(CAST(:pid AS integer)))',
                    [':pid' => $pid],
                )->queryScalar();
                if ($blocked === 1 || feof($pipes[1])) {
                    break;
                }
                usleep(10000);
            } while (microtime(true) < $deadline);
            self::assertSame(1, $blocked, 'Second writer did not wait for the first transaction');
            $transaction->commit();

            $result = stream_get_contents($pipes[1]);
            $errors = stream_get_contents($pipes[2]);
            self::assertSame(0, proc_close($worker), (string) $errors);
            self::assertSame($expected, $result);
            return $winner;
        } finally {
            if ($transaction->isActive()) {
                $transaction->rollBack();
            }
            if (is_resource($worker)) {
                proc_terminate($worker);
                proc_close($worker);
            }
        }
    }

    public function testConcurrentActivitySaveAndPublishRejectStaleWriterInBothOrders(): void
    {
        $org = $this->createOrg('activity-race');
        $teacher = $this->createMember($org, 'Activity Author', 'education.teacher');
        $identity = $teacher['identity'];

        foreach ([true, false] as $publishFirst) {
            $draft = $this->activity->createActivity($identity, $org, [
                'pluginCode' => 'platform-typing',
                'title' => 'Initial draft',
            ]);
            $id = (string) $draft['id'];
            $winner = $this->assertConcurrentWrite(
                $org,
                $teacher,
                fn() => $this->activity->updateActivity($identity, $org, $id, [
                    'title' => 'First edit',
                    'publish' => $publishFirst,
                    'expectedUpdatedAt' => $draft['updatedAt'],
                ]),
                [$id, (string) $draft['updatedAt'], $publishFirst ? 'save' : 'publish'],
                '409 activity_changed',
            );

            $saved = $this->activity->getActivity($identity, $org, $id);
            self::assertSame($publishFirst ? 'PUBLISHED' : 'DRAFT', $saved['status']);
            self::assertSame('First edit', $saved['title']);
            self::assertSame($winner['updatedAt'], $saved['updatedAt']);
            $versions = $this->activity->listVersions($identity, $org, $id);
            self::assertSame(['First edit'], array_column($versions, 'title'));
            self::assertSame($saved['activeVersionId'], $versions[0]['id']);
        }
    }

    public function testConcurrentCasBetweenUndoAndProcessDueHasExactOneWinner(): void
    {
        $orgId = $this->createOrg('cas');
        $user = $this->createMember($orgId, 'CAS User', 'core.admin');

        $op = $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'reversible',
            'payload' => ['key' => 'casKey', 'value' => 'new'],
        ]);
        $opId = (string) $op['id'];

        // Set undo_deadline ~80ms in the future so undo worker and processDue worker collide right at the deadline
        $this->db->createCommand(
            "UPDATE workspace.operations SET undo_deadline = now() + interval '80 milliseconds' WHERE id = CAST(:id AS uuid)",
            [':id' => $opId],
        )->execute();

        $backendRoot = dirname(__DIR__, 2);
        $undoScript = sprintf(
            "require '%s/vendor/autoload.php'; App\\Environment::prepare(); \$c = (new Yiisoft\\Yii\\Runner\\Http\\HttpApplicationRunner('%s', App\\Environment::appEnv()))->getContainer(); \$svc = \$c->get(App\\Workspace\\Application\\WorkspaceOperationService::class); \$id = new App\\Core\\Auth\\Application\\AuthenticatedIdentity('%s', '%s', '%s', ['core.admin'], ['workspace.use'], 'ru-RU', 'UTC'); usleep(70000); try { \$r = \$svc->undo(\$id, '%s', '%s'); echo 'UNDO_OK:' . \$r['status']; } catch (App\\Shared\\Application\\HttpError \$e) { echo 'UNDO_ERR:' . \$e->reason; }",
            $backendRoot,
            $backendRoot,
            $user['accountId'],
            $user['personId'],
            $user['sessionId'],
            $orgId,
            $opId,
        );
        $commitScript = sprintf(
            "require '%s/vendor/autoload.php'; App\\Environment::prepare(); \$c = (new Yiisoft\\Yii\\Runner\\Http\\HttpApplicationRunner('%s', App\\Environment::appEnv()))->getContainer(); \$svc = \$c->get(App\\Workspace\\Application\\WorkspaceOperationService::class); usleep(85000); \$n = \$svc->processDue(50); echo 'COMMIT_COUNT:' . \$n;",
            $backendRoot,
            $backendRoot,
        );

        $p1 = proc_open(['php', '-r', $undoScript], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes1);
        $p2 = proc_open(['php', '-r', $commitScript], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes2);
        self::assertIsResource($p1);
        self::assertIsResource($p2);

        $out1 = stream_get_contents($pipes1[1]);
        $out2 = stream_get_contents($pipes2[1]);
        fclose($pipes1[1]);
        fclose($pipes1[2]);
        fclose($pipes2[1]);
        fclose($pipes2[2]);
        proc_close($p1);
        proc_close($p2);

        $row = $this->db->createCommand(
            'SELECT status, revision, finalized_at::text AS "finalizedAt" FROM workspace.operations WHERE id = CAST(:id AS uuid)',
            [':id' => $opId],
        )->queryOne();

        self::assertIsArray($row);
        self::assertContains($row['status'], ['undone', 'committed']);
        self::assertSame(2, (int) $row['revision']);
        self::assertNotNull($row['finalizedAt']);

        // Also assert strict mutual exclusion in reported outcomes
        if ($row['status'] === 'undone') {
            self::assertSame('UNDO_OK:undone', trim((string) $out1));
        } else {
            self::assertStringContainsString('UNDO_ERR:', (string) $out1);
        }
    }

    public function testTrashThumbnailRequiresAnAccessibleTrashedMediaItem(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('trash-thumbnail');
        $otherOrg = $this->createOrg('trash-thumbnail-other');
        $owner = $this->createMember($org, 'Preview Owner', 'education.student')['identity'];
        $other = $this->createMember($org, 'Different Member', 'education.student')['identity'];
        $external = $this->createMember($otherOrg, 'Different Organization', 'education.student')['identity'];
        $admin = $this->createMember($org, 'Trash Manager', 'core.superadmin')['identity'];
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        $asset = $this->media->reserveUpload(
            new MediaScope($org, $owner->accountId, (string) $owner->personId),
            'image',
            'trash-thumbnail.png',
            'image/png',
            strlen($bytes),
            hash('sha256', $bytes),
        );
        $this->db->createCommand("UPDATE media.assets SET status = 'READY' WHERE id = CAST(:id AS uuid)", [':id' => $asset['assetId']])->execute();
        $key = (string) $this->db->createCommand(
            "INSERT INTO media.variants (asset_id, variant_key, storage_key, mime_type, size_bytes)
             VALUES (CAST(:asset AS uuid), 'thumbnail', uuidv7(), 'image/png', :size)
             RETURNING storage_key::text",
            [':asset' => $asset['assetId'], ':size' => strlen($bytes)],
        )->queryScalar();
        $this->createdStorageKeys[] = $key;
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $this->storageAdapter->write($key, $stream);
        fclose($stream);
        $item = $this->trash->moveToTrash($owner, $org, 'media.asset', $asset['assetId']);
        $withoutThumbnail = $this->media->reserveUpload(
            new MediaScope($org, $owner->accountId, (string) $owner->personId),
            'image',
            'no-thumbnail.png',
            'image/png',
            strlen($bytes),
            hash('sha256', $bytes),
        );
        $withoutThumbnail = $this->trash->moveToTrash($owner, $org, 'media.asset', $withoutThumbnail['assetId']);
        $items = array_column($this->trash->listTrash($owner, $org)['items'], 'thumbnailAvailable', 'id');
        self::assertTrue($items[$item['id']]);
        self::assertFalse($items[$withoutThumbnail['id']]);
        $adminItems = array_column($this->trash->listTrash($admin, $org)['items'], 'thumbnailAvailable', 'id');
        self::assertFalse($adminItems[$item['id']]);
        $get = function (AuthenticatedIdentity $identity, string $organizationId, string $id): ResponseInterface {
            $route = new CurrentRoute();
            $route->setRouteWithArguments(
                Route::get('/api/workspace/trash/{id}/thumbnail'),
                ['operation' => 'trash_thumbnail', 'id' => $id],
            );
            $request = (new ServerRequest())->withHeader('X-Education-Organization', $organizationId)
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity);
            return (new WorkspaceAction())($request, $route, $this->dashboard, $this->search, $this->operations, $this->trash, $this->preferences, $this->responses);
        };
        $id = (string) $item['id'];
        $response = $get($owner, $org, $id);
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('image/png', $response->getHeaderLine('Content-Type'));
        self::assertSame($bytes, $response->getBody()->getContents());
        $response->getBody()->close();
        self::assertSame(403, $get($other, $org, $id)->getStatusCode());
        self::assertSame(403, $get($external, $org, $id)->getStatusCode());
        self::assertSame(404, $get($external, $otherOrg, $id)->getStatusCode());
        self::assertSame(404, $get($admin, $org, $id)->getStatusCode());
        self::assertSame(404, $get($owner, $org, $asset['assetId'])->getStatusCode());

        $this->trash->restore($owner, $org, $id);
        self::assertSame(404, $get($owner, $org, $id)->getStatusCode());
    }

    public function testUniversalTrashConflictRenameAndS3Purge(): void
    {
        $this->enableModule('storage');
        $orgId = $this->createOrg('trash');
        $teacher = $this->createMember($orgId, 'Trash Teacher', 'education.teacher');
        $student = $this->createMember($orgId, 'Trash Student', 'education.student');

        $studentRowId = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $student['personId']],
        )->queryScalar();

        $scope = new StorageScope($orgId, $student['accountId'], $student['personId'], 'en-US', 'UTC', $studentRowId);

        // 1. Upload real file 1 to SeaweedFS S3 via StorageService
        $content1 = 'Original document bytes v1';
        $sha1 = hash('sha256', $content1);
        $ticket1 = $this->storageService->write('ticket', $scope, [
            'purpose' => 'upload',
            'path' => 'notes/essay-unique.txt',
            'expectedSha256' => $sha1,
            'expectedSize' => strlen($content1),
        ]);
        $stream1 = fopen('php://temp', 'w+b');
        fwrite($stream1, $content1);
        rewind($stream1);
        $this->storageService->uploadWithTicket((string) $ticket1['token'], $stream1, $sha1, null, $scope);
        fclose($stream1);

        $file1 = $this->storageStore->fileByPath($scope, 'notes/essay-unique.txt');
        self::assertNotNull($file1);
        $file1Id = (string) $file1['id'];
        $file1StorageKey = (string) $file1['storageKey'];
        $this->createdStorageKeys[] = $file1StorageKey;
        self::assertTrue($this->storageAdapter->exists($file1StorageKey));

        // Notification pointing to file1 -> available before trash, unavailable after trash
        $notif = $this->notifications->notify(
            $orgId,
            $student['personId'],
            'general',
            'file_shared',
            'Essay uploaded',
            resourceType: 'storage.file',
            resourceId: $file1Id,
        );
        self::assertNotNull($notif);

        // Move file1 to Trash
        $trashedFile = $this->trash->moveToTrash($student['identity'], $orgId, 'storage.file', $file1Id);
        self::assertSame('trashed', $trashedFile['restoreStatus']);
        self::assertNull($this->storageStore->fileByPath($scope, 'notes/essay-unique.txt'));

        // Hidden from Universal Search
        $searchHidden = $this->search->search($student['identity'], $orgId, ['q' => 'essay-unique']);
        self::assertSame(0, $searchHidden['total']);

        // Notification reports resourceAvailable = false
        $notifList = $this->notifications->listNotifications($student['identity'], $orgId);
        self::assertFalse($notifList['items'][0]['resourceAvailable']);

        // 2. Upload replacement file at the same path
        $content2 = 'Replacement document bytes v2';
        $sha2 = hash('sha256', $content2);
        $ticket2 = $this->storageService->write('ticket', $scope, [
            'purpose' => 'upload',
            'path' => 'notes/essay-unique.txt',
            'expectedSha256' => $sha2,
            'expectedSize' => strlen($content2),
        ]);
        $stream2 = fopen('php://temp', 'w+b');
        fwrite($stream2, $content2);
        rewind($stream2);
        $this->storageService->uploadWithTicket((string) $ticket2['token'], $stream2, $sha2, null, $scope);
        fclose($stream2);
        $file2 = $this->storageStore->fileByPath($scope, 'notes/essay-unique.txt');
        self::assertNotNull($file2);
        $this->createdStorageKeys[] = (string) $file2['storageKey'];

        // 3. Restore without renameOnConflict -> 409 restore_conflict with suggestedName
        try {
            $this->trash->restore($student['identity'], $orgId, (string) $trashedFile['id'], false);
            self::fail('Expected 409 restore_conflict.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('restore_conflict', $e->reason);
            self::assertSame('path', $e->meta['conflictField'] ?? null);
            self::assertSame((string) $file2['id'], $e->meta['existingId'] ?? null);
            self::assertNotEmpty($e->meta['suggestedName'] ?? null);
        }

        // 4. Restore with renameOnConflict = true -> succeeds and reappears in search!
        $restored = $this->trash->restore($student['identity'], $orgId, (string) $trashedFile['id'], true);
        self::assertTrue($restored['renamed']);
        $searchRestored = $this->search->search($student['identity'], $orgId, ['q' => 'essay-unique']);
        self::assertGreaterThanOrEqual(2, $searchRestored['total']);

        // 5. Media asset with real S3 object -> trash -> deletePermanent -> S3 binary purged!
        $mediaBytes = 'RIFF0000WEBPVPX8';
        $mediaSha = hash('sha256', $mediaBytes);
        $mediaScope = new MediaScope($orgId, $student['accountId'], $student['personId']);
        $reserved = $this->media->reserveUpload($mediaScope, 'image', 'trash-pic.webp', 'image/webp', strlen($mediaBytes), $mediaSha);
        $storageKey = (string) $this->db->createCommand(
            'SELECT storage_key::text FROM media.assets WHERE id=CAST(:id AS uuid)',
            [':id' => $reserved['assetId']],
        )->queryScalar();
        $this->createdStorageKeys[] = $storageKey;
        $ms = fopen('php://temp', 'w+b');
        fwrite($ms, $mediaBytes);
        rewind($ms);
        $this->storageAdapter->write($storageKey, $ms);
        fclose($ms);
        self::assertTrue($this->storageAdapter->exists($storageKey));

        $trashedMedia = $this->trash->moveToTrash($student['identity'], $orgId, 'media.asset', $reserved['assetId']);
        $purged = $this->trash->deletePermanent($student['identity'], $orgId, (string) $trashedMedia['id']);
        self::assertTrue($purged['purged']);
        self::assertFalse($this->storageAdapter->exists($storageKey));

        // 6. Draft activity -> trash -> hidden from search -> purge
        $draft = $this->activity->createActivity($teacher['identity'], $orgId, [
            'pluginCode' => 'platform-typing',
            'title' => 'Trashable Typing Draft',
            'publish' => false,
        ]);
        $trashedAct = $this->trash->moveToTrash($teacher['identity'], $orgId, 'activity.definition', (string) $draft['id']);
        self::assertSame(0, $this->search->search($teacher['identity'], $orgId, ['q' => 'Trashable Typing Draft'])['total']);
        $this->trash->deletePermanent($teacher['identity'], $orgId, (string) $trashedAct['id']);
    }

    public function testDriveListsAllOwnerPagesAndSearchesNestedFilesBeforeSlicing(): void
    {
        $org = $this->createOrg('drive-list');
        $owner = $this->createMember($org, 'File owner', 'education.teacher');
        $other = $this->createMember($org, 'Other owner', 'education.student');
        $scope = new MediaScope($org, $owner['accountId'], $owner['personId']);
        $this->db->createCommand(
            "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                original_mime, size_bytes, sha256, storage_key, status, metadata, deleted_at)
             SELECT CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'image',
                'Photo-' || n || '.png', 'image/png', n, repeat('3',64), uuidv7(), 'READY',
                CASE WHEN n = 56 THEN jsonb_build_object('folderPath','Art/Album') ELSE '{}'::jsonb END,
                CASE WHEN n = 57 THEN now() END
             FROM generate_series(1,57) n",
            [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId']],
        )->execute();
        $page = $this->media->listAssets($scope, ['folder' => '/', 'sort' => 'size', 'direction' => 'asc', 'limit' => 25, 'offset' => 50]);
        self::assertSame(55, $page['total']);
        self::assertSame(56, $page['fileCount']);
        self::assertSame(1596, $page['totalBytes']);
        self::assertSame(['Art'], $page['folders']);
        self::assertSame([51, 52, 53, 54, 55], array_column($page['items'], 'sizeBytes'));
        $nested = $this->media->listAssets($scope, ['folder' => '/Art', 'q' => 'PHOTO-56']);
        self::assertSame(['Album'], $nested['folders']);
        self::assertSame(['Photo-56.png'], array_column($nested['items'], 'originalName'));
        self::assertSame(0, $this->media->listAssets($scope, ['q' => '%'])['total']);
        self::assertSame(50, count($this->media->listAssets($scope)['items']));
        $empty = $this->media->listAssets(new MediaScope($org, $other['accountId'], $other['personId']), ['folder' => '/']);
        self::assertSame([], $empty['folders']);
        self::assertSame([], $empty['items']);
        self::assertSame(0, $empty['totalBytes']);
        $this->expectException(MediaError::class);
        $this->media->listAssets($scope, ['sort' => 'unknown']);
    }

    public function testMediaStreamRangesAndRevokedChatAccess(): void
    {
        $org = $this->createOrg('stream');
        $otherOrg = $this->createOrg('stream-other');
        $owner = $this->createMember($org, 'Media Owner', 'education.teacher');
        $viewer = $this->createMember($org, 'Media Viewer', 'education.student');
        $outsider = $this->createMember($otherOrg, 'Outside Viewer', 'education.student');
        $bytes = '0123456789';
        $asset = (string) $this->db->createCommand(
            "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind,
                original_name, original_mime, size_bytes, sha256, storage_key, status)
            VALUES (:org::uuid, :person::uuid, :account::uuid, 'voice', 'clip.ogg', 'audio/ogg', :size, :hash, uuidv7(), 'READY')
            RETURNING id::text",
            [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId'],
                ':size' => strlen($bytes), ':hash' => hash('sha256', $bytes)],
        )->queryScalar();
        $variantKey = (string) $this->db->createCommand(
            "INSERT INTO media.variants (asset_id, variant_key, storage_key, mime_type, size_bytes)
             VALUES (:asset::uuid, 'opus', uuidv7(), 'audio/opus', :size) RETURNING storage_key::text",
            [':asset' => $asset, ':size' => strlen($bytes)],
        )->queryScalar();
        $room = (string) $this->db->createCommand(
            "INSERT INTO chat.rooms (organization_id, title) VALUES (:org::uuid, 'Range test') RETURNING id::text",
            [':org' => $org],
        )->queryScalar();
        $this->db->createCommand(
            'INSERT INTO chat.members (room_id, organization_id, person_id) VALUES (:room::uuid, :org::uuid, :person::uuid)',
            [':room' => $room, ':org' => $org, ':person' => $viewer['personId']],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO chat.messages (room_id, organization_id, sender_person_id, kind, media_asset_id)
             VALUES (:room::uuid, :org::uuid, :person::uuid, 'voice', :asset::uuid)",
            [':room' => $room, ':org' => $org, ':person' => $owner['personId'], ':asset' => $asset],
        )->execute();

        $data = fopen('php://temp', 'w+b');
        self::assertIsResource($data);
        $this->createdStorageKeys[] = $variantKey;
        try {
            fwrite($data, $bytes);
            rewind($data);
            $this->storageAdapter->write($variantKey, $data);
        } finally {
            fclose($data);
        }
        $authorizer = new ChatMediaAccessAuthorizer($this->db);
        $action = function (string $operation, ServerRequest $request) use ($asset, $authorizer): ResponseInterface {
            $route = new CurrentRoute();
            $route->setRouteWithArguments(Route::get('/test'), ['operation' => $operation, 'id' => $asset]);
            return (new MediaAction())($request, $route, $this->media, $this->responses, $this->storageAdapter, $this->db, $authorizer);
        };
        $playback = static fn(string $organization, AuthenticatedIdentity $identity): ServerRequest =>
            (new ServerRequest(queryParams: ['variant' => 'opus'], headers: ['X-Education-Organization' => $organization]))
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity);
        self::assertSame(403, $action('playback', $playback($otherOrg, $outsider['identity']))->getStatusCode());

        $response = $action('playback', $playback($org, $viewer['identity']));
        self::assertSame(200, $response->getStatusCode());
        $data = $response->getBody();
        self::assertInstanceOf(DataStream::class, $data);
        $payload = $data->getData();
        parse_str((string) parse_url($payload['data']['url'], PHP_URL_QUERY), $query);
        self::assertSame('audio/opus', $payload['data']['mime']);

        $get = static fn(string $range, string $method = 'GET'): ServerRequest =>
            new ServerRequest(queryParams: $query, method: $method, headers: ['Range' => $range]);
        foreach ([
            ['bytes=2-5', 'bytes 2-5/10', '2345'],
            ['bytes=6-', 'bytes 6-9/10', '6789'],
            ['bytes=-2', 'bytes 8-9/10', '89'],
        ] as [$header, $range, $body]) {
            $response = $action('stream', $get($header));
            self::assertSame(206, $response->getStatusCode());
            self::assertSame($range, $response->getHeaderLine('Content-Range'));
            self::assertSame((string) strlen($body), $response->getHeaderLine('Content-Length'));
            self::assertSame($body, (string) $response->getBody());
        }
        $full = $action('stream', $get('bytes=0-1')->withHeader('If-Range', '"different-etag"'));
        self::assertSame(200, $full->getStatusCode());
        self::assertSame($bytes, (string) $full->getBody());
        $head = $action('stream', $get('bytes=2-5', 'HEAD'));
        self::assertSame(200, $head->getStatusCode());
        self::assertSame('10', $head->getHeaderLine('Content-Length'));
        self::assertSame('', (string) $head->getBody());
        self::assertSame('nosniff', $head->getHeaderLine('X-Content-Type-Options'));
        self::assertSame('same-origin', $head->getHeaderLine('Cross-Origin-Resource-Policy'));
        $download = $action('stream', new ServerRequest(queryParams: $query + ['download' => '1']));
        self::assertSame("attachment; filename*=UTF-8''clip.ogg", $download->getHeaderLine('Content-Disposition'));
        $this->db->createCommand(
            "UPDATE media.variants SET mime_type = 'text/html' WHERE asset_id = :asset::uuid AND variant_key = 'opus'",
            [':asset' => $asset],
        )->execute();
        $activeMime = $action('stream', $get('bytes=0-1'));
        self::assertSame(206, $activeMime->getStatusCode());
        self::assertStringStartsWith('attachment', $activeMime->getHeaderLine('Content-Disposition'));
        self::assertStringContainsString("frame-ancestors 'none'; sandbox", $activeMime->getHeaderLine('Content-Security-Policy'));
        self::assertSame('01', (string) $activeMime->getBody());
        $unsatisfiable = $action('stream', $get('bytes=25-'));
        self::assertSame(416, $unsatisfiable->getStatusCode());
        self::assertSame('bytes */10', $unsatisfiable->getHeaderLine('Content-Range'));

        $expired = MediaService::generateTicket($asset, $org, $viewer['personId'], -1);
        self::assertSame(401, $action('stream', new ServerRequest(queryParams: ['ticket' => $expired]))->getStatusCode());

        $this->db->createCommand('UPDATE chat.members SET left_at = now() WHERE room_id = :room::uuid', [':room' => $room])->execute();
        self::assertSame(403, $action('stream', $get('bytes=0-'))->getStatusCode());
        self::assertSame(403, $action('playback', $playback($org, $viewer['identity']))->getStatusCode());
    }

    public function testCompletedUploadHistoryIsIdempotentPrivateAndScoped(): void
    {
        $org = $this->createOrg('upload-history');
        $member = $this->createMember($org, 'Uploader', 'education.teacher');
        $owner = $member['identity'];
        $other = $this->createMember($org, 'Another member', 'education.teacher')['identity'];
        $batch = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        $input = [
            'actionKey' => 'media.upload', 'status' => 'completed',
            'entityType' => 'workspace.upload', 'entityId' => $batch,
            'payload' => ['filename' => 'private.jpg'], 'result' => ['name' => 'private.jpg'],
        ];
        $saved = $this->assertConcurrentWrite(
            $org,
            $member,
            fn() => $this->operations->trackOperation($owner, $org, $input),
            [json_encode($input, JSON_THROW_ON_ERROR), '', 'upload-history'],
            $batch,
        );
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM workspace.operations WHERE entity_type='workspace.upload' AND entity_id=CAST(:batch AS uuid)",
            [':batch' => $batch],
        )->queryScalar());
        self::assertSame([], $saved['payload']);
        self::assertSame([], $saved['result']);
        self::assertSame($saved, $this->operations->trackOperation($owner, $org, $input));
        self::assertNotSame($saved['id'], $this->operations->trackOperation($other, $org, $input)['id']);
        foreach ([
            [422, $org, ['status' => 'running'] + $input],
            [404, $org, ['operationId' => $saved['id'], 'status' => 'failed']],
            [403, $this->createOrg('unrelated-upload'), $input],
        ] as [$status, $target, $request]) {
            try {
                $this->operations->trackOperation($owner, $target, $request);
                self::fail('Unexpected upload history write.');
            } catch (HttpError $error) {
                self::assertSame($status, $error->status);
            }
        }
    }

    public function testMediaUploadCancelPurgesS3AndRejectsLateConfirm(): void
    {
        $orgId = $this->createOrg('mediacancel');
        $user = $this->createMember($orgId, 'Media User', 'education.teacher');
        $scope = new MediaScope($orgId, $user['accountId'], $user['personId']);

        $bytes = 'test-audio-cancel-bytes';
        $sha = hash('sha256', $bytes);
        $reserved = $this->media->reserveUpload($scope, 'voice', 'cancel-voice.ogg', 'audio/ogg', strlen($bytes), $sha);
        $assetId = $reserved['assetId'];
        $storageKey = (string) $this->db->createCommand(
            'SELECT storage_key::text FROM media.assets WHERE id=CAST(:id AS uuid)',
            [':id' => $assetId],
        )->queryScalar();
        $this->createdStorageKeys[] = $storageKey;

        // Write binary into live SeaweedFS S3 + register linked workspace operation
        $stream = fopen('php://temp', 'w+b');
        fwrite($stream, $bytes);
        rewind($stream);
        $this->storageAdapter->write($storageKey, $stream);
        fclose($stream);
        self::assertTrue($this->storageAdapter->exists($storageKey));

        $trackedOp = $this->operations->trackOperation($user['identity'], $orgId, [
            'actionKey' => 'media.upload',
            'entityType' => 'media.asset',
            'entityId' => $assetId,
            'status' => 'running',
        ]);

        // Cancel upload
        $cancelled = $this->media->cancelUpload($scope, $assetId);
        self::assertSame(MediaStatus::Cancelled->value, $cancelled['status']);
        self::assertTrue($cancelled['cancelled']);
        self::assertFalse($this->storageAdapter->exists($storageKey));

        // Linked workspace operation marked cancelled
        $opStatus = $this->db->createCommand(
            'SELECT status FROM workspace.operations WHERE id = CAST(:id AS uuid)',
            [':id' => $trackedOp['id']],
        )->queryScalar();
        self::assertSame('cancelled', $opStatus);

        // Late confirmUpload MUST fail with 409 upload_cancelled
        try {
            $this->media->confirmUpload($scope, $assetId);
            self::fail('Expected 409 upload_cancelled.');
        } catch (MediaError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('upload_cancelled', $e->reason);
        }
    }

    public function testNotificationsBulkGroupingDedupAndHonestPushStatus(): void
    {
        $orgId = $this->createOrg('notif');
        $user = $this->createMember($orgId, 'Notif User', 'education.student');

        $n1 = $this->notifications->notify($orgId, $user['personId'], 'homework', 'hw_new', 'HW 1', eventKey: 'ev-1');
        $dup = $this->notifications->notify($orgId, $user['personId'], 'homework', 'hw_new', 'HW 1 Duplicate', eventKey: 'ev-1');
        $n2 = $this->notifications->notify($orgId, $user['personId'], 'system', 'sys_info', 'Sys Info', eventKey: 'ev-2');

        self::assertNotNull($n1);
        self::assertNull($dup);
        self::assertNotNull($n2);

        $listed = $this->notifications->listNotifications($user['identity'], $orgId, ['grouped' => '1']);
        self::assertCount(2, $listed['items']);
        self::assertCount(2, $listed['groups']);
        self::assertFalse($listed['pushStatus']['configured']);
        self::assertSame('not_configured', $listed['pushStatus']['status']);

        $pushStatus = $this->notifications->pushStatus($user['identity'], $orgId);
        self::assertFalse($pushStatus['configured']);
        self::assertSame('vapid_keys_not_configured', $pushStatus['reason']);

        $bulkRead = $this->notifications->bulkRead($user['identity'], $orgId, ['ids' => [$n1['id']]]);
        self::assertSame(1, $bulkRead['updated']);
        self::assertSame(1, $bulkRead['unreadCount']);

        $bulkArchive = $this->notifications->bulkArchive($user['identity'], $orgId, ['ids' => [$n1['id'], $n2['id']]]);
        self::assertSame(2, $bulkArchive['archived']);
        self::assertSame(0, $bulkArchive['unreadCount']);
        self::assertCount(0, $this->notifications->listNotifications($user['identity'], $orgId)['items']);
        self::assertCount(2, $this->notifications->listNotifications($user['identity'], $orgId, ['includeArchived' => true])['items']);
        $restore = $this->notifications->bulkArchive($user['identity'], $orgId, ['ids' => [$n1['id']], 'archived' => false]);
        self::assertSame(1, $restore['archived']);
        $unread = $this->notifications->bulkRead($user['identity'], $orgId, ['ids' => [$n1['id']], 'read' => false]);
        self::assertSame(1, $unread['unreadCount']);
        self::assertSame(1, $this->notifications->inboxUnreadCount($user['identity'], $orgId));
    }

    public function testNotificationSearchUsesScopedHistoryBeforePagination(): void
    {
        $orgId = $this->createOrg('notif-search');
        $user = $this->createMember($orgId, 'Search User', 'education.student');
        $other = $this->createMember($orgId, 'Other Recipient', 'education.student');
        $first = $this->notifications->notify($orgId, $user['personId'], 'general', 'fixture', 'Search target 100%');
        $second = $this->notifications->notify($orgId, $user['personId'], 'general', 'fixture', 'Detail', 'Another SEARCH TARGET 100%');
        $latest = $this->notifications->notify($orgId, $user['personId'], 'media', 'media_processing_completed', 'Processing completed');
        $this->notifications->notify($orgId, $other['personId'], 'general', 'fixture', 'Search target 100%');

        self::assertNotNull($first);
        self::assertNotNull($second);
        self::assertNotNull($latest);
        $identity = $user['identity'];
        $listing = $this->notifications->listNotifications($identity, $orgId, ['limit' => 1]);
        self::assertSame([$latest['id']], array_column($listing['items'], 'id'));
        self::assertArrayNotHasKey('total', $listing);

        $query = ['q' => 'search target 100%', 'limit' => 1, 'includeTotal' => '1'];
        $page = $this->notifications->listNotifications($identity, $orgId, $query);
        self::assertSame([$second['id']], array_column($page['items'], 'id'));
        self::assertSame(2, $page['total']);
        self::assertTrue($page['hasMore']);
        self::assertSame(3, $page['unreadCount']);
        $next = $this->notifications->listNotifications($identity, $orgId, $query + ['offset' => 1]);
        self::assertSame([$first['id']], array_column($next['items'], 'id'));
        self::assertSame(2, $next['total']);
        self::assertFalse($next['hasMore']);
        $beyond = $this->notifications->listNotifications($identity, $orgId, $query + ['offset' => 2]);
        self::assertSame([], $beyond['items']);
        self::assertSame(2, $beyond['total']);

        $localized = $this->notifications->listNotifications($identity, $orgId, [
            'q' => 'Файл обработан', 'searchKinds' => 'media_processing_completed', 'includeTotal' => '1',
        ]);
        self::assertSame([$latest['id']], array_column($localized['items'], 'id'));
        self::assertSame(1, $localized['total']);

        $this->notifications->markRead($identity, $orgId, $second['id']);
        $unread = $this->notifications->listNotifications($identity, $orgId, $query + ['unreadOnly' => true]);
        self::assertSame(1, $unread['total']);
        self::assertSame([$first['id']], array_column($unread['items'], 'id'));
        $this->notifications->bulkArchive($identity, $orgId, ['ids' => [$second['id']]]);
        self::assertSame(1, $this->notifications->listNotifications($identity, $orgId, $query)['total']);
        self::assertSame(2, $this->notifications->listNotifications($identity, $orgId, $query + ['includeArchived' => true])['total']);
        self::assertSame(0, $this->notifications->listNotifications($identity, $orgId, $query + ['category' => 'media'])['total']);
    }

    public function testNotificationPreferencesResolveOrganizationBeforeGlobalAndPreserveUnchangedChannels(): void
    {
        $orgId = $this->createOrg('notification-preferences');
        $user = $this->createMember($orgId, 'Preferences User', 'education.student');
        $identity = $user['identity'];

        $defaults = array_column($this->notifications->preferences($identity, $orgId), null, 'category');
        self::assertFalse($defaults['homework']['email']);
        self::assertTrue($defaults['homework']['realtime']);
        $this->db->createCommand(
            "INSERT INTO notifications.preferences (account_id, category, realtime, email, sound)
             VALUES (CAST(:account AS uuid), 'homework', false, false, false),
                    (CAST(:account AS uuid), 'security', true, false, true)",
            [':account' => $user['accountId']],
        )->execute();

        $inherited = array_column($this->notifications->preferences($identity, $orgId), null, 'category');
        self::assertFalse($inherited['homework']['realtime']);
        self::assertFalse($inherited['homework']['email']);
        self::assertTrue($inherited['security']['email']);

        $this->notifications->updatePreference($identity, $orgId, ['category' => 'homework', 'realtime' => true]);
        $this->db->createCommand(
            "UPDATE notifications.preferences SET email = true, realtime = false
             WHERE account_id = CAST(:account AS uuid) AND category = 'homework'
               AND organization_id = '00000000-0000-0000-0000-000000000000'::uuid",
            [':account' => $user['accountId']],
        )->execute();
        $overrides = array_column($this->notifications->updatePreference($identity, $orgId, ['category' => 'homework', 'sound' => true])['items'], null, 'category');
        self::assertTrue($overrides['homework']['realtime']);
        self::assertFalse($overrides['homework']['email']);
        self::assertTrue($overrides['homework']['sound']);

        $security = array_column($this->notifications->updatePreference($identity, $orgId, ['category' => 'security', 'email' => false])['items'], null, 'category');
        self::assertTrue($security['security']['email']);
    }

    public function testWebPushQueueDeduplicatesAndClosesJobsAfterBrowserRevocation(): void
    {
        $org = $this->createOrg('push');
        $user = $this->createMember($org, 'Push User', 'education.student');
        $keys = VAPID::createVapidKeys();
        $environment = [
            'WEB_PUSH_ENABLED' => '1',
            'WEB_PUSH_VAPID_SUBJECT' => 'mailto:fixture@example.test',
            'WEB_PUSH_VAPID_PUBLIC_KEY' => $keys['publicKey'],
            'WEB_PUSH_VAPID_PRIVATE_KEY' => $keys['privateKey'],
            'WEB_PUSH_ALLOWED_HOSTS' => 'example.test',
        ];
        $original = [];
        foreach ($environment as $name => $value) {
            $original[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        try {
            self::assertNull(WebPushDelivery::allowedHost('http://example.test/subscription'));
            self::assertNull(WebPushDelivery::allowedHost('https://other.example.test/subscription'));
            $subscription = $this->notifications->registerPushSubscription($user['identity'], $org, [
                'endpoint' => 'https://example.test/subscription',
                'p256dh' => $keys['publicKey'],
                'authSecret' => str_repeat('a', 22),
            ]);
            self::assertTrue($this->notifications->pushStatus($user['identity'], $org)['active']);
            $this->notifications->updatePreference($user['identity'], $org, ['category' => 'assessment', 'webPush' => false]);
            $this->notifications->notify($org, $user['personId'], 'assessment', 'test', 'Disabled');
            $this->notifications->notify($org, $user['personId'], 'general', 'test', 'First', eventKey: 'push-repeat');
            $this->notifications->notify($org, $user['personId'], 'general', 'test', 'Repeat', eventKey: 'push-repeat');
            $this->notifications->notify($org, $user['personId'], 'general', 'test', 'Expired lease');
            $id = [':id' => $subscription['id']];
            $count = $this->db->createCommand('SELECT count(*) FROM notifications.push_deliveries WHERE subscription_id = CAST(:id AS uuid)', $id)->queryScalar();
            self::assertSame(2, (int) $count);
            $token = $this->db->createCommand(
                "SELECT click_token::text FROM notifications.push_deliveries d
                 JOIN notifications.items n ON n.id = d.notification_id
                 WHERE d.subscription_id = CAST(:id AS uuid) AND n.title = 'First'",
                $id,
            )->queryScalar();
            self::assertIsString($token);
            $click = $this->notifications->resolvePushClick($user['identity'], $token);
            self::assertSame($org, $click['organizationId']);
            self::assertSame('First', $click['item']['title']);
            $other = $this->createMember($org, 'Unrelated Push User', 'education.student');
            try {
                $this->notifications->resolvePushClick($other['identity'], $token);
                self::fail('Push delivery link was visible to another account.');
            } catch (HttpError $error) {
                self::assertSame(404, $error->status);
            }
            $this->db->createCommand("UPDATE notifications.push_deliveries d SET attempts = 5, lease_until = now() - interval '1 second'
                FROM notifications.items n WHERE n.id = d.notification_id AND d.subscription_id = CAST(:id AS uuid) AND n.title = 'Expired lease'", $id)->execute();
            $this->notifications->revokePushSubscription($user['identity'], $org, $subscription['id']);
            self::assertSame(2, (new WebPushDelivery($this->db, $this->permissions))->process(2));
            $outcomes = $this->db->createCommand('SELECT outcome FROM notifications.push_deliveries WHERE subscription_id = CAST(:id AS uuid) ORDER BY outcome', $id)->queryColumn();
            self::assertSame(['failed', 'skipped'], $outcomes);
        } finally {
            foreach ($original as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }

    public function testQuietHoursUseTheRecipientTimezoneAndHandleMidnight(): void
    {
        $org = $this->createOrg('quiet');
        $user = $this->createMember($org, 'Quiet User', 'education.student');
        $settings = $this->notifications->updateDeliverySettings($user['identity'], $org, [
            'timezone' => 'Asia/Yekaterinburg',
            'quietStart' => '22:00',
            'quietEnd' => '08:00',
            'displayToasts' => true,
            'vibrate' => false,
        ]);
        self::assertSame('22:00', $settings['quietStart']);
        self::assertSame('08:00', $settings['quietEnd']);
        $query = 'SELECT EXTRACT(epoch FROM notifications.quiet_until(d, CAST(:now AS timestamptz)))::int
                  FROM notifications.delivery_settings d
                  WHERE account_id = CAST(:account AS uuid) AND organization_id = CAST(:org AS uuid)';
        $scope = [':account' => $user['accountId'], ':org' => $org];
        $expected = strtotime('2026-12-05T03:00:00Z');
        foreach (['2026-12-04T18:00:00Z', '2026-12-04T20:00:00Z'] as $at) {
            self::assertSame($expected, (int) $this->db->createCommand($query, [...$scope, ':now' => $at])->queryScalar());
        }
        self::assertNull($this->db->createCommand($query, [...$scope, ':now' => '2026-12-05T03:00:00Z'])->queryScalar());
    }

    public function testWorkspacePrivacyExportAndIdempotentErasure(): void
    {
        $orgId = $this->createOrg('privacy');
        $user = $this->createMember($orgId, 'Privacy User', 'core.admin');

        $this->preferences->set($user['identity'], $orgId, ['key' => 'sidebar', 'value' => 'collapsed']);
        $this->operations->execute($user['identity'], $orgId, [
            'actionKey' => 'workspace.preference.set',
            'mode' => 'immediate',
            'payload' => ['key' => 'localeHint', 'value' => 'ru'],
        ]);

        $reqId = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        $export = $this->exporter->export(new PersonalDataExportContext(
            $user['personId'],
            $reqId,
            $user['personId'],
            $user['accountId'],
            null,
            new DateTimeImmutable(),
        ));
        $sectionsByCode = [];
        foreach ($export->sections as $section) {
            $sectionsByCode[$section->contributorCode] = $section;
        }
        self::assertArrayHasKey('workspace.export', $sectionsByCode);
        self::assertNotEmpty($sectionsByCode['workspace.export']->records);

        $itemId = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        self::assertTrue($this->erasureHandler->owns($user['personId'], $user['personId']));
        $res1 = $this->erasureHandler->execute($user['personId'], $user['personId'], 'delete', $itemId);
        $res2 = $this->erasureHandler->execute($user['personId'], $user['personId'], 'delete', $itemId);
        self::assertSame('deleted', $res1);
        self::assertSame('deleted', $res2);
        self::assertSame('deleted', $this->erasureHandler->reconcile($itemId));

        $prefCount = (int) $this->db->createCommand(
            'SELECT count(*) FROM workspace.preferences WHERE account_id = CAST(:a AS uuid)',
            [':a' => $user['accountId']],
        )->queryScalar();
        $opCount = (int) $this->db->createCommand(
            'SELECT count(*) FROM workspace.operations WHERE account_id = CAST(:a AS uuid)',
            [':a' => $user['accountId']],
        )->queryScalar();
        self::assertSame(0, $prefCount);
        self::assertSame(0, $opCount);

        $this->db->createCommand('DELETE FROM workspace.privacy_receipts WHERE item_id = CAST(:i AS uuid)', [':i' => $itemId])->execute();
    }

    public function testDriveReprocessingIsOwnerOnlyAndPreservesRunningWork(): void
    {
        $org = $this->createOrg('drive-retry');
        $owner = $this->createMember($org, 'Owner', 'education.teacher');
        $other = $this->createMember($org, 'Another user', 'education.teacher');
        $scope = new MediaScope($org, $owner['accountId'], $owner['personId']);
        $id = (string) $this->db->createCommand(
            "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                original_mime, size_bytes, sha256, storage_key, status, media_state)
             VALUES (:org::uuid, :person::uuid, :account::uuid, 'image', 'retry.jpg', 'image/jpeg',
                42, repeat('a',64), uuidv7(), 'READY', 'FAILED') RETURNING id::text",
            [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId']],
        )->queryScalar();
        try {
            $this->media->reprocess(new MediaScope($org, $other['accountId'], $other['personId']), $id);
            self::fail('Another user must not be able to start processing.');
        } catch (MediaError $error) {
            self::assertSame(403, $error->status);
        }
        self::assertSame('FAILED', $this->media->listAssets($scope)['items'][0]['mediaState']);
        self::assertSame('PENDING', $this->media->reprocess($scope, $id)['mediaState']);
        self::assertSame('PENDING', $this->media->reprocess($scope, $id)['mediaState']);
        $params = [':id' => $id];
        self::assertSame(1, $this->db->createCommand(
            "UPDATE media.processing_jobs SET state='RUNNING', worker_id='test-worker',
                lease_expires_at=now()+interval '1 minute' WHERE asset_id=:id::uuid",
            $params,
        )->execute());
        $this->db->createCommand(
            "UPDATE media.assets SET media_state='PROCESSING' WHERE id=:id::uuid",
            $params,
        )->execute();
        self::assertSame('PROCESSING', $this->media->reprocess($scope, $id)['mediaState']);
        self::assertSame('test-worker', $this->db->createCommand(
            "SELECT worker_id FROM media.processing_jobs WHERE asset_id=:id::uuid AND state='RUNNING'",
            $params,
        )->queryScalar());
    }

    public function testMediaInboxResolvesCurrentFileNamesOnlyForLivePersonalTargets(): void
    {
        $org = $this->createOrg('media-inbox');
        $owner = $this->createMember($org, 'Owner', 'education.student');
        $other = $this->createMember($org, 'Other', 'education.student');
        $foreign = $this->createOrg('foreign-inbox');
        $scope = new MediaScope($org, $owner['accountId'], $owner['personId']);
        $ids = [];
        foreach ([
            ['one.jpg', $org, $owner, 'READY'],
            ['two.jpg', $org, $owner, 'FAILED'],
            ['private.jpg', $org, $other, 'READY'],
            ['foreign.jpg', $foreign, $owner, 'READY'],
            ['cancelled.jpg', $org, $owner, 'CANCELLED'],
        ] as [$name, $organization, $member, $status]) {
            $id = (string) $this->db->createCommand(
                "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind,
                   original_name, original_mime, size_bytes, sha256, storage_key, status, media_state)
                 VALUES (:org::uuid, :person::uuid, :account::uuid, 'image', :name, 'image/jpeg',
                   42, :hash, uuidv7(), :status, :state) RETURNING id::text",
                [':org' => $organization, ':person' => $member['personId'], ':account' => $member['accountId'],
                    ':name' => $name, ':hash' => hash('sha256', $name),
                    ':status' => $status === 'CANCELLED' ? 'CANCELLED' : 'READY', ':state' => $status],
            )->queryScalar();
            $ids[$name] = $id;
            $kind = $status === 'FAILED' ? 'media_processing_failed' : 'media_processing_completed';
            $notice = $this->notifications->notify(
                $org,
                $owner['personId'],
                'media',
                $kind,
                'Processing status',
                resourceType: 'media.asset',
                resourceId: $id,
                resourcePath: '/drive',
                accountId: $owner['accountId'],
                groupKey: 'media:' . $id,
            );
            self::assertNotNull($notice);
            self::assertArrayNotHasKey('fileName', $notice);
        }

        $list = fn() => $this->notifications->listNotifications($owner['identity'], $org, ['grouped' => '1']);
        $inbox = $list();
        $entries = array_column($inbox['items'], null, 'resourceId');
        self::assertCount(5, $entries);
        self::assertSame('one.jpg', $entries[$ids['one.jpg']]['fileName']);
        self::assertSame('two.jpg', $entries[$ids['two.jpg']]['fileName']);
        foreach (['private.jpg', 'foreign.jpg', 'cancelled.jpg'] as $unavailable) {
            self::assertFalse($entries[$ids[$unavailable]]['resourceAvailable']);
            self::assertStringNotContainsString($unavailable, json_encode($inbox, JSON_THROW_ON_ERROR));
        }
        foreach ($inbox['groups'] as $group) {
            self::assertSame($entries[$group['items'][0]['resourceId']], $group['items'][0]);
        }
        self::assertSame([], $this->notifications->listNotifications($other['identity'], $org)['items']);
        $this->media->renameAsset($scope, $ids['one.jpg'], 'renamed.jpg');
        $this->trash->moveToTrash($owner['identity'], $org, 'media.asset', $ids['two.jpg']);
        $after = $list();
        self::assertSame(['renamed.jpg'], array_column($after['items'], 'fileName'));
        self::assertStringNotContainsString('two.jpg', json_encode($after, JSON_THROW_ON_ERROR));
    }

    public function testMediaCompletionsOnlyRefreshTheInboxAndFailuresNeverExposeFileInformation(): void
    {
        $org = $this->createOrg('media-notices');
        $member = $this->createMember($org, 'Media Owner', 'education.student');
        $account = $member['accountId'];
        $person = $member['personId'];
        $notice = $this->notifications->notify(
            $org,
            $person,
            'media',
            'media_processing_completed',
            'private.jpg',
            body: 'Private folder',
            accountId: $account,
        );
        self::assertIsArray($notice);
        $saved = $this->db->createCommand(
            "SELECT e.payload::text FROM realtime.outbox_events e
             JOIN notifications.items i ON i.id::text = e.aggregate_id AND i.organization_id = e.organization_id
             WHERE i.id = CAST(:id AS uuid) AND e.event_type = 'notification.created'",
            [':id' => $notice['id']],
        )->queryScalar();
        self::assertIsString($saved);
        $payload = json_decode($saved, true, flags: JSON_THROW_ON_ERROR);
        self::assertFalse($payload['present']);
        self::assertSame($account, $payload['targetAccountId']);
        self::assertArrayNotHasKey('kind', $payload);
        self::assertStringNotContainsString('private.jpg', $saved);

        $events = $this->notifications->notifyBatch(
            $org,
            [$person],
            'media',
            'media_processing_failed',
            'private.jpg',
            body: 'Private folder',
            accountId: $account,
        );
        self::assertCount(1, $events);
        $client = RealtimeService::clientEvent($events[0]->toArray());
        self::assertTrue($client['payload']['present']);
        self::assertSame('media_processing_failed', $client['payload']['kind']);
        self::assertArrayNotHasKey('targetAccountId', $client['payload']);
        self::assertStringNotContainsString('private.jpg', json_encode($client, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('Private folder', json_encode($client, JSON_THROW_ON_ERROR));
    }

    public function testNotificationRecipientEligibilityDeduplicationAndProductEmail(): void
    {
        $org = $this->createOrg('notif');
        $member = $this->createMember($org, 'Notification Member', 'education.student');
        $outsider = $this->createMember($this->createOrg('notif-outside'), 'Notification Outsider', 'education.student');

        self::assertNull($this->notifications->notify(
            $org,
            $outsider['personId'],
            'homework',
            'homework_published',
            'Should not be stored',
        ));
        self::assertNull($this->notifications->notify(
            $org,
            $member['personId'],
            'homework',
            'homework_published',
            'Wrong account',
            accountId: $outsider['accountId'],
        ));

        $created = $this->notifications->notify(
            $org,
            $member['personId'],
            'not-a-category',
            'media_processing_failed',
            'Media failure',
            eventKey: 'test:media-failure:' . bin2hex(random_bytes(4)),
        );
        self::assertIsArray($created);
        self::assertSame('media', $created['category']);

        $duplicate = $this->notifications->notify(
            $org,
            $member['personId'],
            'media',
            'media_processing_failed',
            'Media failure',
            eventKey: 'test:media-failure-duplicate',
        );
        $sameEvent = $this->notifications->notify(
            $org,
            $member['personId'],
            'media',
            'media_processing_failed',
            'Media failure',
            eventKey: 'test:media-failure-duplicate',
        );
        self::assertIsArray($duplicate);
        self::assertNull($sameEvent);

        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'left', left_at = now()
             WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)",
            [':org' => $org, ':person' => $member['personId']],
        )->execute();
        self::assertNull($this->notifications->notify(
            $org,
            $member['personId'],
            'homework',
            'homework_published',
            'Membership ended',
        ));

        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'active', left_at = NULL
             WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)",
            [':org' => $org, ':person' => $member['personId']],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO core.auth_identifiers
                (account_id, identifier_type, value, normalized_value, is_primary, can_login, can_recover, verified_at)
             VALUES (CAST(:account AS uuid), 'email', 'notification-test@example.test',
                'notification-test@example.test', true, true, true, now())",
            [':account' => $member['accountId']],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO notifications.preferences
                (account_id, organization_id, category, in_app, realtime, web_push, email, sound)
             VALUES (CAST(:account AS uuid), CAST(:org AS uuid), 'homework', true, true, false, true, false)",
            [':account' => $member['accountId'], ':org' => $org],
        )->execute();
        $previousBase = getenv('NOTIFICATIONS_EMAIL_LINK_BASE');
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE=https://platform.test');
        try {
            $emailed = $this->notifications->notify(
                $org,
                $member['personId'],
                'homework',
                'homework_published',
                'Algebra homework',
                resourcePath: '/student/homework/123',
                eventKey: 'test:notification-email',
                accountId: $member['accountId'],
            );
            self::assertIsArray($emailed);
            $queued = (int) $this->db->createCommand(
                "SELECT count(*) FROM core.outbox_events
                 WHERE aggregate_id = :id AND event_type = 'communication.email.requested'",
                [':id' => $emailed['id']],
            )->queryScalar();
            self::assertSame(1, $queued);
        } finally {
            if ($previousBase === false) {
                putenv('NOTIFICATIONS_EMAIL_LINK_BASE');
            } else {
                putenv('NOTIFICATIONS_EMAIL_LINK_BASE=' . $previousBase);
            }
        }
    }

    public function testNotificationOwnershipCannotBeBypassedByNotificationId(): void
    {
        $org = $this->createOrg('notification-ownership');
        $owner = $this->createMember($org, 'Notification Owner', 'education.student');
        $other = $this->createMember($org, 'Notification Other', 'education.student');
        $foreignOrg = $this->createOrg('notification-foreign');
        $foreigner = $this->createMember($foreignOrg, 'Notification Foreigner', 'education.student');

        $notification = $this->notifications->notify(
            $org,
            $owner['personId'],
            'homework',
            'homework_published',
            'Private assignment',
            eventKey: 'test:ownership:' . bin2hex(random_bytes(4)),
        );
        self::assertIsArray($notification);

        try {
            $this->notifications->markRead($other['identity'], $org, $notification['id']);
            self::fail('Another member must not mutate a notification by ID.');
        } catch (\App\Shared\Application\HttpError $error) {
            self::assertSame(404, $error->status);
        }
        self::assertCount(0, $this->notifications->listNotifications($other['identity'], $org)['items']);
        $read = $this->notifications->markRead($owner['identity'], $org, $notification['id']);
        self::assertSame(0, $read['unreadCount']);

        try {
            $this->notifications->listNotifications($foreigner['identity'], $org);
            self::fail('Another organization must not read this inbox.');
        } catch (\App\Shared\Application\HttpError $error) {
            self::assertContains($error->status, [403, 404]);
        }
    }

    public function testPushSubscriptionLifecycleIsAccountScoped(): void
    {
        $org = $this->createOrg('push');
        $first = $this->createMember($org, 'Push First', 'education.student');
        $second = $this->createMember($org, 'Push Second', 'education.student');
        $otherOrg = $this->createOrg('push-other');
        $outsider = $this->createMember($otherOrg, 'Push Outsider', 'education.student');

        $vapid = \Minishlink\WebPush\VAPID::createVapidKeys();
        $previous = [];
        foreach ([
            'WEB_PUSH_ENABLED' => '1',
            'WEB_PUSH_VAPID_SUBJECT' => 'mailto:push-test@example.test',
            'WEB_PUSH_VAPID_PUBLIC_KEY' => $vapid['publicKey'],
            'WEB_PUSH_VAPID_PRIVATE_KEY' => $vapid['privateKey'],
            'WEB_PUSH_ALLOWED_HOSTS' => 'push.example.test',
        ] as $name => $value) {
            $previous[$name] = getenv($name);
            putenv($name . '=' . $value);
        }
        $endpoint = 'https://push.example.test/send/' . bin2hex(random_bytes(12));
        $key = rtrim(strtr(base64_encode(random_bytes(65)), '+/', '-_'), '=');
        $auth = rtrim(strtr(base64_encode(random_bytes(16)), '+/', '-_'), '=');
        try {
            $created = $this->notifications->registerPushSubscription($first['identity'], $org, [
                'endpoint' => $endpoint,
                'p256dh' => $key,
                'authSecret' => $auth,
                'deviceLabel' => 'Test browser',
            ]);
            self::assertTrue($created['registered']);
            $listed = $this->notifications->pushSubscriptions($first['identity'], $org);
            self::assertCount(1, $listed['items']);
            self::assertArrayNotHasKey('endpoint', $listed['items'][0]);
            self::assertArrayNotHasKey('p256dh', $listed['items'][0]);
            $status = $this->notifications->pushStatus($first['identity'], $org);
            self::assertTrue($status['configured']);
            self::assertTrue($status['active']);

            $reassigned = $this->notifications->registerPushSubscription($second['identity'], $org, [
                'endpoint' => $endpoint,
                'p256dh' => $key,
                'authSecret' => $auth,
                'deviceLabel' => 'Second account browser',
            ]);
            self::assertTrue($reassigned['registered']);
            self::assertCount(0, $this->notifications->pushSubscriptions($first['identity'], $org)['items']);
            self::assertCount(1, $this->notifications->pushSubscriptions($second['identity'], $org)['items']);

            try {
                $this->notifications->pushSubscriptions($outsider['identity'], $org);
                self::fail('Listing another organization Push subscriptions must be rejected.');
            } catch (\App\Shared\Application\HttpError $error) {
                self::assertContains($error->status, [403, 404]);
            }

            $this->notifications->revokePushSubscription($second['identity'], $org, $reassigned['id']);
            self::assertCount(0, $this->notifications->pushSubscriptions($second['identity'], $org)['items']);
        } finally {
            foreach ($previous as $name => $value) {
                putenv($value === false ? $name : $name . '=' . $value);
            }
        }
    }
}
