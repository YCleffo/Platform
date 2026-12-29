<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityEngineService;
use App\Api\Shared\ResponseFactory;
use App\Chat\Application\ChatAccess;
use App\Chat\Application\ChatService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Auth\Application\AuthenticationService;
use App\Core\Auth\Application\OpaqueTokenService;
use App\Core\Client\Application\ClientContextResolver;
use App\Core\Client\Domain\ClientContext;
use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Messaging\Application\OutboxEvent;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataExporter;
use App\Core\Privacy\Application\CorePrivacyContributorCoverage;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\PersonalDataContributorRegistry;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\DeviceManagement\Application\DeviceAccess;
use App\DeviceManagement\Application\DeviceError;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Workspace\Infrastructure\WorkspaceRetention;
use App\Environment;
use App\Media\Api\MediaAction;
use App\Media\Application\DriveFolderPrivacy;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaCleanupService;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Media\Domain\MediaStatus;
use App\Notifications\Application\NotificationAccess;
use App\Notifications\Application\NotificationPrivacy;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\WebPushDelivery;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\StorageAccess;
use App\Storage\Application\StorageService;
use App\Storage\Application\StorageStore;
use App\Workspace\Application\TrashProviderInterface;
use App\Workspace\Application\TrashProviderRegistry;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspacePreferencesService;
use App\Workspace\Api\WorkspaceAction;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use App\Workspace\Domain\WorkspaceAccess;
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
use Yiisoft\Injector\Injector;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class Platform12WorkspaceTest extends TestCase
{
    private \Psr\Container\ContainerInterface $container;
    private ConnectionInterface $db;
    private ModuleRepository $modules;
    private WorkspaceDashboardService $dashboard;
    private WorkspaceSearchService $search;
    private WorkspaceOperationService $operations;
    private WorkspaceTrashService $trash;
    private WorkspacePreferencesService $preferences;
    private NotificationsService $notifications;
    private WebPushDelivery $webPush;
    private ProductNotificationEmailGuard $emailGuard;
    private MediaService $media;
    private MediaCleanupService $mediaCleanup;
    private AuthenticationService $authentication;
    private ClientContextResolver $clients;
    private OrganizationRepository $organizations;
    private MediaAccessAuthorizer $mediaAuthorizer;
    private ResponseFactory $responses;
    private StorageAccess $storageAccess;
    private StorageService $storageService;
    private StorageStore $storageStore;
    private StorageFileAdapter $storageAdapter;
    private StorageCleanup $storageCleanup;
    private \App\Storage\Infrastructure\S3ClientFactory $storageClients;
    /** @var list<string> */
    private array $cleanupPaths = [];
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
        $container = $this->container = $runner->getContainer();

        $this->db = $container->get(ConnectionInterface::class);
        $this->modules = $container->get(ModuleRepository::class);
        $this->dashboard = $container->get(WorkspaceDashboardService::class);
        $this->search = $container->get(WorkspaceSearchService::class);
        $this->operations = $container->get(WorkspaceOperationService::class);
        $this->trash = $container->get(WorkspaceTrashService::class);
        $this->preferences = $container->get(WorkspacePreferencesService::class);
        $this->notifications = $container->get(NotificationsService::class);
        $this->webPush = $container->get(WebPushDelivery::class);
        $this->emailGuard = $container->get(ProductNotificationEmailGuard::class);
        $this->media = $container->get(MediaService::class);
        $this->mediaCleanup = $container->get(MediaCleanupService::class);
        $this->authentication = $container->get(AuthenticationService::class);
        $this->clients = $container->get(ClientContextResolver::class);
        $this->organizations = $container->get(OrganizationRepository::class);
        $this->mediaAuthorizer = $container->get(MediaAccessAuthorizer::class);
        $this->responses = $container->get(ResponseFactory::class);
        $this->storageAccess = $container->get(StorageAccess::class);
        $this->storageService = $container->get(StorageService::class);
        $this->storageStore = $container->get(StorageStore::class);
        $this->storageAdapter = $container->get(StorageFileAdapter::class);
        $this->storageCleanup = $container->get(StorageCleanup::class);
        $this->storageClients = $container->get(\App\Storage\Infrastructure\S3ClientFactory::class);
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
        foreach ($this->cleanupPaths as $path) {
            $this->db->createCommand('DELETE FROM storage.object_cleanup WHERE object_key=:path', [':path' => $path])->execute();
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
    private function createMember(string $orgId, string $name, string $roleCode, string $locale = 'ru-RU'): array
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

        /** @var list<string> $perms */
        $perms = $this->db->createCommand(
            'SELECT DISTINCT p.code FROM core.account_roles ar
             JOIN core.role_permissions rp ON rp.role_id = ar.role_id
             JOIN core.permissions p ON p.id = rp.permission_id
             WHERE ar.account_id = CAST(:a AS uuid)',
            [':a' => $accountId],
        )->queryColumn();

        $identity = new AuthenticatedIdentity($accountId, $personId, $sessionId, [$roleCode], $perms, $locale, 'UTC');
        return ['personId' => $personId, 'accountId' => $accountId, 'sessionId' => $sessionId, 'identity' => $identity];
    }

    public function testModuleAccessRequiresTheCurrentPersonBoundToTheSessionAccount(): void
    {
        $this->enableModule('device_management');
        $org = $this->createOrg('bound-person');
        $actor = $this->createMember($org, 'Actor', 'core.superadmin')['identity'];
        $peer = $this->createMember($org, 'Peer', 'core.superadmin');
        $checks = [
            'activity' => [HttpError::class, fn(AuthenticatedIdentity $id) => $this->container->get(ActivityAccess::class)->assertAccess($id, $org, 'activity.use')],
            'chat' => [HttpError::class, fn(AuthenticatedIdentity $id) => $this->container->get(ChatAccess::class)->assertAccess($id, $org, 'chat.use')],
            'notifications' => [HttpError::class, fn(AuthenticatedIdentity $id) => $this->container->get(NotificationAccess::class)->assertAccess($id, $org)],
            'education' => [EducationError::class, fn(AuthenticatedIdentity $id) => $this->container->get(EducationAccess::class)->assertActiveAccount($id)],
            'devices' => [DeviceError::class, fn(AuthenticatedIdentity $id) => $this->container->get(DeviceAccess::class)->assertAvailable($id, $org)],
        ];
        $allow = static function () use ($actor, $checks): void {
            foreach ($checks as $module => [, $check]) {
                self::assertSame($actor->personId, $check($actor), $module);
            }
        };
        $reject = static function (AuthenticatedIdentity $identity) use ($checks): void {
            foreach ($checks as $module => [$expectedError, $check]) {
                try {
                    $check($identity);
                    self::fail("{$module} accepted an invalid account/person binding.");
                } catch (HttpError | EducationError | DeviceError $error) {
                    self::assertSame($expectedError, $error::class, $module);
                    self::assertSame(403, $error->status, $module);
                    self::assertSame('access_denied', $error->reason, $module);
                }
            }
        };
        $allow();
        foreach ([null, '', $peer['personId']] as $personId) {
            $reject(new AuthenticatedIdentity(
                $actor->accountId,
                $personId,
                $actor->sessionId,
                $actor->roles,
                $actor->permissions,
                $actor->locale,
                $actor->timezone,
            ));
        }
        $params = [':account' => $actor->accountId];
        $this->db->createCommand('UPDATE core.accounts SET disabled_at=now() WHERE id=:account', $params)->execute();
        $reject($actor);
        $this->db->createCommand(
            "UPDATE core.accounts SET disabled_at=NULL, locked_until=now()+interval '5 minutes' WHERE id=:account",
            $params,
        )->execute();
        $reject($actor);
        $this->db->createCommand('UPDATE core.accounts SET locked_until=NULL WHERE id=:account', $params)->execute();
        $allow();
    }

    public function testModuleAccessRequiresCurrentMembershipEvenForSuperadmins(): void
    {
        $org = $this->createOrg('access');
        $other = $this->createOrg('other');
        $member = $this->createMember($org, 'Member', 'core.superadmin');
        $identity = $member['identity'];
        $checks = [
            'activity' => fn(string $id) => $this->container->get(ActivityAccess::class)->assertAccess($identity, $id, 'activity.use'),
            'chat' => fn(string $id) => $this->container->get(ChatAccess::class)->assertAccess($identity, $id, 'chat.use'),
            'notifications' => fn(string $id) => $this->container->get(NotificationAccess::class)->assertAccess($identity, $id),
            'workspace' => fn(string $id) => $this->container->get(WorkspaceAccess::class)->assertAccess($identity, $id),
        ];
        $reject = static function (string $id, int $status, string $reason) use ($checks): void {
            foreach ($checks as $module => $check) {
                try {
                    $check($id);
                    self::fail("{$module} accepted an invalid organization scope.");
                } catch (HttpError $error) {
                    self::assertSame($status, $error->status, $module);
                    self::assertSame($reason, $error->reason, $module);
                }
            }
        };
        foreach ($checks as $module => $check) {
            self::assertSame($member['personId'], $check(strtoupper($org)), $module);
        }
        $reject($org . "\n", 422, 'invalid_uuid');
        $reject($other, 403, 'organization_access_denied');

        $step = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                'DELETE FROM core.account_roles WHERE account_id = :account',
                [':account' => $member['accountId']],
            )->execute();
            $reject($org, 403, 'access_denied');
        } finally {
            $step->rollBack();
        }
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'left', left_at = now()
             WHERE person_id = :person AND organization_id = :org",
            [':person' => $member['personId'], ':org' => $org],
        )->execute();
        $reject($org, 403, 'organization_access_denied');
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

        $this->notifications->notify($orgId, $student['personId'], new NotificationRequest('homework', 'homework_published', 'New Algebra HW'));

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

    public function testSearchAndDashboardApplyFeatureFlagsBeforeCountingEveryOrganization(): void
    {
        foreach (['activity', 'media', 'device_management', 'education'] as $module) {
            $this->enableModule($module);
        }
        $first = $this->createOrg('search-flags-a');
        $second = $this->createOrg('search-flags-b');
        $teacher = $this->createMember($first, 'Scoped Teacher', 'education.teacher')['identity'];
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                'INSERT INTO core.organization_memberships (organization_id,person_id) VALUES (:org,:person)',
                [':org' => $second, ':person' => $teacher->personId],
            )->execute();
            foreach ([$first, $second] as $index => $org) {
                $params = [':org' => $org, ':account' => $teacher->accountId, ':person' => $teacher->personId];
                $this->db->createCommand(
                    'INSERT INTO education.teachers (organization_id,account_id,person_id) VALUES (:org,:account,:person)',
                    $params,
                )->execute();
                $this->db->createCommand(
                    "INSERT INTO device_management.devices (organization_id,owner_account_id,owner_person_id,name,number,status)
                     VALUES (:org,:account,:person,'Scoped Device',:number,'ERROR')",
                    [...$params, ':number' => '40' . $index],
                )->execute();
                $this->db->createCommand(
                    "INSERT INTO media.assets (organization_id,owner_person_id,owner_account_id,kind,original_name,
                        original_mime,size_bytes,sha256,storage_key,status)
                     VALUES (:org,:person,:account,'image','Scoped File.png','image/png',1,repeat('5',64),uuidv7(),'READY')",
                    $params,
                )->execute();
                $this->activity->createActivity($teacher, $org, ['pluginCode' => 'platform-typing', 'title' => 'Scoped Practice']);
            }
            $search = fn(string $category, string $org, string $scope = 'global') => $this->search->search(
                $teacher,
                $org,
                ['q' => 'Scoped', 'scope' => $scope, 'category' => $category, 'limit' => 1],
            );
            $flag = function (string $code, array $config, bool $enabled = true): void {
                $this->db->createCommand(
                    'INSERT INTO core.feature_flags (code,enabled,rollout_percent,config) VALUES (:code,:enabled,100,CAST(:config AS jsonb))
                     ON CONFLICT (code) DO UPDATE SET enabled=EXCLUDED.enabled, config=EXCLUDED.config',
                    [':code' => $code, ':enabled' => $enabled, ':config' => json_encode($config, JSON_THROW_ON_ERROR)],
                )->execute();
            };
            foreach (['documents' => 'module.media', 'devices' => 'module.device_management', 'activities' => 'module.activity'] as $category => $code) {
                $both = $search($category, $first);
                self::assertSame(2, $both['total'], $category);
                self::assertTrue($both['hasMore']);
                $flag($code, ['organizations' => [$second => false]]);
                $visible = $search($category, $first);
                self::assertSame(1, $visible['total'], $category);
                self::assertSame(1, $visible['facets'][$category]);
                self::assertSame([$first], array_column($visible['items'], 'organizationId'));
                self::assertFalse($visible['hasMore']);
                self::assertSame(0, $search($category, $second, 'organization')['total']);
                self::assertSame(1, $search($category, $first, 'organization')['total']);
            }
            $drive = fn(string $org) => array_column($this->search->search(
                $teacher,
                $org,
                ['q' => 'drive', 'category' => 'sections'],
            )['items'], 'route');
            self::assertContains('/drive', $drive($first));
            foreach (['ru-RU' => 'Диск', 'en-US' => 'Drive'] as $tag => $expectedTitle) {
                $locale = $this->clients->resolve(new ServerRequest(headers: ['X-Client-Locale' => $tag]))->locale;
                $sections = $this->search->search($teacher, $first, ['q' => 'drive', 'category' => 'sections'], $locale);
                self::assertSame($expectedTitle, array_column($sections['items'], 'title', 'route')['/drive']);
                $ru = $tag === 'ru-RU';
                self::assertSame($ru ? 'Хранилище' : 'Storage', array_column($sections['items'], 'subtitle', 'route')['/drive']);
                foreach ([
                    'documents' => $ru ? 'Изображение · image/png' : 'Image · image/png',
                    'devices' => $ru ? 'Ошибка' : 'Error',
                    'activities' => $ru ? 'Печать · Черновик' : 'Typing · Draft',
                ] as $category => $subtitle) {
                    $hits = $this->search->search(
                        $teacher,
                        $first,
                        ['q' => 'Scoped', 'scope' => 'global', 'category' => $category],
                        $locale,
                    );
                    self::assertSame([$subtitle], array_column($hits['items'], 'subtitle'), $category);
                    self::assertSame([$first], array_column($hits['items'], 'organizationId'));
                }
            }
            self::assertNotContains('/drive', $drive($second));
            $dashboard = $this->dashboard->getDashboard($teacher, $second);
            self::assertNotContains('media', $dashboard['availableModules']);
            self::assertArrayNotHasKey('mediaAssetsCount', $dashboard['summary']);
            self::assertNotContains('media.asset', array_column($dashboard['recentActivity'], 'type'));
            self::assertSame(1, $this->dashboard->getDashboard($teacher, $first)['summary']['mediaAssetsCount']);
            $flag('module.media', ['organizations' => [$first => true], 'users' => [$teacher->accountId => false]]);
            self::assertNotContains('media', $this->dashboard->getContext($teacher)['availableModules']);
            self::assertSame(0, $search('documents', $first)['total']);
            $flag('module.device_management', ['organizations' => [$second => true]]);
            $flag('module.education', ['organizations' => [$second => false]]);
            self::assertSame([$first], array_column($search('devices', $first)['items'], 'organizationId'));
            self::assertSame(1, $search('devices', $first)['total']);
            $flag('module.activity', ['users' => [$teacher->accountId => true]]);
            $flag('activity.platform-typing', ['organizations' => [$first => true], 'users' => [$teacher->accountId => false]]);
            self::assertSame(0, $search('activities', $first)['total']);
            $flag('activity.platform-typing', ['users' => [$teacher->accountId => true]], false);
            self::assertSame(0, $search('activities', $first)['total']);

            // The account-only context must not hide a module granted only in one active membership.
            $this->db->createCommand(
                "UPDATE core.feature_flags SET rollout_percent=0, config=CAST(:config AS jsonb) WHERE code='module.media'",
                [':config' => json_encode(['organizations' => [$second => true]], JSON_THROW_ON_ERROR)],
            )->execute();
            self::assertContains('media', $this->dashboard->getContext($teacher)['availableModules']);
            self::assertNotContains('media', $this->dashboard->getDashboard($teacher, $first)['availableModules']);
            self::assertContains('media', $this->dashboard->getDashboard($teacher, $second)['availableModules']);
            self::assertSame([$second], array_column($search('documents', $second)['items'], 'organizationId'));
            $this->db->createCommand(
                "UPDATE core.organization_memberships SET status='left',left_at=now() WHERE organization_id=:org AND person_id=:person",
                [':org' => $second, ':person' => $teacher->personId],
            )->execute();
            self::assertNotContains('media', $this->dashboard->getContext($teacher)['availableModules']);
            self::assertSame(0, $search('documents', $first)['total']);
        } finally {
            $transaction->rollBack();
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

        $this->db->createCommand(
            'INSERT INTO education.student_accounts (student_id, organization_id, account_id, person_id, activated_at)
             VALUES (CAST(:student AS uuid), CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), now())',
            [':student' => $s1Id, ':org' => $orgA, ':account' => $student1['accountId'], ':person' => $student1['personId']],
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
        foreach (['ru-RU' => 'Группа', 'en-US' => 'Group'] as $tag => $label) {
            $locale = $this->clients->resolve(new ServerRequest(headers: ['X-Client-Locale' => $tag]))->locale;
            $groups = $this->search->search($teacher['identity'], $orgA, ['q' => 'Алгебра', 'category' => 'groups'], $locale);
            self::assertSame($label, array_column($groups['items'], 'subtitle', 'entityId')[$groupId]);
            $chats = $this->search->search($teacher['identity'], $orgA, ['q' => 'Quantum', 'category' => 'chats'], $locale);
            $messages = $this->search->search($teacher['identity'], $orgA, ['q' => 'Quantum', 'category' => 'messages'], $locale);
            self::assertSame($tag === 'ru-RU' ? 'Групповой чат' : 'Group chat', $chats['items'][0]['subtitle']);
            self::assertSame('Teacher Secret Quantum Room', $chats['items'][0]['title']);
            self::assertSame($tag === 'ru-RU' ? 'Сообщение' : 'Message', $messages['items'][0]['subtitle']);
            self::assertSame('Top secret quantum answer key', $messages['items'][0]['snippet']);
        }

        // Typo-tolerant pg_trgm search ('Алгбра' missing 'е')
        $typoRes = $this->search->search($teacher['identity'], $orgA, ['q' => 'Алгбра']);
        self::assertGreaterThanOrEqual(1, $typoRes['total']);

        // Student1 searches 'Quantum' in scope=global -> sees own group, NEVER secret chat room, NEVER draft activity, NEVER OrgB!
        $stuRes = $this->search->search($student1['identity'], $orgA, ['q' => 'Quantum', 'scope' => 'global']);
        $stuTitles = array_column($stuRes['items'], 'title');
        self::assertContains('Алгебра 8А Quantum', $stuTitles);
        $studentRoutes = array_column($stuRes['items'], 'route', 'entityId');
        self::assertSame('/student/home', $studentRoutes[$groupId]);
        $draftSearch = $this->search->search($teacher['identity'], $orgA, ['q' => 'Quantum', 'category' => 'activities']);
        self::assertContains('/activities/studio/' . $draftAct['id'], array_column($draftSearch['items'], 'route'));
        self::assertNotContains('Teacher Secret Quantum Room', $stuTitles);
        self::assertNotContains('Quantum Exam Draft', $stuTitles);
        self::assertNotContains('OrgB Quantum Secret', $stuTitles);

        // Student1 searches for student2 by name -> zero leakage!
        $leakRes = $this->search->search($student1['identity'], $orgA, ['q' => 'Скрытый']);
        self::assertSame(0, $leakRes['total']);
        self::assertSame([], $leakRes['items']);

        $this->db->createCommand(
            'UPDATE education.student_accounts SET revoked_at=now() WHERE organization_id=CAST(:org AS uuid) AND student_id=CAST(:student AS uuid)',
            [':org' => $orgA, ':student' => $s1Id],
        )->execute();
        $afterRevoke = $this->search->search($student1['identity'], $orgA, ['q' => 'Quantum', 'category' => 'groups']);
        self::assertSame(0, $afterRevoke['total']);
        self::assertSame([], $afterRevoke['items']);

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
            'INSERT INTO education.teachers (organization_id, account_id, person_id)
             VALUES (CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid))',
            [':org' => $orgB, ':account' => $teacher['accountId'], ':person' => $teacher['personId']],
        )->execute();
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

        $this->db->createCommand(
            "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                original_mime, size_bytes, sha256, storage_key, status)
             SELECT CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'image',
                'Quantum-' || n || '.png', 'image/png', n, repeat('5',64), uuidv7(), 'READY'
             FROM generate_series(1,200) n",
            [':org' => $orgA, ':person' => $teacher['personId'], ':account' => $teacher['accountId']],
        )->execute();
        $last = $this->search->search($teacher['identity'], $orgA, ['q' => 'Quantum', 'offset' => 199]);
        self::assertGreaterThan(200, $last['total']);
        self::assertCount(1, $last['items']);
        self::assertFalse($last['hasMore']);
        self::assertSame([], $this->search->search($teacher['identity'], $orgA, ['q' => 'Quantum', 'offset' => 200])['items']);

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

    public function testOlderActiveOperationsAreCountedBeforeHistoryIsLimited(): void
    {
        $org = $this->createOrg('active-count');
        $owner = $this->createMember($org, 'Active work', 'education.teacher')['identity'];
        $other = $this->createMember($org, 'Other work', 'education.teacher')['identity'];
        $prepare = [
            'actionKey' => 'workspace.preference.set', 'mode' => 'deferred', 'delaySeconds' => 3600,
            'payload' => ['key' => 'theme', 'value' => 'light'],
        ];
        $older = $this->operations->execute($owner, $org, $prepare);
        $this->operations->execute($other, $org, $prepare);
        for ($i = 0; $i < 11; ++$i) {
            $this->operations->execute($owner, $org, ['mode' => 'immediate'] + $prepare);
        }
        $dashboard = $this->dashboard->getDashboard($owner, $org);
        self::assertSame(1, $dashboard['summary']['activeOperations']);
        self::assertContains('/trash', array_column($dashboard['quickActions'], 'route'));
        self::assertContains('/workspace?panel=operations', array_column($dashboard['recentActivity'], 'route'));
        $first = $this->operations->listOperations($owner, $org, ['limit' => 1]);
        self::assertTrue($first['hasMore']);
        self::assertSame([$older['id']], array_column($first['items'], 'id'));
        $next = $this->operations->listOperations($owner, $org, ['offset' => 1]);
        self::assertFalse($next['hasMore']);
        self::assertCount(11, $next['items']);
        self::assertNotContains($older['id'], array_column($next['items'], 'id'));
        $this->operations->cancel($owner, $org, $older['id']);
        self::assertSame(0, $this->dashboard->getDashboard($owner, $org)['summary']['activeOperations']);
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

    public function testWorkspaceNeverConfirmsAnUnsupportedActionOrCallerSuppliedState(): void
    {
        $org = $this->createOrg('verified-actions');
        $identity = $this->createMember($org, 'Action Owner', 'core.admin')['identity'];
        foreach (['auth.logout', 'security.session.revoke_all', 'finance.transfer', 'media.upload', 'workspace.export.prepare'] as $action) {
            try {
                $this->operations->execute($identity, $org, [
                    'actionKey' => $action, 'mode' => 'confirmed', 'confirmDangerous' => true,
                ]);
                self::fail("A generic workspace action cannot confirm {$action}.");
            } catch (HttpError $e) {
                self::assertSame(422, $e->status);
                self::assertSame('unsupported_action_key', $e->reason);
            }
        }
        self::assertSame([], $this->operations->listOperations($identity, $org)['items']);
        $operation = $this->operations->execute($identity, $org, [
            'actionKey' => 'workspace.preference.set', 'mode' => 'background',
            'payload' => ['key' => 'run.now', 'value' => 17, 'initialStatus' => 'running'],
        ]);
        self::assertSame('completed', $operation['status']);
        self::assertFalse($operation['canCancel']);
        self::assertSame(17, $this->preferences->getAll($identity, $org)['preferences']['run.now']);
    }

    public function testDeferredOperationSurvivesRollbackAndCannotBeCompletedByTracking(): void
    {
        $org = $this->createOrg('deferred-recovery');
        $identity = $this->createMember($org, 'Recovery Owner', 'core.admin')['identity'];
        $operation = $this->operations->execute($identity, $org, [
            'actionKey' => 'workspace.preference.set', 'mode' => 'deferred', 'delaySeconds' => 60,
            'payload' => ['key' => 'recovered', 'value' => 11],
        ]);
        try {
            $this->operations->trackOperation($identity, $org, ['operationId' => $operation['id'], 'status' => 'completed']);
            self::fail('Upload tracking cannot finalize a deferred action.');
        } catch (HttpError $e) {
            self::assertSame(404, $e->status);
            self::assertSame('operation_not_found', $e->reason);
        }
        // Simulate a row left running by an interrupted worker from the previous release.
        self::assertSame(1, $this->db->createCommand(
            "UPDATE workspace.operations SET status='running', execute_at=now()-interval '1 second'
             WHERE id=CAST(:op AS uuid) AND status='pending'",
            [':op' => $operation['id']],
        )->execute());
        $events = fn(): int => (int) $this->db->createCommand(
            "SELECT count(*) FROM realtime.outbox_events WHERE organization_id=CAST(:org AS uuid)
             AND event_type='workspace.operation.updated' AND payload->>'id'=:op AND payload->>'status'='completed'",
            [':org' => $org, ':op' => $operation['id']],
        )->queryScalar();
        $transaction = $this->db->beginTransaction();
        try {
            $this->operations->processDue();
            self::assertSame(11, $this->preferences->getAll($identity, $org)['preferences']['recovered']);
            self::assertSame(1, $events());
        } finally {
            $transaction->rollBack();
        }
        self::assertArrayNotHasKey('recovered', $this->preferences->getAll($identity, $org)['preferences']);
        self::assertSame(0, $events());
        $this->operations->processDue();
        $this->operations->processDue();
        self::assertSame(11, $this->preferences->getAll($identity, $org)['preferences']['recovered']);
        self::assertSame(1, $events());
        self::assertSame('completed', $this->operations->listOperations($identity, $org)['items'][0]['status']);
    }

    public function testDeferredOperationRechecksAccountMembershipAndPermissionAtExecution(): void
    {
        $org = $this->createOrg('deferred-access');
        foreach (['disabled', 'left', 'revoked'] as $change) {
            $user = $this->createMember($org, 'Scheduled ' . $change, 'core.admin');
            $op = $this->operations->execute($user['identity'], $org, [
                'actionKey' => 'workspace.preference.set', 'mode' => 'deferred',
                'payload' => ['key' => 'forbidden', 'value' => true],
            ]);
            if ($change === 'left') {
                self::assertNotNull($this->organizations->leave($org, $user['personId']));
            } else {
                self::assertSame(1, $this->db->createCommand(
                    $change === 'disabled'
                        ? 'UPDATE core.accounts SET disabled_at=now() WHERE id=CAST(:account AS uuid)'
                        : 'DELETE FROM core.account_roles WHERE account_id=CAST(:account AS uuid)',
                    [':account' => $user['accountId']],
                )->execute());
            }
            $this->db->createCommand(
                "UPDATE workspace.operations SET execute_at=now()-interval '1 second' WHERE id=CAST(:op AS uuid)",
                [':op' => $op['id']],
            )->execute();
            $this->operations->processDue();
            $row = $this->db->createCommand(
                'SELECT status, error_code, error_message FROM workspace.operations WHERE id=CAST(:op AS uuid)',
                [':op' => $op['id']],
            )->queryOne();
            self::assertSame('failed', $row['status'], $change);
            self::assertSame($change === 'left' ? 'organization_access_denied' : 'access_denied', $row['error_code']);
            self::assertNull($row['error_message']);
            self::assertSame(0, (int) $this->db->createCommand(
                "SELECT count(*) FROM workspace.preferences WHERE account_id=CAST(:account AS uuid) AND key='forbidden'",
                [':account' => $user['accountId']],
            )->queryScalar());
        }
    }

    public function testConcurrentPreferenceUndoRestoresTheValueActuallyReplaced(): void
    {
        $org = $this->createOrg('preference-race');
        $member = $this->createMember($org, 'Preference Writer', 'education.teacher');
        $owner = $member['identity'];
        $this->assertConcurrentWrite(
            $org,
            $member,
            fn(): array => $this->preferences->set($owner, $org, ['key' => 'race', 'value' => 'first']),
            ['race', '', 'preference'],
            'first',
        );
        self::assertSame('second', $this->preferences->getAll($owner, $org)['preferences']['race']);
        $operation = $this->operations->listOperations($owner, $org)['items'][0];
        $this->operations->undo($owner, $org, $operation['id']);
        self::assertSame('first', $this->preferences->getAll($owner, $org)['preferences']['race']);
    }

    public function testStalePreferenceUndoCannotOverwriteANewerIdenticalValue(): void
    {
        $org = $this->createOrg('preference-aba');
        $owner = $this->createMember($org, 'Preference Owner', 'education.teacher')['identity'];
        $this->preferences->set($owner, null, ['scope' => 'global', 'key' => 'display', 'value' => null]);
        $op = $this->operations->execute($owner, $org, [
            'actionKey' => 'workspace.preference.set', 'mode' => 'reversible',
            'payload' => ['scope' => 'global', 'key' => 'display', 'value' => 'same'],
        ]);
        self::assertTrue($op['result']['previousExisted']);
        self::assertNull($op['result']['previousValue']);
        foreach (['different', 'same'] as $value) {
            $this->preferences->set($owner, null, ['scope' => 'global', 'key' => 'display', 'value' => $value]);
        }
        try {
            $this->operations->undo($owner, $org, $op['id']);
            self::fail('Undoing an older preference cannot replace a newer revision.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('operation_conflict', $e->reason);
        }
        self::assertSame('same', $this->preferences->getAll($owner, null)['preferences']['display']);
        self::assertSame('undoable', $this->operations->listOperations($owner, $org)['items'][0]['status']);
    }

    public function testNotificationActionRequiresAnAccessibleChangeAndRollsBackPartialUndo(): void
    {
        $org = $this->createOrg('notification-actions');
        $owner = $this->createMember($org, 'Recipient', 'education.teacher');
        $other = $this->createMember($org, 'Another Recipient', 'education.teacher')['identity'];
        $first = $this->notifications->notify($org, $owner['personId'], new NotificationRequest('system', 'sys_info', 'One'));
        $second = $this->notifications->notify($org, $owner['personId'], new NotificationRequest('system', 'sys_info', 'Two'));
        self::assertNotNull($first);
        self::assertNotNull($second);
        $ids = [$first['id'], $second['id']];
        foreach (['notifications.mark_read', 'notifications.archive'] as $action) {
            try {
                $this->operations->execute($other, $org, [
                    'actionKey' => $action, 'mode' => 'reversible', 'payload' => ['ids' => $ids],
                ]);
                self::fail('No notification belongs to this user.');
            } catch (HttpError $e) {
                self::assertSame(404, $e->status);
                self::assertSame('not_found', $e->reason);
            }
        }
        self::assertSame([], $this->operations->listOperations($other, $org)['items']);
        $op = $this->operations->execute($owner['identity'], $org, [
            'actionKey' => 'notifications.mark_read', 'mode' => 'reversible', 'payload' => ['ids' => $ids],
        ]);
        self::assertEqualsCanonicalizing($ids, $op['result']['markedReadIds']);
        $this->notifications->bulkArchive($owner['identity'], $org, ['ids' => [$second['id']]]);
        try {
            $this->operations->undo($owner['identity'], $org, $op['id']);
            self::fail('A partial undo cannot finalize the operation.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('operation_conflict', $e->reason);
        }
        $this->notifications->bulkArchive($owner['identity'], $org, ['ids' => [$second['id']], 'archived' => false]);
        self::assertSame(0, $this->notifications->listNotifications($owner['identity'], $org)['unreadCount']);
        $this->operations->undo($owner['identity'], $org, $op['id']);
        self::assertSame(2, $this->notifications->listNotifications($owner['identity'], $org)['unreadCount']);
    }

    public function testAssignmentRevocationWaitsForThePluginBeforeLockingTheAssignment(): void
    {
        $org = $this->createOrg('activity-lock');
        $teacher = $this->createMember($org, 'Assignment author', 'core.superadmin');
        $learner = $this->createMember($org, 'Participant', 'education.teacher');
        $activity = $this->activity->bootstrapTypingActivity($teacher['identity'], $org);
        $assignment = $this->activity->assignActivity($teacher['identity'], $org, $activity['id'], [
            'targetType' => 'person', 'targetId' => $learner['personId'],
        ]);
        // The module writer holds the exclusive plugin lock while the other connection revokes.
        // Starting in this transaction must acquire the assignment without a circular wait.
        $started = $this->assertConcurrentWrite(
            $org,
            $teacher,
            fn() => $this->activity->setModule($teacher['identity'], $org, 'platform-typing', ['enabled' => true]),
            [$assignment['id'], '', 'revoke'],
            'CANCELLED',
            fn() => $this->activity->startAttempt($learner['identity'], $org, $activity['id'], ['assignmentId' => $assignment['id']]),
        );
        $saved = $this->activity->getAttempt($learner['identity'], $org, $started['id']);
        self::assertSame('CANCELLED', $saved['state']);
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
    private function assertConcurrentWrite(
        string $org,
        array $teacher,
        callable $writeFirst,
        array $arguments,
        string $expected,
        ?callable $whileBlocked = null,
    ): array {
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
            if ($whileBlocked !== null) {
                $winner = $whileBlocked();
            }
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

    public function testTrashCategoriesAndTotalRespectBothFiltersAndOwnership(): void
    {
        $org = $this->createOrg('trash-filters');
        $owner = $this->createMember($org, 'Filter Owner', 'education.teacher');
        $other = $this->createMember($org, 'Filter Other', 'education.student');
        $admin = $this->createMember($org, 'Filter Admin', 'core.superadmin');
        foreach ([$owner, $other] as $user) {
            $this->db->createCommand(
                "INSERT INTO workspace.trash_items (organization_id, deleted_by_account_id, deleted_by_person_id,
                    entity_type, entity_id, module_code, title)
                 SELECT CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), entity_type,
                    uuidv7(), split_part(entity_type, '.', 1), entity_type
                 FROM (VALUES ('media.asset'), ('storage.file'), ('activity.definition'), ('education.homework')) AS entries(entity_type)",
                [':org' => $org, ':account' => $user['accountId'], ':person' => $user['personId']],
            )->execute();
        }
        $list = fn(array $filters): array => $this->trash->listTrash($owner['identity'], $org, $filters);
        $files = $list(['category' => 'files', 'limit' => 1]);
        $second = $list(['category' => 'files', 'limit' => 1, 'offset' => 1]);
        self::assertSame(2, $files['total']);
        self::assertTrue($files['hasMore']);
        self::assertSame(2, $second['total']);
        self::assertFalse($second['hasMore']);
        self::assertEqualsCanonicalizing(
            ['storage.file', 'media.asset'],
            array_column([...$files['items'], ...$second['items']], 'entityType'),
        );
        self::assertSame(4, $this->trash->listTrash($admin['identity'], $org, ['category' => 'files'])['total']);
        foreach ([
            [['category' => 'files', 'entityType' => 'storage.file'], 'storage.file'],
            [['category' => 'documents'], 'media.asset'],
            [['category' => 'tests'], 'activity.definition'],
            [['category' => 'activities'], 'activity.definition'],
            [['category' => 'activity.definition'], 'activity.definition'],
            [['entityType' => 'activity.item'], 'activity.definition'],
            [['category' => 'homework'], 'education.homework'],
        ] as [$filters, $type]) {
            $page = $list($filters);
            self::assertSame(1, $page['total']);
            self::assertSame([$type], array_column($page['items'], 'entityType'));
            self::assertSame($owner['accountId'], $page['items'][0]['deletedByAccountId']);
        }
        foreach ([
            ['category' => 'files', 'entityType' => 'education.homework'],
            ['category' => 'chats'], ['category' => 'lessons'], ['category' => ['files']],
        ] as $filters) {
            $page = $list($filters);
            self::assertSame([], $page['items']);
            self::assertSame(0, $page['total']);
            self::assertFalse($page['hasMore']);
        }
    }

    public function testReversibleTrashActionPublishesBothBusinessChanges(): void
    {
        $org = $this->createOrg('trash-undo');
        $owner = $this->createMember($org, 'Activity Owner', 'education.teacher')['identity'];
        $draft = $this->activity->createActivity($owner, $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Activity to recover', 'publish' => false,
        ]);
        $op = $this->operations->execute($owner, $org, [
            'actionKey' => 'trash.move', 'mode' => 'reversible',
            'entityType' => 'activity.definition', 'entityId' => $draft['id'],
        ]);
        self::assertSame('undoable', $op['status']);
        self::assertSame($draft['id'], $this->trash->listTrash($owner, $org)['items'][0]['entityId']);
        $this->operations->undo($owner, $org, $op['id']);
        self::assertSame([], $this->trash->listTrash($owner, $org)['items']);
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.items WHERE id=CAST(:id AS uuid) AND deleted_at IS NULL',
            [':id' => $draft['id']],
        )->queryScalar());
        self::assertSame(['moved', 'restored'], $this->db->createCommand(
            "SELECT payload->>'action' FROM realtime.outbox_events WHERE organization_id=CAST(:org AS uuid)
             AND event_type='workspace.trash.updated' ORDER BY seq",
            [':org' => $org],
        )->queryColumn());
    }

    public function testExpiredTrashProviderFailureDoesNotRollBackAnotherOrganization(): void
    {
        $failed = $this->createOrg('broken-trash');
        $other = $this->createOrg('ordinary-trash');
        $owner = $this->createMember($failed, 'Broken Trash', 'core.admin');
        $peer = $this->createMember($other, 'Other Trash', 'core.admin');
        $this->db->createCommand(<<<'SQL'
            INSERT INTO workspace.trash_items(organization_id, deleted_by_account_id, deleted_by_person_id,
                entity_type, entity_id, module_code, expires_at)
            VALUES (:org, :account, :person, 'unknown.entity', uuidv7(), 'unknown', now() - interval '2 days'),
                   (:other, :peerAccount, :peerPerson, 'media.asset', uuidv7(), 'media', now() - interval '1 day')
            SQL, [
            ':org' => $failed, ':account' => $owner['accountId'], ':person' => $owner['personId'],
            ':other' => $other, ':peerAccount' => $peer['accountId'], ':peerPerson' => $peer['personId'],
        ])->execute();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $broken = $this->createMock(TrashProviderInterface::class);
        $broken->method('entityType')->willReturn('unknown.entity');
        $broken->method('purge')->willThrowException(new HttpError(409, 'provider_failed'));
        $trash = $container->get(Injector::class)->make(WorkspaceTrashService::class, [
            'providers' => new TrashProviderRegistry([
                $broken, $container->get(TrashProviderRegistry::class)->get('media.asset'),
            ]),
        ]);
        $status = fn(): array => $this->db->createCommand(
            'SELECT restore_status FROM workspace.trash_items WHERE organization_id IN (:a, :b) ORDER BY expires_at',
            [':a' => $failed, ':b' => $other],
        )->queryColumn();
        try {
            $trash->cleanupExpired(1);
            self::fail('The scheduler must observe the failure.');
        } catch (HttpError $error) {
            self::assertSame('provider_failed', $error->reason);
        }
        self::assertSame(['trashed', 'trashed'], $status());
        self::assertSame(1, $trash->cleanupExpired(1), 'A failed item must not hold the head of the queue.');
        self::assertSame(['trashed', 'purged'], $status());
        self::assertSame(0, $trash->cleanupExpired(1), 'The failed item waits for its retry time.');
    }

    public function testTrashOfADisabledModuleWaitsWithoutBlockingTheRest(): void
    {
        $org = $this->createOrg('disabled-module-trash');
        $user = $this->createMember($org, 'Owner', 'core.admin');
        $this->db->createCommand(<<<'SQL'
            INSERT INTO workspace.trash_items(organization_id, deleted_by_account_id, deleted_by_person_id,
                entity_type, entity_id, module_code, title, expires_at)
            SELECT :org, :account, :person, type, uuidv7(), 'module', type, now() - age
            FROM (VALUES ('education.homework', interval '3 days'), ('media.asset', interval '2 days'),
                         ('media.asset', interval '1 day')) AS items(type, age)
            SQL, [':org' => $org, ':account' => $user['accountId'], ':person' => $user['personId']])->execute();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $trash = $container->get(Injector::class)->make(WorkspaceTrashService::class, [
            'providers' => new TrashProviderRegistry([$container->get(TrashProviderRegistry::class)->get('media.asset')]),
        ]);
        self::assertSame(['media.asset', 'media.asset'], array_column($trash->listTrash($user['identity'], $org)['items'], 'entityType'));
        self::assertSame(1, $trash->cleanupExpired(1));
        self::assertSame(1, $trash->emptyTrash($user['identity'], $org)['purgedCount']);
        self::assertSame(['trashed', 'purged', 'purged'], $this->db->createCommand(
            'SELECT restore_status FROM workspace.trash_items WHERE organization_id = :org ORDER BY expires_at',
            [':org' => $org],
        )->queryColumn());
    }

    public function testOrganizationTrashRequiresScopedPermissionConfirmationAndTransactionalAudit(): void
    {
        $org = $this->createOrg('scoped-trash');
        $outside = $this->createOrg('outside-trash');
        $admin = $this->createMember($org, 'Admin', 'core.admin');
        $super = $this->createMember($org, 'Super', 'core.superadmin');
        $peer = $this->createMember($org, 'Peer', 'education.teacher');
        $outsider = $this->createMember($outside, 'Outside', 'education.teacher');
        $tx = $this->db->beginTransaction();
        try {
            $seed = function (array $user, string $tenant, bool $shared): string {
                return (string) $this->db->createCommand(
                    "WITH draft AS (
                       INSERT INTO activity.items (organization_id, plugin_code, author_person_id, author_account_id, title, deleted_at)
                       VALUES (CAST(:org AS uuid), 'platform-typing', CAST(:person AS uuid), CAST(:account AS uuid), 'Draft', now())
                       RETURNING id
                    )
                    INSERT INTO workspace.trash_items (organization_id, deleted_by_account_id, deleted_by_person_id,
                       entity_type, entity_id, module_code, payload)
                    SELECT CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid),
                       'activity.definition', id, 'activity', CAST(:payload AS jsonb) FROM draft RETURNING id::text",
                    [':org' => $tenant, ':person' => $user['personId'], ':account' => $user['accountId'],
                        ':payload' => $shared ? '{"trashScope":"organization"}' : '{}'],
                )->queryScalar();
            };
            $mine = $seed($admin, $org, false);
            $theirs = $seed($peer, $org, false);
            $shared = $seed($peer, $org, true);
            $adminShared = $seed($admin, $org, true);
            $foreign = $seed($outsider, $outside, true);
            $status = fn(string $item): mixed => $this->db->createCommand(
                'SELECT restore_status FROM workspace.trash_items WHERE id = CAST(:id AS uuid)',
                [':id' => $item],
            )->queryScalar();
            self::assertSame(1, $this->trash->emptyTrash($admin['identity'], $org)['purgedCount']);
            self::assertSame('purged', $status($mine));
            foreach ([$theirs, $shared, $adminShared, $foreign] as $item) {
                self::assertSame('trashed', $status($item));
            }
            $deny = function (array $user, string $tenant, bool $confirmed, int $expected): void {
                try {
                    $this->trash->emptyOrganizationTrash($user['identity'], $tenant, $confirmed);
                    self::fail('A restricted empty operation unexpectedly succeeded.');
                } catch (HttpError $error) {
                    self::assertSame($expected, $error->status);
                }
            };
            $deny($admin, $org, true, 403);
            $deny($super, $org, true, 403);
            self::assertFalse($this->trash->listTrash($super['identity'], $org)['canEmptyOrganizationTrash']);
            self::assertFalse($this->trash->listTrash($admin['identity'], $org)['canEmptyOrganizationTrash']);
            self::assertSame(2, $this->db->createCommand(
                "INSERT INTO core.role_permissions(role_id, permission_id)
                 SELECT r.id, p.id FROM core.roles r CROSS JOIN core.permissions p
                 WHERE p.code = 'workspace.trash.empty_organization' AND r.code IN ('core.admin', 'education.teacher')",
            )->execute());
            $deny($peer, $org, true, 403);
            $deny($admin, $org, false, 422);
            $deny($admin, $outside, true, 403);
            $this->db->createCommand(
                "INSERT INTO core.role_permissions(role_id, permission_id)
                 SELECT r.id, p.id FROM core.roles r CROSS JOIN core.permissions p
                 WHERE p.code = 'workspace.manage' AND r.code = 'education.teacher'",
            )->execute();
            $deny($peer, $org, true, 403);
            self::assertFalse($this->trash->listTrash($peer['identity'], $org)['canEmptyOrganizationTrash']);
            $revoked = $this->db->beginTransaction();
            try {
                $this->db->createCommand(
                    "INSERT INTO core.account_roles(account_id, role_id)
                     SELECT CAST(:account AS uuid), id FROM core.roles WHERE code = 'education.teacher'",
                    [':account' => $admin['accountId']],
                )->execute();
                $this->db->createCommand(
                    "DELETE FROM core.account_roles WHERE account_id = CAST(:account AS uuid)
                     AND role_id = (SELECT id FROM core.roles WHERE code = 'core.admin')",
                    [':account' => $admin['accountId']],
                )->execute();
                $deny($admin, $org, true, 403);
                self::assertFalse($this->trash->listTrash($admin['identity'], $org)['canEmptyOrganizationTrash']);
            } finally {
                $revoked->rollBack();
            }
            self::assertSame('trashed', $status($shared));
            self::assertTrue($this->trash->listTrash($admin['identity'], $org)['canEmptyOrganizationTrash']);
            $left = $this->db->beginTransaction();
            try {
                $this->db->createCommand(
                    "UPDATE core.organization_memberships SET status = 'left', left_at = now()
                     WHERE organization_id = CAST(:org AS uuid) AND person_id = CAST(:person AS uuid)",
                    [':org' => $org, ':person' => $admin['personId']],
                )->execute();
                $deny($admin, $org, true, 403);
            } finally {
                $left->rollBack();
            }
            self::assertSame('trashed', $status($shared));
            self::assertSame(2, $this->trash->emptyOrganizationTrash($admin['identity'], $org, true)['purgedCount']);
            self::assertFalse($this->trash->listTrash($admin['identity'], $org)['canEmptyOrganizationTrash']);
            self::assertSame('trashed', $status($theirs));
            self::assertSame('trashed', $status($foreign));
            self::assertSame('purged', $status($shared));
            self::assertSame('purged', $status($adminShared));
            self::assertSame('2', $this->db->createCommand(
                "SELECT metadata->>'count' FROM core.audit_events WHERE action = 'workspace.trash.organization_emptied'
                   AND resource_id = :org AND actor_account_id = CAST(:account AS uuid)",
                [':org' => $org, ':account' => $admin['accountId']],
            )->queryScalar());
        } finally {
            $tx->rollBack();
        }
    }

    public function testEmptyTrashPurgesEveryBatchWithoutTouchingNewOrOtherOwnersItems(): void
    {
        $org = $this->createOrg('empty-race');
        $otherOrg = $this->createOrg('another-trash');
        $owner = $this->createMember($org, 'Large Trash', 'education.teacher');
        $other = $this->createMember($org, 'Other Trash', 'education.teacher');
        $external = $this->createMember($otherOrg, 'External Trash', 'education.teacher');
        $seed = function (string $organization, array $user, int $count): array {
            return $this->db->createCommand(
                "WITH drafts AS (
                    INSERT INTO activity.items (organization_id, plugin_code, author_person_id, author_account_id, title, deleted_at)
                    SELECT CAST(:org AS uuid), 'platform-typing', CAST(:person AS uuid), CAST(:account AS uuid),
                           'Deleted draft ' || n, now() FROM generate_series(1,CAST(:amount AS integer)) n
                    RETURNING id, organization_id, author_account_id, author_person_id, title
                )
                INSERT INTO workspace.trash_items (organization_id, deleted_by_account_id, deleted_by_person_id,
                    entity_type, entity_id, module_code, title)
                SELECT organization_id, author_account_id, author_person_id, 'activity.definition', id, 'activity', title FROM drafts
                RETURNING entity_id::text",
                [':org' => $organization, ':account' => $user['accountId'], ':person' => $user['personId'], ':amount' => $count],
            )->queryColumn();
        };
        self::assertCount(201, $seed($org, $owner, 201));
        $others = $seed($org, $other, 1);
        $outside = $seed($otherOrg, $external, 1);
        try {
            $this->operations->execute($owner['identity'], $org, [
                'actionKey' => 'trash.empty', 'mode' => 'confirmed', 'confirmDangerous' => true,
                'entityType' => 'invalid..code',
            ]);
            self::fail('Invalid metadata must be rejected before deleting any items.');
        } catch (HttpError $e) {
            self::assertSame(422, $e->status);
            self::assertSame('invalid_operation', $e->reason);
        }
        self::assertSame(201, $this->trash->listTrash($owner['identity'], $org)['total']);
        $new = $this->assertConcurrentWrite(
            $org,
            $owner,
            function () use ($seed, $org, $owner): array {
                // Hold the first row until the other connection has opened its cursor.
                self::assertIsString($this->db->createCommand(
                    'SELECT id::text FROM workspace.trash_items WHERE organization_id=CAST(:org AS uuid)
                     AND deleted_by_account_id=CAST(:account AS uuid) ORDER BY deleted_at, id LIMIT 1 FOR UPDATE',
                    [':org' => $org, ':account' => $owner['accountId']],
                )->queryScalar());
                return $seed($org, $owner, 1);
            },
            ['', '', 'empty-trash'],
            'completed 201',
        );
        foreach ([[$org, $owner, $new], [$org, $other, $others], [$otherOrg, $external, $outside]] as [$organization, $user, $remaining]) {
            $trash = $this->trash->listTrash($user['identity'], $organization);
            self::assertSame($remaining, array_column($trash['items'], 'entityId'));
            self::assertSame($remaining, $this->db->createCommand(
                'SELECT id::text FROM activity.items WHERE organization_id=CAST(:org AS uuid) AND author_account_id=CAST(:account AS uuid)',
                [':org' => $organization, ':account' => $user['accountId']],
            )->queryColumn());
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
            new MediaScope($org, $owner),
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
            new MediaScope($org, $owner),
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

    /** @return array{id:string,key:string,stage:string} */
    private function reserveBinaryForCleanup(MediaScope $scope): array
    {
        $asset = $this->media->reserveUpload($scope, 'voice', 'cleanup.ogg', 'audio/ogg', 5, hash('sha256', 'bytes'));
        $row = $this->db->createCommand(
            'SELECT a.storage_key::text, s.staging_key FROM media.assets a
             JOIN media.upload_sessions s ON s.asset_id = a.id WHERE a.id = CAST(:id AS uuid)',
            [':id' => $asset['assetId']],
        )->queryOne();
        self::assertIsArray($row);
        $key = (string) $row['storage_key'];
        $this->createdStorageKeys[] = $key;
        $this->cleanupPaths[] = 'objects/' . $key;
        $this->cleanupPaths[] = (string) $row['staging_key'];
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, 'bytes');
            rewind($stream);
            $this->storageAdapter->write($key, $stream);
        } finally {
            fclose($stream);
        }
        self::assertTrue($this->storageAdapter->exists($key));
        return ['id' => $asset['assetId'], 'key' => $key, 'stage' => (string) $row['staging_key']];
    }

    public function testTrashPreservesBytesOnRollbackAndWithDisabledEducationReferences(): void
    {
        $org = $this->createOrg('trash-links');
        $owner = $this->createMember($org, 'Trash Owner', 'education.teacher');
        $identity = $owner['identity'];
        $asset = $this->reserveBinaryForCleanup(new MediaScope($org, $identity));
        $key = $asset['key'];
        $item = $this->trash->moveToTrash($identity, $org, 'media.asset', $asset['id']);
        $transaction = $this->db->beginTransaction();
        try {
            $result = $this->trash->deletePermanent($identity, $org, $item['id']);
            self::assertSame([], $result['purgedStorageKeys']);
            self::assertTrue($this->storageAdapter->exists($key));
            self::assertSame(2, (int) $this->db->createCommand(
                'SELECT count(*) FROM storage.object_cleanup WHERE object_key IN (:key,:stage) AND completed_at IS NULL',
                [':key' => 'objects/' . $key, ':stage' => $asset['stage']],
            )->queryScalar());
        } finally {
            $transaction->rollBack();
        }
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM storage.object_cleanup WHERE object_key IN (:key,:stage)',
            [':key' => 'objects/' . $key, ':stage' => $asset['stage']],
        )->queryScalar());

        $module = $this->modules->findByCode('education');
        self::assertNotNull($module);
        $this->db->createCommand(
            "INSERT INTO education.files(organization_id, owner_account_id, owner_person_id, name, mime, size_bytes, sha256, storage_key)
             VALUES(CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), 'retained.ogg', 'audio/ogg', 5,
                    :sha, CAST(:key AS uuid))",
            [
                ':org' => $org, ':account' => $owner['accountId'], ':person' => $owner['personId'],
                ':sha' => hash('sha256', 'bytes'), ':key' => $key,
            ],
        )->execute();
        try {
            if ($module->enabled) {
                $this->modules->setEnabled('education', false);
            }
            self::assertFalse($this->modules->findByCode('education')?->enabled);
            $result = $this->trash->deletePermanent($identity, $org, $item['id']);
            self::assertTrue($result['purged']);
            self::assertNotContains($key, $result['purgedStorageKeys']);
            self::assertSame([], $this->storageCleanup->deleteQueued([$key]));
            self::assertTrue($this->storageAdapter->exists($key));
        } finally {
            if ($module->enabled) {
                $this->modules->setEnabled('education', true);
            }
            $this->db->createCommand(
                'DELETE FROM education.files WHERE organization_id=CAST(:org AS uuid) AND storage_key=CAST(:key AS uuid)',
                [':org' => $org, ':key' => $key],
            )->execute();
        }
        self::assertSame([$key], $this->storageCleanup->deleteQueued([$key]));
        self::assertFalse($this->storageAdapter->exists($key));
    }

    public function testCancelledUploadRetainsAKeyUsedByAnotherVariant(): void
    {
        $org = $this->createOrg('cancel-links');
        $scope = new MediaScope($org, $this->createMember($org, 'Variant Owner', 'education.teacher')['identity']);
        $asset = $this->reserveBinaryForCleanup($scope);
        $other = $this->media->reserveUpload($scope, 'voice', 'other.ogg', 'audio/ogg', 1, hash('sha256', 'x'));
        $key = $asset['key'];
        $this->db->createCommand(
            "INSERT INTO media.variants(asset_id, variant_key, storage_key, mime_type, size_bytes)
             VALUES(CAST(:asset AS uuid), 'audio', CAST(:key AS uuid), 'audio/ogg', 5)",
            [':asset' => $other['assetId'], ':key' => $key],
        )->execute();
        $this->storageCleanup->queue([$asset['stage']]);
        self::assertSame([], $this->storageCleanup->deleteQueued([$asset['stage']]));
        $cancelled = $this->media->cancelUpload($scope, $asset['id']);
        self::assertSame(MediaStatus::Cancelled->value, $cancelled['status']);
        self::assertNotContains($key, $cancelled['purgedKeys']);
        self::assertTrue($this->storageAdapter->exists($key));
        $this->db->createCommand(
            'DELETE FROM media.variants WHERE asset_id=CAST(:asset AS uuid) AND storage_key=CAST(:key AS uuid)',
            [':asset' => $other['assetId'], ':key' => $key],
        )->execute();
        self::assertSame([$key], $this->storageCleanup->deleteQueued([$key]));
        self::assertFalse($this->storageAdapter->exists($key));
    }

    public function testExpiredUploadCanReleaseBytesAfterItsGracePeriod(): void
    {
        $org = $this->createOrg('expiry-cleanup');
        $scope = new MediaScope($org, $this->createMember($org, 'Expiry Owner', 'education.teacher')['identity']);
        $asset = $this->reserveBinaryForCleanup($scope);
        $this->db->createCommand(
            "UPDATE media.upload_sessions SET expires_at = now() - interval '1 minute' WHERE asset_id = CAST(:asset AS uuid)",
            [':asset' => $asset['id']],
        )->execute();
        $this->mediaCleanup->expireUploads(100);
        self::assertSame(MediaStatus::Expired, $this->media->ownedUploadStatus($scope, $asset['id']));
        $key = $asset['key'];
        $paths = [':key' => 'objects/' . $key, ':stage' => $asset['stage']];
        self::assertSame(2, (int) $this->db->createCommand(
            "SELECT count(*) FROM storage.object_cleanup WHERE object_key IN (:key,:stage)
             AND completed_at IS NULL AND not_before > now() + interval '59 minutes'",
            $paths,
        )->queryScalar());
        self::assertSame([], $this->storageCleanup->deleteQueued([$key]));
        self::assertTrue($this->storageAdapter->exists($key));
        $this->db->createCommand(
            'UPDATE storage.object_cleanup SET not_before = now() WHERE object_key IN (:key,:stage)',
            $paths,
        )->execute();
        self::assertContains($key, $this->storageCleanup->deleteQueued([$key, $asset['stage']]));
        self::assertFalse($this->storageAdapter->exists($key));
    }

    public function testDeviceNotificationLinksRequireTheCurrentOwnerAndKeepOnlyTechnicalSessionData(): void
    {
        $this->enableModule('education');
        $this->enableModule('device_management');
        $org = $this->createOrg('device-inbox');
        $owner = $this->createMember($org, 'Device owner', 'education.teacher');
        $other = $this->createMember($org, 'Other teacher', 'education.teacher');
        $student = $this->createMember($org, 'Private student name', 'education.student');
        $transaction = $this->db->beginTransaction();
        try {
            $params = [':org' => $org, ':owner' => $owner['accountId']];
            $device = (string) $this->db->createCommand(
                "INSERT INTO device_management.devices(organization_id,owner_account_id,owner_person_id,name,number,status)
                 VALUES(CAST(:org AS uuid),CAST(:owner AS uuid),CAST(:person AS uuid),'Room 1','01','ERROR') RETURNING id::text",
                [...$params, ':person' => $owner['personId']],
            )->queryScalar();
            $child = (string) $this->db->createCommand(
                'INSERT INTO education.students(organization_id,owner_account_id,person_id)
                 VALUES(CAST(:org AS uuid),CAST(:owner AS uuid),CAST(:person AS uuid)) RETURNING id::text',
                [...$params, ':person' => $student['personId']],
            )->queryScalar();
            $session = (string) $this->db->createCommand(
                "INSERT INTO device_management.device_sessions(device_id,student_id,organization_id,owner_account_id,status)
                 VALUES(CAST(:device AS uuid),CAST(:student AS uuid),CAST(:org AS uuid),CAST(:owner AS uuid),'RECOVERY_REQUIRED')
                 RETURNING id::text",
                [...$params, ':device' => $device, ':student' => $child],
            )->queryScalar();
            $this->organizations->leave($org, $student['personId']);
            $email = 'device-' . $owner['accountId'] . '@example.test';
            $this->db->createCommand(
                "INSERT INTO core.auth_identifiers(account_id,identifier_type,value,normalized_value,is_primary,verified_at)
                 VALUES(CAST(:account AS uuid),'email',:email,:email,true,now())",
                [':account' => $owner['accountId'], ':email' => $email],
            )->execute();
            $this->db->createCommand(
                'INSERT INTO notifications.push_subscriptions(account_id,person_id,organization_id,endpoint)
                 VALUES(CAST(:owner AS uuid),CAST(:person AS uuid),CAST(:org AS uuid),:endpoint)',
                [...$params, ':person' => $owner['personId'], ':endpoint' => 'https://push.example.test/' . $owner['accountId']],
            )->execute();
            $targets = ['device' => $device, 'classroom.session' => $session];
            foreach ([$owner, $other] as $recipient) {
                foreach ($targets as $type => $id) {
                    $this->notifications->notify(
                        $org,
                        $recipient['personId'],
                        new NotificationRequest(
                            'devices',
                            $type === 'device' ? 'device_revoked' : 'classroom_session_needs_attention',
                            'Device needs attention',
                            resourceType: $type,
                            resourceId: $id,
                            resourcePath: '/devices',
                            accountId: $recipient['accountId'],
                        ),
                    );
                }
            }
            $items = fn(array $member) => $this->notifications->listNotifications($member['identity'], $org, ['category' => 'devices'])['items'];
            $visible = $items($owner);
            self::assertEqualsCanonicalizing(array_values($targets), array_column($visible, 'resourceId'));
            self::assertSame([true, true], array_column($visible, 'resourceAvailable'));
            self::assertStringNotContainsString('Private student name', json_encode($visible, JSON_THROW_ON_ERROR));
            self::assertStringNotContainsString($child, json_encode($visible, JSON_THROW_ON_ERROR));
            $denied = $items($other);
            self::assertSame([false, false], array_column($denied, 'resourceAvailable'));
            self::assertSame([null, null], array_column($denied, 'resourcePath'));
            $token = $this->db->createCommand(
                "SELECT d.click_token::text FROM notifications.push_deliveries d
                 JOIN notifications.items n ON n.id=d.notification_id
                 WHERE n.resource_id=CAST(:session AS uuid) AND n.account_id=CAST(:owner AS uuid)",
                [':session' => $session, ':owner' => $owner['accountId']],
            )->queryScalar();
            self::assertIsString($token);
            $click = $this->notifications->resolvePushClick($owner['identity'], $token);
            self::assertSame($session, $click['item']['resourceId']);
            $delivery = new OutboxEvent(
                1,
                $device,
                'core.notifications',
                'email.send',
                'notification',
                $click['item']['id'],
                [],
                [],
                null,
                null,
                'pending',
                0,
                gmdate('c'),
                gmdate('c'),
                null,
                null,
                null,
                null,
            );
            self::assertTrue($this->emailGuard->allowed($delivery, $email));
            $this->modules->setEnabled('device_management', false);
            self::assertSame([false, false], array_column($items($owner), 'resourceAvailable'));
            self::assertFalse($this->emailGuard->allowed($delivery, $email));
            try {
                $this->notifications->resolvePushClick($owner['identity'], $token);
                self::fail('A saved push link opened while the device module was disabled.');
            } catch (HttpError $error) {
                self::assertSame(404, $error->status);
            }
            $this->modules->setEnabled('device_management', true);
            self::assertTrue($this->emailGuard->allowed($delivery, $email));
            $this->db->createCommand(
                "UPDATE core.account_roles SET role_id=(SELECT id FROM core.roles WHERE code='core.member')
                 WHERE account_id=CAST(:actor AS uuid) AND role_id=(SELECT id FROM core.roles WHERE code='education.teacher')",
                [':actor' => $owner['accountId']],
            )->execute();
            self::assertSame([false, false], array_column($items($owner), 'resourceAvailable'));
            self::assertFalse($this->emailGuard->allowed($delivery, $email));
        } finally {
            $transaction->rollBack();
        }
    }

    public function testUniversalTrashConflictRenameAndS3Purge(): void
    {
        $this->enableModule('education');
        $this->enableModule('storage');
        $orgId = $this->createOrg('trash');
        $teacher = $this->createMember($orgId, 'Trash Teacher', 'education.teacher');
        $student = $this->createMember($orgId, 'Trash Student', 'education.student');

        $studentRowId = (string) $this->db->createCommand(
            'INSERT INTO education.students (organization_id, owner_account_id, person_id) VALUES (CAST(:o AS uuid), CAST(:a AS uuid), CAST(:p AS uuid)) RETURNING id::text',
            [':o' => $orgId, ':a' => $teacher['accountId'], ':p' => $student['personId']],
        )->queryScalar();

        $this->db->createCommand(
            'INSERT INTO education.student_accounts (student_id, organization_id, account_id, person_id, activated_at)
             VALUES (CAST(:student AS uuid), CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), now())',
            [':student' => $studentRowId, ':org' => $orgId, ':account' => $student['accountId'], ':person' => $student['personId']],
        )->execute();
        $scope = $this->storageAccess->studentScope($student['identity'], $orgId);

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
        $this->cleanupPaths[] = 'objects/' . $file1StorageKey;
        $this->storageCleanup->queue([$file1StorageKey]);
        self::assertSame([], $this->storageCleanup->deleteQueued([$file1StorageKey]));
        self::assertTrue($this->storageAdapter->exists($file1StorageKey));

        // Notification pointing to file1 -> available before trash, unavailable after trash
        $notif = $this->notifications->notify(
            $orgId,
            $student['personId'],
            new NotificationRequest(
                'general',
                'file_shared',
                'Essay uploaded',
                resourceType: 'storage.file',
                resourceId: $file1Id,
                resourcePath: '/student/documents?fileId=' . $file1Id,
            ),
        );
        self::assertNotNull($notif);
        $read = fn(array $member) => $this->notifications->listNotifications($member['identity'], $orgId)['items'][0];
        self::assertTrue($read($student)['resourceAvailable']);
        $other = $this->createMember($orgId, 'Other linked student', 'education.student');
        $this->db->createCommand(
            'WITH child AS (
                INSERT INTO education.students(organization_id,owner_account_id,person_id)
                VALUES(CAST(:org AS uuid),CAST(:teacher AS uuid),CAST(:person AS uuid))
                RETURNING id,organization_id,person_id
             )
             INSERT INTO education.student_accounts(student_id,organization_id,account_id,person_id,activated_at)
             SELECT id,organization_id,CAST(:account AS uuid),person_id,now() FROM child',
            [':org' => $orgId, ':teacher' => $teacher['accountId'], ':person' => $other['personId'], ':account' => $other['accountId']],
        )->execute();
        $this->notifications->notify(
            $orgId,
            $other['personId'],
            new NotificationRequest(
                'storage',
                'storage_file_conflict',
                'Private essay',
                resourceType: 'storage.file',
                resourceId: $file1Id,
                resourcePath: '/student/documents?fileId=' . $file1Id,
            ),
        );
        $matches = fn(array $member) => $this->notifications->listNotifications(
            $member['identity'],
            $orgId,
            ['q' => 'essay', 'includeTotal' => true, 'limit' => 1],
        );
        self::assertSame(1, $matches($student)['total']);
        $hidden = $matches($other);
        self::assertSame(0, $hidden['total']);
        self::assertSame([], $hidden['items']);
        self::assertFalse($hidden['hasMore']);
        $denied = $read($other);
        self::assertFalse($denied['resourceAvailable']);
        self::assertNull($denied['resourcePath']);
        self::assertSame('', $denied['title']);
        $this->modules->setEnabled('storage', false);
        try {
            self::assertFalse($read($student)['resourceAvailable']);
        } finally {
            $this->modules->setEnabled('storage', true);
        }

        // Move file1 to Trash
        $trashedFile = $this->trash->moveToTrash($student['identity'], $orgId, 'storage.file', $file1Id);
        self::assertSame('trashed', $trashedFile['restoreStatus']);
        self::assertNull($this->storageStore->fileByPath($scope, 'notes/essay-unique.txt'));

        // Hidden from Universal Search
        $searchHidden = $this->search->search($student['identity'], $orgId, ['q' => 'essay-unique']);
        self::assertSame(0, $searchHidden['total']);

        self::assertSame(0, $matches($student)['total']);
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
            self::assertSame('notes/essay-unique (восстановлено).txt', $e->meta['suggestedName']);
        }

        // 4. Restore with renameOnConflict = true -> succeeds and reappears in search!
        $restored = $this->trash->restore($student['identity'], $orgId, (string) $trashedFile['id'], true);
        self::assertTrue($restored['renamed']);
        self::assertSame('essay-unique (восстановлено).txt', $restored['restoredTitle']);
        self::assertTrue($read($student)['resourceAvailable']);
        $searchRestored = $this->search->search($student['identity'], $orgId, ['q' => 'essay-unique']);
        self::assertGreaterThanOrEqual(2, $searchRestored['total']);
        self::assertContains('/student/documents?fileId=' . $file1Id, array_column($searchRestored['items'], 'route'));
        self::assertContains('/student/documents?fileId=' . $file2['id'], array_column($searchRestored['items'], 'route'));

        // 5. Media asset with real S3 object -> trash -> deletePermanent -> S3 binary purged!
        $mediaBytes = 'RIFF0000WEBPVPX8';
        $mediaSha = hash('sha256', $mediaBytes);
        $mediaScope = new MediaScope($orgId, $student['identity']);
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
        $scope = new MediaScope($org, $owner['identity']);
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
        $empty = $this->media->listAssets(new MediaScope($org, $other['identity']), ['folder' => '/']);
        self::assertSame([], $empty['folders']);
        self::assertSame([], $empty['items']);
        self::assertSame(0, $empty['totalBytes']);
        $this->expectException(MediaError::class);
        $this->media->listAssets($scope, ['sort' => 'unknown']);
    }

    public function testMediaStreamRangesAndRevokedChatAccess(): void
    {
        $this->enableModule('media');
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
        $action = function (string $operation, ServerRequest $request) use ($asset): ResponseInterface {
            $route = new CurrentRoute();
            $route->setRouteWithArguments(Route::get('/test'), ['operation' => $operation, 'id' => $asset]);
            return (new MediaAction())(
                $request,
                $route,
                $this->media,
                $this->responses,
                $this->authentication,
                $this->organizations,
                $this->mediaAuthorizer,
                $this->modules,
                $this->storageAdapter,
            );
        };
        $playback = static fn(string $organization, AuthenticatedIdentity $identity): ServerRequest =>
            (new ServerRequest(queryParams: ['variant' => 'opus'], headers: ['X-Education-Organization' => $organization]))
                ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity);
        self::assertSame(403, $action('playback', $playback($otherOrg, $outsider['identity']))->getStatusCode());
        $this->media->moveAsset(new MediaScope($org, $owner['identity']), $asset, 'My private folder');
        $own = $this->mediaRequest($owner['identity'], $org, 'get', $asset);
        $shared = $this->mediaRequest($viewer['identity'], $org, 'get', $asset);
        self::assertSame('My private folder', $own['metadata']['folderPath']);
        self::assertSame($asset, $shared['id']);
        self::assertArrayNotHasKey('folderPath', $shared['metadata']);

        $response = $action('playback', $playback($org, $viewer['identity']));
        self::assertSame(200, $response->getStatusCode());
        $data = $response->getBody();
        self::assertInstanceOf(DataStream::class, $data);
        $payload = $data->getData();
        parse_str((string) parse_url($payload['data']['url'], PHP_URL_QUERY), $query);
        self::assertSame('audio/opus', $payload['data']['mime']);

        $get = static fn(string $range, string $method = 'GET'): ServerRequest =>
            new ServerRequest(queryParams: $query, method: $method, headers: ['Range' => $range]);
        $sessionVersion = fn(): string => (string) $this->db->createCommand(
            'SELECT xmin::text FROM core.auth_sessions WHERE id = :session::uuid',
            [':session' => $viewer['sessionId']],
        )->queryScalar();
        $initialVersion = $sessionVersion();
        self::assertNotSame('', $initialVersion);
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

        $expired = MediaService::generateTicket($asset, new MediaScope($org, $viewer['identity']), -1);
        self::assertSame(401, $action('stream', new ServerRequest(queryParams: ['ticket' => $expired]))->getStatusCode());
        self::assertSame($initialVersion, $sessionVersion(), 'Repeated range requests must not update the session.');
        self::assertSame(400, $action('stream', $get('bytes=0-1')->withHeader('X-Platform-Organization', $otherOrg))->getStatusCode());
        self::assertSame(400, $action('stream', $get('bytes=0-1')->withQueryParams($query + ['org' => $otherOrg]))->getStatusCode());
        self::assertSame(401, $action('stream', $get('bytes=0-1')->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $owner['identity']))->getStatusCode());
        self::assertSame(400, $action('playback', $playback($org, $viewer['identity'])->withParsedBody(['organizationId' => $otherOrg]))->getStatusCode());

        $token = (new OpaqueTokenService())->issue();
        $this->db->createCommand(
            "UPDATE core.auth_sessions SET session_token_hash = decode(:hash, 'hex') WHERE id = :session::uuid",
            [':hash' => $token->hashHex, ':session' => $viewer['sessionId']],
        )->execute();
        $native = new ServerRequest(method: 'HEAD', headers: [
            'X-Platform-Organization' => $org, 'Authorization' => 'Bearer ' . $token->raw,
        ]);
        $native = $native->withAttribute(ClientContext::ATTRIBUTE, $this->clients->resolve($native));
        self::assertSame(200, $action('stream', $native)->getStatusCode());
        self::assertSame(200, $action('stream', $native->withQueryParams($query))->getStatusCode());
        self::assertSame(401, $action('stream', $native->withHeader('Authorization', 'Bearer invalid'))->getStatusCode());

        $this->db->createCommand(
            "UPDATE core.accounts SET locked_until = now() + interval '5 minutes' WHERE id = :id::uuid",
            [':id' => $viewer['accountId']],
        )->execute();
        self::assertSame(401, $action('stream', $get('bytes=0-1'))->getStatusCode());
        $this->db->createCommand('UPDATE core.accounts SET locked_until = NULL WHERE id = :id::uuid', [':id' => $viewer['accountId']])->execute();
        $membership = [':org' => $org, ':person' => $viewer['personId']];
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'left', left_at = now()
             WHERE organization_id = :org::uuid AND person_id = :person::uuid",
            $membership,
        )->execute();
        self::assertSame(403, $action('stream', $get('bytes=0-1'))->getStatusCode());
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status = 'active', left_at = NULL
             WHERE organization_id = :org::uuid AND person_id = :person::uuid",
            $membership,
        )->execute();
        self::assertSame(206, $action('stream', $get('bytes=0-1'))->getStatusCode());
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id = :id::uuid', [':id' => $viewer['accountId']])->execute();
        self::assertSame(403, $action('stream', $get('bytes=0-1'))->getStatusCode());
        self::assertSame(403, $action('playback', $playback($org, $viewer['identity']))->getStatusCode());
        $this->db->createCommand(
            "INSERT INTO core.account_roles (account_id, role_id) SELECT :id::uuid, id FROM core.roles WHERE code = 'education.student'",
            [':id' => $viewer['accountId']],
        )->execute();
        self::assertSame(206, $action('stream', $get('bytes=0-1'))->getStatusCode());

        $this->db->createCommand('UPDATE chat.members SET left_at = now() WHERE room_id = :room::uuid', [':room' => $room])->execute();
        self::assertSame(403, $action('stream', $get('bytes=0-'))->getStatusCode());
        self::assertSame(403, $action('playback', $playback($org, $viewer['identity']))->getStatusCode());
        $this->db->createCommand('UPDATE chat.members SET left_at = NULL WHERE room_id = :room::uuid', [':room' => $room])->execute();
        self::assertSame(206, $action('stream', $get('bytes=0-1'))->getStatusCode());
        $this->db->createCommand(
            'UPDATE core.auth_sessions SET revoked_at = now() WHERE id = :session::uuid',
            [':session' => $viewer['sessionId']],
        )->execute();
        self::assertSame(401, $action('stream', $get('bytes=0-1'))->getStatusCode());
        self::assertSame(401, $action('stream', $get('bytes=0-1', 'HEAD'))->getStatusCode());
        self::assertSame(401, $action('stream', $native)->getStatusCode());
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

    public function testUploadTrackingUsesTheMediaOwnerAndCancelsTheActualUpload(): void
    {
        $org = $this->createOrg('tracked-upload');
        $owner = $this->createMember($org, 'Upload Owner', 'education.teacher')['identity'];
        $other = $this->createMember($org, 'Different Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        $asset = $this->media->reserveUpload($scope, 'voice', 'voice.ogg', 'audio/ogg', 10, hash('sha256', '0123456789'));
        $request = ['actionKey' => 'media.upload', 'entityType' => 'media.asset', 'entityId' => $asset['assetId']];
        try {
            $this->operations->trackOperation($other, $org, $request);
            self::fail('Tracking another account’s upload must fail.');
        } catch (HttpError $e) {
            self::assertSame(404, $e->status);
            self::assertSame('not_found', $e->reason);
        }
        $tracked = $this->operations->trackOperation($owner, $org, $request);
        self::assertSame('running', $tracked['status']);
        self::assertTrue($tracked['canCancel']);
        self::assertSame($tracked['id'], $this->operations->trackOperation($owner, $org, $request)['id']);
        try {
            $this->operations->trackOperation($owner, $org, [
                'operationId' => $tracked['id'], 'status' => 'completed', 'result' => ['uploaded' => true],
            ]);
            self::fail('A caller must not attest completion before the binary is received.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('operation_status_conflict', $e->reason);
        }
        try {
            $this->operations->cancel($other, $org, $tracked['id']);
            self::fail('Another owner cannot cancel this upload.');
        } catch (HttpError $e) {
            self::assertSame(403, $e->status);
            self::assertSame('access_denied', $e->reason);
        }
        self::assertSame(MediaStatus::Reserved, $this->media->ownedUploadStatus($scope, $asset['assetId']));
        $cancelled = $this->operations->cancel($owner, $org, $tracked['id']);
        self::assertSame('cancelled', $cancelled['status']);
        self::assertSame(MediaStatus::Cancelled, $this->media->ownedUploadStatus($scope, $asset['assetId']));
        self::assertFalse($cancelled['canCancel']);
        self::assertFalse($cancelled['canRetry']);
        try {
            $this->operations->retry($owner, $org, $tracked['id']);
            self::fail('Re-upload requires new bytes and a new reservation.');
        } catch (HttpError $e) {
            self::assertSame(409, $e->status);
            self::assertSame('operation_cannot_retry', $e->reason);
        }
    }

    public function testUploadTrackingFollowsExpiryWithoutAnAdditionalClientRequest(): void
    {
        $org = $this->createOrg('upload-expiry');
        $owner = $this->createMember($org, 'Expiry Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        $transaction = $this->db->beginTransaction();
        try {
            $asset = $this->media->reserveUpload($scope, 'voice', 'expired.ogg', 'audio/ogg', 1, hash('sha256', 'x'));
            $tracked = $this->operations->trackOperation($owner, $org, ['entityId' => $asset['assetId']]);
            $this->db->createCommand(
                "UPDATE media.upload_sessions SET expires_at=now()-interval '1 minute' WHERE asset_id=CAST(:asset AS uuid)",
                [':asset' => $asset['assetId']],
            )->execute();
            $this->mediaCleanup->expireUploads(100);
            $this->mediaCleanup->expireUploads(100);
            self::assertSame(MediaStatus::Expired, $this->media->ownedUploadStatus($scope, $asset['assetId']));
            $failed = $this->operations->listOperations($owner, $org)['items'][0];
            self::assertSame($tracked['id'], $failed['id']);
            self::assertSame('failed', $failed['status']);
            self::assertSame('upload_expired', $failed['errorCode']);
            self::assertFalse($failed['canRetry']);
        } finally {
            $transaction->rollBack();
        }
    }

    /**
     * @param array<string,mixed> $body
     * @param array<string,mixed> $query
     * @return array<string,mixed>
     */
    private function mediaRequest(
        AuthenticatedIdentity $owner,
        string $org,
        string $operation,
        ?string $id = null,
        array $body = [],
        ?string $bytes = null,
        int $status = 200,
        array $query = [],
    ): array {
        $method = match ($operation) {
            'delete_folder' => 'DELETE',
            'list', 'get' => 'GET',
            default => 'POST',
        };
        $request = (new ServerRequest(queryParams: $query, method: $method, headers: ['X-Platform-Organization' => $org]))
            ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $owner)
            ->withParsedBody($body);
        if ($bytes !== null) {
            $request->getBody()->write($bytes);
            $request->getBody()->rewind();
        }
        $route = new CurrentRoute();
        $pattern = match ($method) {
            'DELETE' => Route::delete('/test'),
            'GET' => Route::get('/test'),
            default => Route::post('/test'),
        };
        $route->setRouteWithArguments($pattern, ['operation' => $operation] + ($id !== null ? ['id' => $id] : []));
        $response = (new MediaAction())(
            $request,
            $route,
            $this->media,
            $this->responses,
            $this->authentication,
            $this->organizations,
            $this->mediaAuthorizer,
            $this->modules,
            $this->storageAdapter,
        );
        self::assertSame($status, $response->getStatusCode());
        $stream = $response->getBody();
        self::assertInstanceOf(DataStream::class, $stream);
        $data = $stream->getData();
        return $data[$status === 200 ? 'data' : 'error'];
    }

    public function testDriveChecksModuleForTheActualMember(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('drive-feature');
        $owner = $this->createMember($org, 'Drive Owner', 'education.teacher')['identity'];
        $peer = $this->createMember($org, 'Drive Peer', 'education.teacher')['identity'];
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (code,enabled,rollout_percent,config) VALUES
                ('module.media',true,100,CAST(:config AS jsonb))",
                [':config' => json_encode(['users' => [$owner->accountId => false]], JSON_THROW_ON_ERROR)],
            )->execute();
            $this->mediaRequest($owner, $org, 'list', status: 403);
            $this->mediaRequest($peer, $org, 'list');
            $this->modules->setEnabled('media', false);
            $this->mediaRequest($peer, $org, 'list', status: 403);
        } finally {
            $transaction->rollBack();
        }
    }

    public function testUpgradeKeepsDriveFilesAvailableUntilMediaIsDisabledExplicitly(): void
    {
        $org = $this->createOrg('drive-upgrade');
        $owner = $this->createMember($org, 'Drive Upgrade', 'education.teacher')['identity'];
        $migration = file_get_contents(dirname(__DIR__, 2) . '/migrations/storage/009_enable_media_module.sql');
        self::assertIsString($migration);
        $transaction = $this->db->beginTransaction();
        try {
            // The previous release registered the module as disabled and never checked it.
            $this->db->createCommand(
                "UPDATE core.modules SET enabled = false, enabled_at = NULL, disabled_at = NULL WHERE code = 'media'",
            )->execute();
            $file = (string) $this->db->createCommand(<<<'SQL'
                INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                    original_mime, size_bytes, sha256, storage_key, status)
                VALUES (CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'document', 'before-upgrade.pdf',
                    'application/pdf', 7, repeat('a', 64), uuidv7(), 'READY')
                RETURNING id::text
                SQL, [':org' => $org, ':person' => $owner->personId, ':account' => $owner->accountId])->queryScalar();

            $this->db->createCommand($migration)->execute();
            self::assertSame([$file], array_column($this->mediaRequest($owner, $org, 'list')['items'], 'id'));

            $this->modules->setEnabled('media', false);
            $this->db->createCommand($migration)->execute();
            $this->mediaRequest($owner, $org, 'list', status: 403);
        } finally {
            $transaction->rollBack();
        }
    }

    public function testDriveFoldersPersistPerPersonAndOrganizationAndRequireCurrentMembership(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('drive-folders');
        $otherOrg = $this->createOrg('drive-folders-other');
        $owner = $this->createMember($org, 'Folder Owner', 'education.teacher')['identity'];
        $peer = $this->createMember($org, 'Folder Peer', 'core.admin')['identity'];
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships(organization_id, person_id) VALUES(CAST(:org AS uuid), CAST(:person AS uuid))',
            [':org' => $otherOrg, ':person' => $owner->personId],
        )->execute();

        $path = 'Work/Projects/2027';
        $folder = ['folderPath' => $path];
        $saved = $this->mediaRequest($owner, $org, 'create_folder', body: ['folderPath' => '/Work\\Projects//./2027/']);
        self::assertSame($folder, $saved);
        self::assertSame($folder, $this->mediaRequest($owner, $org, 'create_folder', body: $folder));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.folders WHERE organization_id=CAST(:org AS uuid) AND owner_person_id=CAST(:person AS uuid)',
            [':org' => $org, ':person' => $owner->personId],
        )->queryScalar());

        $root = $this->mediaRequest($owner, $org, 'list', query: ['folder' => '/']);
        self::assertSame(['Work'], $root['folders']);
        self::assertSame(0, $root['fileCount']);
        self::assertSame(0, $root['totalBytes']);
        self::assertSame([], $root['items']);
        self::assertSame(['Projects'], $this->mediaRequest($owner, $org, 'list', query: ['folder' => 'Work'])['folders']);
        self::assertSame(['2027'], $this->mediaRequest($owner, $org, 'list', query: ['folder' => '/Work/Projects/'])['folders']);
        self::assertSame([], $this->mediaRequest($owner, $org, 'list', query: ['folder' => $path])['folders']);
        self::assertSame([], $this->mediaRequest($owner, $org, 'list')['folders']);
        self::assertSame([], $this->mediaRequest($peer, $org, 'list', query: ['folder' => '/'])['folders']);
        self::assertSame([], $this->mediaRequest($owner, $otherOrg, 'list', query: ['folder' => '/'])['folders']);
        self::assertSame($folder, $this->mediaRequest($peer, $org, 'delete_folder', query: $folder + ['ownerPersonId' => $owner->personId]));
        self::assertSame(['Work'], $this->mediaRequest($owner, $org, 'list', query: ['folder' => '/'])['folders']);
        $this->mediaRequest($peer, $org, 'create_folder', body: $folder);
        $this->mediaRequest($owner, $otherOrg, 'create_folder', body: $folder);
        $this->mediaRequest($owner, $org, 'create_folder', body: $folder + ['organizationId' => $otherOrg], status: 400);
        $this->mediaRequest($owner, $org, 'delete_folder', status: 400, query: $folder + ['org' => $otherOrg]);
        $this->mediaRequest($peer, $otherOrg, 'create_folder', body: $folder, status: 403);
        $this->mediaRequest($peer, $otherOrg, 'delete_folder', status: 403, query: $folder);

        $this->mediaRequest($owner, $org, 'create_folder', body: ['folderPath' => 'Work']);
        $busy = $this->mediaRequest($owner, $org, 'delete_folder', status: 409, query: ['folderPath' => 'Work']);
        self::assertSame('folder_not_empty', $busy['code']);
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                'DELETE FROM core.organization_memberships WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)',
                [':org' => $org, ':person' => $owner->personId],
            )->execute();
            $this->mediaRequest($owner, $org, 'list', status: 403, query: ['folder' => '/']);
            $this->mediaRequest($owner, $org, 'create_folder', body: ['folderPath' => 'Denied'], status: 403);
            $this->mediaRequest($owner, $org, 'delete_folder', status: 403, query: $folder);
        } finally {
            $transaction->rollBack();
        }
        self::assertSame($folder, $this->mediaRequest($owner, $org, 'delete_folder', query: $folder));
        self::assertSame($folder, $this->mediaRequest($owner, $org, 'delete_folder', query: $folder));
        self::assertSame(['Work'], $this->mediaRequest($owner, $org, 'list', query: ['folder' => '/'])['folders']);
        $this->mediaRequest($owner, $org, 'delete_folder', query: ['folderPath' => 'Work']);
        self::assertSame([], $this->mediaRequest($owner, $org, 'list', query: ['folder' => '/'])['folders']);
        self::assertSame(['Work'], $this->mediaRequest($peer, $org, 'list', query: ['folder' => '/'])['folders']);
        self::assertSame(['Work'], $this->mediaRequest($owner, $otherOrg, 'list', query: ['folder' => '/'])['folders']);
    }

    public function testDriveFolderPathValidationAndLiteralPrefixBoundaries(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('drive-folders-path');
        $owner = $this->createMember($org, 'Folder Path', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        foreach (['', '/', '.', '   ', '..', 'Docs/../Escaped', 'Docs/ .. /Escaped', "Invalid\0", "Bad\nPath", ['bad'], null, str_repeat('Я', 501)] as $path) {
            $input = ['folderPath' => $path];
            $badCreate = $this->mediaRequest($owner, $org, 'create_folder', body: $input, status: 422);
            $badDelete = $this->mediaRequest($owner, $org, 'delete_folder', status: 422, query: $input);
            self::assertSame('invalid_folder_path', $badCreate['code']);
            self::assertSame('invalid_folder_path', $badDelete['code']);
        }
        $this->mediaRequest($owner, $org, 'create_folder', status: 422);
        $this->mediaRequest($owner, $org, 'delete_folder', status: 422);
        $this->mediaRequest($owner, $org, 'move', $org, ['folderPath' => ['bad']], status: 422);
        $this->mediaRequest($owner, $org, 'copy', $org, ['folderPath' => false], status: 422);
        $max = str_repeat('Я', 500);
        self::assertSame(['folderPath' => $max], $this->media->createFolder($scope, $max));
        self::assertSame(['folderPath' => $max], $this->media->deleteFolder($scope, $max));
        $this->media->createFolder($scope, 'A%_');
        $this->media->createFolder($scope, 'A%_2/Child');
        $this->media->createFolder($scope, 'AXY/Child');
        self::assertSame([], $this->media->listAssets($scope, ['folder' => 'A%_'])['folders']);
        self::assertSame(['folderPath' => 'A%_'], $this->media->deleteFolder($scope, 'A%_'));
        self::assertSame(['Child'], $this->media->listAssets($scope, ['folder' => 'A%_2'])['folders']);

        // The database also rejects non-canonical paths from writers outside the HTTP API.
        foreach (['', '/Root', 'Path/', 'A//B', 'A/../B', 'A/./B', 'A\\B', 'A/ /B'] as $path) {
            $transaction = $this->db->beginTransaction();
            try {
                $this->db->createCommand(
                    'INSERT INTO media.folders(organization_id, owner_person_id, folder_path)
                     VALUES(CAST(:org AS uuid), CAST(:person AS uuid), :path)',
                    [':org' => $org, ':person' => $owner->personId, ':path' => $path],
                )->execute();
                self::fail('Database accepted an invalid Drive path.');
            } catch (\Throwable $error) {
                self::assertStringContainsString('media_folder_path_canonical', $error->getMessage());
            } finally {
                $transaction->rollBack();
            }
        }
    }

    public function testDriveFoldersMergeLivePathsAndWorkspaceCountsVisibleFilesBeyondWindow(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('folder-merge');
        $owner = $this->createMember($org, 'Folder Owner', 'education.teacher');
        $peer = $this->createMember($org, 'Other Folder', 'education.teacher');
        $scope = new MediaScope($org, $owner['identity']);
        $this->db->createCommand(
            "INSERT INTO media.assets(organization_id, owner_person_id, owner_account_id, kind, original_name,
                original_mime, size_bytes, sha256, storage_key, status, metadata)
             SELECT CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'image',
                'OrchidAlbum ' || n || '.png', 'image/png', 1, repeat('3',64), uuidv7(),
                CASE WHEN n = 206 THEN 'CANCELLED' WHEN n = 207 THEN 'EXPIRED' ELSE 'READY' END,
                jsonb_build_object('folderPath', CASE WHEN n > 205 THEN 'Abandoned' ELSE 'Arts/Deep' END)
             FROM generate_series(1,207) n",
            [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId']],
        )->execute();
        $this->media->createFolder($scope, 'Arts/Deep');
        $this->media->createFolder($scope, 'Arts/Empty');
        $this->media->createFolder($scope, 'Abandoned');
        $this->media->deleteFolder($scope, 'Abandoned');
        $root = $this->media->listAssets($scope, ['folder' => '/']);
        self::assertSame(205, $root['fileCount']);
        self::assertSame(205, $root['totalBytes']);
        self::assertSame(['Arts'], $root['folders']);
        self::assertSame(['Deep', 'Empty'], $this->media->listAssets($scope, ['folder' => 'Arts', 'limit' => 1])['folders']);
        foreach (['Arts', 'Arts/Deep'] as $path) {
            $busy = $this->mediaRequest($owner['identity'], $org, 'delete_folder', status: 409, query: ['folderPath' => $path]);
            self::assertSame('folder_not_empty', $busy['code']);
        }
        $nested = $this->media->listAssets($scope, ['folder' => 'Arts/Deep', 'limit' => 1, 'offset' => 204]);
        self::assertSame(205, $nested['total']);
        self::assertCount(1, $nested['items']);
        $query = ['q' => 'OrchidAlbum', 'category' => 'documents'];
        $last = $this->search->search($owner['identity'], $org, $query + ['offset' => 199]);
        self::assertSame(205, $last['total']);
        self::assertSame(205, $last['facets']['documents']);
        self::assertCount(1, $last['items']);
        self::assertFalse($last['hasMore']);
        self::assertSame([], $this->search->search($owner['identity'], $org, $query + ['offset' => 200])['items']);
        self::assertSame(0, $this->search->search($peer['identity'], $org, $query)['total']);
        $this->db->createCommand(
            "UPDATE media.assets SET deleted_at=now() WHERE organization_id=CAST(:org AS uuid) AND status='READY'",
            [':org' => $org],
        )->execute();
        self::assertSame(['Deep', 'Empty'], $this->media->listAssets($scope, ['folder' => 'Arts'])['folders']);
        self::assertSame(['folderPath' => 'Arts/Deep'], $this->media->deleteFolder($scope, 'Arts/Deep'));
        self::assertSame(['Empty'], $this->media->listAssets($scope, ['folder' => 'Arts'])['folders']);
        self::assertSame(207, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.assets WHERE organization_id=CAST(:org AS uuid)',
            [':org' => $org],
        )->queryScalar());
    }

    public function testReservePlacesDirectUploadInFolderBeforeConfirmAndReplayCannotMoveIt(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('drive-placement');
        $owner = $this->createMember($org, 'Drive Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        self::assertIsString($bytes);
        $digest = ['sizeBytes' => strlen($bytes), 'sha256' => hash('sha256', $bytes)];
        $reservation = ['kind' => 'image', 'name' => 'nested.png', 'mime' => 'image/png'] + $digest;
        foreach ([null, ['folder'], 'Album/../private', "Album\0", str_repeat('a', 501)] as $path) {
            $error = $this->mediaRequest($owner, $org, 'reserve', null, $reservation + ['folderPath' => $path], status: 422);
            self::assertSame('invalid_folder_path', $error['code']);
        }
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.assets WHERE organization_id = CAST(:org AS uuid)',
            [':org' => $org],
        )->queryScalar());
        $reserved = $this->mediaRequest($owner, $org, 'reserve', null, $reservation + ['folderPath' => '/Art//./2026\Plans/']);
        $id = $reserved['assetId'];
        self::assertSame('/api/media/upload/' . $id, $reserved['uploadUrl']);
        $this->createdStorageKeys[] = (string) $this->db->createCommand(
            'SELECT storage_key::text FROM media.assets WHERE id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar();
        $asset = $this->media->asset($scope, $id);
        self::assertSame(MediaStatus::Reserved->value, $asset['status']);
        self::assertSame('Art/2026/Plans', $asset['metadata']['folderPath']);
        $result = $this->mediaRequest($owner, $org, 'upload', $id, bytes: $bytes);
        self::assertSame(MediaStatus::Ready->value, $result['status']);
        $folder = $this->media->listAssets($scope, ['folder' => '/Art/2026/Plans']);
        self::assertSame([$id], array_column($folder['items'], 'id'));
        self::assertSame([], $this->media->listAssets($scope, ['folder' => '/'])['items']);

        $error = $this->mediaRequest($owner, $org, 'confirm', $id, ['metadata' => ['sizeBytes' => 999]], status: 422);
        self::assertSame('size_mismatch', $error['code']);
        $error = $this->mediaRequest($owner, $org, 'confirm', $id, ['metadata' => ['sha256' => str_repeat('0', 64)]], status: 422);
        self::assertSame('checksum_mismatch', $error['code']);
        $confirm = ['metadata' => $digest + ['width' => 1, 'height' => 1, 'folderPath' => 'Art/2026/Plans']];
        $confirmed = $this->mediaRequest($owner, $org, 'confirm', $id, $confirm);
        self::assertSame(1, $confirmed['width']);
        self::assertSame('Art/2026/Plans', $confirmed['metadata']['folderPath']);
        $this->db->createCommand("UPDATE media.assets SET updated_at = now() - interval '1 day' WHERE id = CAST(:id AS uuid)", [':id' => $id])->execute();
        $before = $this->media->asset($scope, $id);
        $unchanged = $this->media->moveAsset($scope, $id, '/Art//./2026/Plans/');
        self::assertSame($before['updatedAt'], $unchanged['updatedAt']);
        $moved = $this->media->moveAsset($scope, $id, '/Done');
        self::assertNotSame($before['updatedAt'], $moved['updatedAt']);
        $replay = $this->mediaRequest($owner, $org, 'confirm', $id, $confirm);
        self::assertSame('Done', $replay['metadata']['folderPath']);
        self::assertSame($moved['updatedAt'], $replay['updatedAt']);
        $this->media->moveAsset($scope, $id, '/');
        $root = $this->mediaRequest($owner, $org, 'confirm', $id, $confirm);
        self::assertArrayNotHasKey('folderPath', $root['metadata']);
        self::assertSame([$id], array_column($this->media->listAssets($scope, ['folder' => '/'])['items'], 'id'));
    }

    public function testConfirmKeepsReservationWithoutBytesAndRecoversAfterInterruptedDirectUpload(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('confirm-recovery');
        $owner = $this->createMember($org, 'Recover Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        self::assertIsString($bytes);
        $asset = $this->media->reserveUpload($scope, 'image', 'recover.png', 'image/png', strlen($bytes), hash('sha256', $bytes), 'Inbox');
        $id = $asset['assetId'];
        $key = (string) $this->db->createCommand(
            'SELECT storage_key::text FROM media.assets WHERE id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar();
        $this->createdStorageKeys[] = $key;
        $error = $this->mediaRequest($owner, $org, 'confirm', $id, status: 422);
        self::assertSame('storage_object_missing', $error['code']);
        self::assertSame(MediaStatus::Reserved, $this->media->ownedUploadStatus($scope, $id));
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, $bytes);
            rewind($stream);
            $this->storageAdapter->write($key, $stream);
        } finally {
            fclose($stream);
        }
        $transaction = $this->db->beginTransaction();
        try {
            $ready = $this->mediaRequest($owner, $org, 'confirm', $id);
            self::assertSame(MediaStatus::Ready->value, $ready['status']);
        } finally {
            $transaction->rollBack();
        }
        self::assertSame(MediaStatus::Reserved, $this->media->ownedUploadStatus($scope, $id));
        self::assertTrue($this->storageAdapter->exists($key));
        $confirmed = $this->mediaRequest($owner, $org, 'confirm', $id, ['metadata' => ['folderPath' => 'Old', 'width' => 1]]);
        self::assertSame('Inbox', $confirmed['metadata']['folderPath']);
        self::assertSame(1, $confirmed['width']);
        self::assertSame(MediaStatus::Ready->value, $confirmed['status']);
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar());
    }

    public function testDirectAndRecoveredUploadRejectTheSameInvalidPayloadBeforeBecomingReady(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('upload-validation');
        $owner = $this->createMember($org, 'Upload Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        foreach ([
            ['short', 'longer', 'size_mismatch'],
            ['wrong', 'other', 'checksum_mismatch'],
            ['plain text', 'plain text', 'unsupported_mime_type'],
        ] as [$body, $expected, $code]) {
            $asset = $this->media->reserveUpload($scope, 'image', 'image.png', 'image/png', strlen($expected), hash('sha256', $expected));
            $id = $asset['assetId'];
            $key = (string) $this->db->createCommand('SELECT storage_key::text FROM media.assets WHERE id = :id', [':id' => $id])->queryScalar();
            $this->createdStorageKeys[] = $key;
            $direct = $this->mediaRequest($owner, $org, 'upload', $id, status: 422, bytes: $body);
            self::assertSame($code, $direct['code']);
            self::assertFalse($this->storageAdapter->exists($key));
            $stream = fopen('php://temp', 'w+b');
            try {
                fwrite($stream, $body);
                rewind($stream);
                $this->storageAdapter->write($key, $stream);
            } finally {
                fclose($stream);
            }
            $recovered = $this->mediaRequest($owner, $org, 'confirm', $id, status: 422);
            self::assertSame($code, $recovered['code']);
            self::assertSame(MediaStatus::Reserved->value, $this->media->asset($scope, $id)['status']);
        }
    }

    public function testDirectUploadFinishesOnlyTheLinkedOperationAfterReceivingTheBinary(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('upload-ready');
        $owner = $this->createMember($org, 'Ready Owner', 'education.teacher')['identity'];
        $scope = new MediaScope($org, $owner);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        self::assertIsString($bytes);
        $asset = $this->media->reserveUpload($scope, 'image', 'photo.png', 'image/png', strlen($bytes), hash('sha256', $bytes));
        $key = (string) $this->db->createCommand(
            'SELECT storage_key::text FROM media.assets WHERE id=CAST(:id AS uuid)',
            [':id' => $asset['assetId']],
        )->queryScalar();
        $this->createdStorageKeys[] = $key;
        $tracked = $this->operations->trackOperation($owner, $org, ['entityId' => $asset['assetId']]);
        $unrelated = $this->operations->execute($owner, $org, [
            'actionKey' => 'workspace.preference.set', 'mode' => 'deferred', 'entityId' => $asset['assetId'],
            'payload' => ['key' => 'later', 'value' => true],
        ]);
        $request = (new ServerRequest(method: 'PUT', headers: ['X-Platform-Organization' => $org]))
            ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $owner);
        $request->getBody()->write($bytes);
        $request->getBody()->rewind();
        $route = new CurrentRoute();
        $route->setRouteWithArguments(Route::put('/test'), ['operation' => 'upload', 'id' => $asset['assetId']]);
        $response = (new MediaAction())(
            $request,
            $route,
            $this->media,
            $this->responses,
            $this->authentication,
            $this->organizations,
            $this->mediaAuthorizer,
            $this->modules,
            $this->storageAdapter,
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertTrue($this->storageAdapter->exists($key));
        self::assertSame(MediaStatus::Ready, $this->media->ownedUploadStatus($scope, $asset['assetId']));
        $states = array_column($this->operations->listOperations($owner, $org)['items'], 'status', 'id');
        self::assertSame('completed', $states[$tracked['id']]);
        self::assertSame('pending', $states[$unrelated['id']]);
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM core.audit_events WHERE action='workspace.operation.completed' AND success
             AND actor_account_id=CAST(:actor AS uuid) AND resource_id=:op
             AND metadata->>'entityId'=:asset AND metadata->>'actionKey'='media.upload'
             AND metadata->>'status'='completed'",
            [':actor' => $owner->accountId, ':op' => $tracked['id'], ':asset' => $asset['assetId']],
        )->queryScalar());
    }

    public function testDriveCopyKeepsTheExtensionAndOriginalWhenLocalizingLongNames(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('copy-name');
        foreach (['en-US' => ' (copy)', 'ru-RU' => ' (копия)'] as $locale => $suffix) {
            $owner = $this->createMember($org, 'Owner', 'education.teacher', $locale);
            $scope = new MediaScope($org, $owner['identity']);
            $asset = $this->reserveBinaryForCleanup($scope);
            $this->db->createCommand(
                "UPDATE media.assets SET status = 'READY' WHERE id = :id",
                [':id' => $asset['id']],
            )->execute();
            $longExtension = 'a.' . str_repeat('b', 253);
            foreach ([
                str_repeat('Я', 251) . '.ogg' => str_repeat('Я', 251 - mb_strlen($suffix)) . $suffix . '.ogg',
                $longExtension => $longExtension,
            ] as $original => $expected) {
                $this->media->renameAsset($scope, $asset['id'], $original);
                $copy = $this->media->copyAsset($scope, $asset['id']);
                $this->createdStorageKeys[] = (string) $this->db->createCommand(
                    'SELECT storage_key::text FROM media.assets WHERE id = :id',
                    [':id' => $copy['id']],
                )->queryScalar();
                self::assertSame($expected, $copy['originalName']);
                self::assertSame($original, $this->media->asset($scope, $asset['id'])['originalName']);
            }
        }
    }

    public function testDriveCopyMovesBytesOutsideQuotaTransactionAndProtectsUnpublishedObjects(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('drive-copy');
        $owner = $this->createMember($org, 'Drive owner', 'education.teacher');
        $scope = new MediaScope($org, $owner['identity']);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        $asset = $this->media->reserveUpload($scope, 'image', 'source.png', 'image/png', strlen($bytes), hash('sha256', $bytes));
        $id = $asset['id'];
        $key = (string) $this->db->createCommand('SELECT storage_key::text FROM media.assets WHERE id = :id', [':id' => $id])->queryScalar();
        $this->createdStorageKeys[] = $key;
        $body = (new ServerRequest())->getBody();
        $body->write($bytes);
        $this->media->upload($scope, $id, $body);
        $queued = fn(string $path) => (bool) $this->db->createCommand(
            'SELECT 1 FROM storage.object_cleanup WHERE object_key = :path AND completed_at IS NULL',
            [':path' => $path],
        )->queryScalar();
        $observed = [];
        $handlers = $this->storageClients->internal()->getHandlerList();
        $handlers->appendInit(\Aws\Middleware::mapCommand(function (\Aws\CommandInterface $command) use ($id, &$observed, $queued) {
            if ($command->getName() === 'CopyObject') {
                $path = (string) $command['Key'];
                $this->createdStorageKeys[] = substr($path, strlen('objects/'));
                $this->cleanupPaths[] = $path;
                $observed[] = [$this->db->getTransaction() === null, $queued($path)];
                if (count($observed) === 2) {
                    $this->db->createCommand(
                        'UPDATE media.assets SET deleted_at = now() WHERE id = :id',
                        [':id' => $id],
                    )->execute();
                }
            }
            return $command;
        }), 'observe-drive-copy');
        try {
            $copy = $this->media->copyAsset($scope, $id, 'Folder');
            self::assertSame([[true, true]], $observed);
            self::assertNotSame($id, $copy['id']);
            self::assertSame('source (копия).png', $copy['originalName']);
            self::assertSame('Folder', $copy['metadata']['folderPath']);
            self::assertFalse($queued($this->cleanupPaths[0]));
            self::assertTrue($this->storageAdapter->exists($this->createdStorageKeys[1]));
            try {
                $this->media->copyAsset($scope, $id);
                self::fail('Concurrent source deletion must prevent publishing a copy.');
            } catch (MediaError $error) {
                self::assertSame('not_found', $error->reason);
            }
            self::assertSame([[true, true], [true, true]], $observed);
            self::assertTrue($queued($this->cleanupPaths[1]));
            self::assertSame(2, (int) $this->db->createCommand(
                'SELECT count(*) FROM media.assets WHERE organization_id = :org',
                [':org' => $org],
            )->queryScalar());
        } finally {
            $handlers->remove('observe-drive-copy');
        }
    }

    public function testDirectAndRecoveredUploadContendOnTheSameReservationInBothOrders(): void
    {
        $this->enableModule('media');
        $org = $this->createOrg('upload-race');
        $owner = $this->createMember($org, 'Upload owner', 'education.teacher');
        $scope = new MediaScope($org, $owner['identity']);
        $png = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=';
        $bytes = base64_decode($png, true);
        foreach ([true, false] as $directFirst) {
            $asset = $this->media->reserveUpload($scope, 'image', 'race.png', 'image/png', strlen($bytes), hash('sha256', $bytes));
            $id = $asset['id'];
            $key = (string) $this->db->createCommand(
                'SELECT storage_key::text FROM media.assets WHERE id = :id',
                [':id' => $id],
            )->queryScalar();
            $this->createdStorageKeys[] = $key;
            $stream = fopen('php://temp', 'w+b');
            try {
                fwrite($stream, $bytes);
                rewind($stream);
                $this->storageAdapter->write($key, $stream);
            } finally {
                fclose($stream);
            }
            // Block the quota SELECT FOR UPDATE even on a standalone installation with no identity row.
            $body = (new ServerRequest())->getBody();
            $body->write($bytes);
            $winner = $this->assertConcurrentWrite(
                $org,
                $owner,
                fn() => $this->db->createCommand('LOCK TABLE platform_runtime.installations IN EXCLUSIVE MODE')->execute(),
                [$id, $png, $directFirst ? 'media-confirm' : 'media-upload'],
                '409 already_ready',
                fn() => $directFirst ? $this->media->upload($scope, $id, $body) : $this->media->confirmUpload($scope, $id),
            );
            self::assertSame('READY', $winner['status']);
            self::assertSame(1, (int) $this->db->createCommand(
                "SELECT count(*) FROM realtime.outbox_events WHERE event_type = 'media.asset.ready' AND aggregate_id = :id",
                [':id' => $id],
            )->queryScalar());
            self::assertSame(0, (int) $this->db->createCommand(
                'SELECT count(*) FROM media.upload_sessions WHERE asset_id = :id',
                [':id' => $id],
            )->queryScalar());
        }
    }

    public function testMediaUploadCancelPurgesS3AndRejectsLateConfirm(): void
    {
        $orgId = $this->createOrg('mediacancel');
        $user = $this->createMember($orgId, 'Media User', 'education.teacher');
        $scope = new MediaScope($orgId, $user['identity']);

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

        $n1 = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('homework', 'hw_new', 'HW 1', eventKey: 'ev-1'));
        $dup = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('homework', 'hw_new', 'HW 1 Duplicate', eventKey: 'ev-1'));
        $n2 = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('system', 'sys_info', 'Sys Info', eventKey: 'ev-2'));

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
        $first = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('general', 'fixture', 'Search target 100%'));
        $second = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('general', 'fixture', 'Detail', 'Another SEARCH TARGET 100%'));
        $latest = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('media', 'media_processing_completed', 'Processing completed'));
        $this->notifications->notify($orgId, $other['personId'], new NotificationRequest('general', 'fixture', 'Search target 100%'));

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
            $this->notifications->notify($org, $user['personId'], new NotificationRequest('assessment', 'test', 'Disabled'));
            $this->notifications->notify($org, $user['personId'], new NotificationRequest('general', 'test', 'First', eventKey: 'push-repeat'));
            $this->notifications->notify($org, $user['personId'], new NotificationRequest('general', 'test', 'Repeat', eventKey: 'push-repeat'));
            $this->notifications->notify($org, $user['personId'], new NotificationRequest('general', 'test', 'Expired lease'));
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
            $this->modules->setEnabled('notifications', false);
            try {
                $this->notifications->resolvePushClick($user['identity'], $token);
                self::fail('A saved push link opened while Notifications was disabled.');
            } catch (HttpError $error) {
                self::assertSame(404, $error->status);
                self::assertSame('module_unavailable', $error->reason);
            } finally {
                $this->modules->setEnabled('notifications', true);
            }
            self::assertSame($click['item']['id'], $this->notifications->resolvePushClick($user['identity'], $token)['item']['id']);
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
            $delivery = $this->webPush;
            $this->modules->setEnabled('notifications', false);
            try {
                self::assertSame(0, $delivery->process(2));
            } finally {
                $this->modules->setEnabled('notifications', true);
            }
            self::assertSame(2, $delivery->process(2));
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

    public function testPrivacyModuleRegistrationsAndMissingSubjectCoverage(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $exports = $container->get(PersonalDataContributorRegistry::class)->all();
        self::assertContains('storage.export', array_map(static fn($c) => $c->code(), $exports));
        self::assertNotNull($container->get(PersonalDataErasureHandlerRegistry::class)->forAction('storage.space', 'delete'));

        $org = $this->createOrg('coverage');
        $user = $this->createMember($org, 'Coverage User', 'core.admin');
        $this->preferences->set($user['identity'], $org, ['key' => 'sidebar', 'value' => 'collapsed']);
        $missing = $container->get(CorePrivacyContributorCoverage::class)->missingForSubject($user['personId'], []);
        self::assertContains('workspace.account:retention', $missing);

        $policies = new RetentionPolicyRegistry([new RetentionPolicyDefinition('test.delete', 'withdrawal', 1, 'delete')]);
        $purposes = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition('test.workspace', 'consent', true, false, ['workspace'], ['person'], 'test.delete', 'operator'),
            new ProcessingPurposeDefinition('test.other', 'consent', true, false, ['identity'], ['person'], 'test.delete', 'operator'),
        ], $container->get(DataCategoryRegistry::class), $policies);
        $provider = new WorkspaceRetention(
            $this->db,
            $purposes,
            $policies,
            $container->get(DriveFolderPrivacy::class),
            $container->get(NotificationPrivacy::class),
            $container->get(\App\Core\Privacy\Application\SubjectAccounts::class),
        );
        $items = [...$provider->candidates(2, $user['personId'])];
        self::assertCount(1, $items);
        self::assertSame('workspace.account', $items[0]->resourceType);
        self::assertSame($user['personId'], $items[0]->resourceId);
        self::assertSame('test.workspace', $items[0]->purposeCode);
        self::assertNull($items[0]->triggeredAt);
        self::assertSame([], [...$provider->candidates(0)]);
    }

    public function testErasureCoverageRejectsUnconfiguredChatAndMediaWithoutTouchingPeers(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $org = $this->createOrg('erasure');
        $user = $this->createMember($org, 'Privacy User', 'core.admin');
        $peer = $this->createMember($org, 'Peer', 'core.admin');
        $room = $this->chat->createRoom($peer['identity'], $org, [
            'roomType' => 'group', 'title' => 'Privacy', 'memberPersonIds' => [$user['personId']],
        ]);
        $this->chat->sendMessage($user['identity'], $org, $room['id'], ['body' => 'Erase this text']);
        $this->chat->sendMessage($peer['identity'], $org, $room['id'], ['body' => 'Keep this text']);
        $scope = new MediaScope($org, $user['identity']);
        $asset = $this->media->reserveUpload($scope, 'image', 'private.png', 'image/png', 1, hash('sha256', 'x'));
        $key = $this->db->createCommand('SELECT storage_key::text FROM media.assets WHERE id = :id', [':id' => $asset['assetId']])->queryScalar();
        $missing = $container->get(CorePrivacyContributorCoverage::class)->missingForSubject($user['personId'], []);
        foreach (['chat.account', 'media.account'] as $type) {
            self::assertContains($type . ':retention', $missing);
        }
        $export = $container->get(\App\Media\Infrastructure\MediaPrivacyContributor::class)->collect(
            new PersonalDataExportContext($user['personId'], $asset['assetId'], $user['personId'], $user['accountId'], null, new DateTimeImmutable()),
        );
        self::assertSame([$asset['assetId']], array_column($export->records, 'id'));
        self::assertStringNotContainsString((string) $key, json_encode($export->records, JSON_THROW_ON_ERROR));
        self::assertSame(['Erase this text', 'Keep this text'], $this->db->createCommand(
            'SELECT body FROM chat.messages WHERE room_id = :room AND body IS NOT NULL ORDER BY seq',
            [':room' => $room['id']],
        )->queryColumn());
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.assets WHERE storage_key = :key',
            [':key' => $key],
        )->queryScalar());
    }

    public function testWorkspaceErasureRemovesPersonalTrashDataAndPreservesOwnerModuleDecision(): void
    {
        $org = $this->createOrg('trash-privacy');
        $owner = $this->createMember($org, 'Private Owner', 'education.teacher');
        $peer = $this->createMember($org, 'Private Peer', 'education.teacher');
        $asset = $this->reserveBinaryForCleanup(new MediaScope($org, $owner['identity']));
        $other = $this->reserveBinaryForCleanup(new MediaScope($org, $peer['identity']));
        $item = $this->trash->moveToTrash($owner['identity'], $org, 'media.asset', $asset['id']);
        $untouched = $this->trash->moveToTrash($peer['identity'], $org, 'media.asset', $other['id']);
        $receipt = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        for ($i = 0; $i < 2; ++$i) {
            self::assertSame('deleted', $this->erasureHandler->execute($owner['personId'], $owner['personId'], 'delete', $receipt));
        }
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM workspace.trash_items WHERE id=:id AND deleted_by_account_id IS NULL
              AND deleted_by_person_id IS NULL AND title='' AND subtitle='' AND metadata='{}' AND payload='{}'
              AND entity_id=:entity AND restore_status='trashed'",
            [':id' => $item['id'], ':entity' => $asset['id']],
        )->queryScalar());
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM workspace.trash_items WHERE id=:id AND deleted_by_account_id=:account',
            [':id' => $untouched['id'], ':account' => $peer['accountId']],
        )->queryScalar());
        self::assertTrue($this->storageAdapter->exists($asset['key']));
        try {
            $this->trash->restore($owner['identity'], $org, $item['id'], false);
            self::fail('Erased personal trash was restored.');
        } catch (HttpError $error) {
            self::assertSame(404, $error->status);
        }
    }

    public function testWorkspaceErasureBlocksActiveTrashWithoutOrphaningIt(): void
    {
        $org = $this->createOrg('trash-erasure');
        $user = $this->createMember($org, 'Trash User', 'core.admin');
        $item = (string) $this->db->createCommand(
            "INSERT INTO workspace.trash_items (organization_id, deleted_by_account_id, deleted_by_person_id, entity_type, entity_id, module_code)
             VALUES (:org, :account, :person, 'media.asset', uuidv7(), 'media') RETURNING id::text",
            [':org' => $org, ':account' => $user['accountId'], ':person' => $user['personId']],
        )->queryScalar();
        try {
            $this->erasureHandler->execute($user['personId'], $user['personId'], 'delete', $item);
            self::fail('Pending trash cannot be detached from its owner.');
        } catch (\DomainException) {
            self::assertNull($this->erasureHandler->reconcile($item));
            self::assertSame('trashed', $this->db->createCommand(
                'SELECT restore_status FROM workspace.trash_items WHERE id = :id',
                [':id' => $item],
            )->queryScalar());
        }
    }

    public function testArchivedSubjectRetainsOnlyTheirOwnAccountBasedPrivacyRecordsUntilErasure(): void
    {
        $org = $this->createOrg('subject-accounts');
        $owner = $this->createMember($org, 'Former Member', 'education.teacher');
        $peer = $this->createMember($org, 'Other Member', 'core.admin');
        $person = $owner['personId'];
        $account = $owner['accountId'];
        $transaction = $this->db->beginTransaction();
        try {
            foreach ([$owner, $peer] as $member) {
                $params = [':account' => $member['accountId'], ':org' => $org];
                $this->db->createCommand(
                    "INSERT INTO workspace.preferences(account_id,organization_id,key) VALUES(:account,:org,'display')",
                    $params,
                )->execute();
                $this->db->createCommand(
                    "INSERT INTO notifications.preferences(account_id,organization_id,category)
                     SELECT :account,:org,'topic-' || n FROM generate_series(1,201) n",
                    $params,
                )->execute();
                $this->db->createCommand(
                    'INSERT INTO notifications.delivery_settings(account_id,organization_id) VALUES(:account,:org)',
                    $params,
                )->execute();
            }
            $this->db->createCommand("UPDATE core.accounts SET status='archived', archived_at=now() WHERE id=:account", [
                ':account' => $account,
            ])->execute();
            $container = $this->container;
            $notifications = $container->get(NotificationPrivacy::class);
            $workspace = $container->get(WorkspaceRetention::class);
            self::assertSame([$person], $workspace->resourceIds($person));
            self::assertSame([$person], $notifications->subjects(1, $person));
            $all = $notifications->subjects(1000);
            self::assertContains($person, $all);
            self::assertContains($peer['personId'], $all);
            self::assertSame(array_slice($all, 0, 1), $notifications->subjects(1));
            $item = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
            self::assertFalse($this->erasureHandler->owns($item, $item));
            self::assertFalse($this->erasureHandler->owns($person, $peer['personId']));
            $export = $container->get(\App\Workspace\Infrastructure\WorkspacePrivacyContributor::class);
            $context = new PersonalDataExportContext(
                $person,
                $item,
                $peer['personId'],
                $peer['accountId'],
                null,
                new DateTimeImmutable(),
            );
            $records = $export->collect($context)->records;
            self::assertSame([$account], array_values(array_unique(array_column($records, 'accountId'))));
            $types = array_count_values(array_column($records, 'type'));
            self::assertSame(1, $types['preference']);
            self::assertSame(201, $types['notification_preference']);
            self::assertSame(1, $types['notification_delivery_settings']);
            self::assertCount(201, array_unique(array_column($records, 'category')));

            self::assertSame('deleted', $this->erasureHandler->execute($person, $person, 'delete', $item));
            self::assertSame([], $export->collect($context)->records);
            self::assertSame([], $workspace->resourceIds($person));
            self::assertSame([], $notifications->subjects(1, $person));
            self::assertSame([$peer['personId']], $notifications->subjects(1, $peer['personId']));
            self::assertSame(201, (int) $this->db->createCommand(
                'SELECT count(*) FROM notifications.preferences WHERE account_id=:peer',
                [':peer' => $peer['accountId']],
            )->queryScalar());
        } finally {
            $transaction->rollBack();
        }
    }

    public function testWorkspacePrivacyExportAndIdempotentErasure(): void
    {
        $orgId = $this->createOrg('privacy');
        $user = $this->createMember($orgId, 'Privacy User', 'core.admin');
        $scope = new MediaScope($orgId, $user['identity']);
        $peer = new MediaScope($orgId, $this->createMember($orgId, 'Private Peer', 'education.teacher')['identity']);
        $notice = $this->notifications->notify($orgId, $user['personId'], new NotificationRequest('system', 'sys_info', 'Private'));
        $otherNotice = $this->notifications->notify($orgId, $peer->personId, new NotificationRequest('system', 'sys_info', 'Other private notification'));
        $this->media->createFolder($peer, 'Other private folder');
        $asset = $this->media->reserveUpload($scope, 'image', 'retain.png', 'image/png', 1, hash('sha256', 'x'), 'Folder/1');
        $this->db->createCommand(
            "INSERT INTO media.folders(organization_id, owner_person_id, folder_path)
             SELECT CAST(:org AS uuid), CAST(:person AS uuid), 'Folder/' || n FROM generate_series(1,201) n",
            [':org' => $orgId, ':person' => $user['personId']],
        )->execute();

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
        $workspacePages = [];
        foreach ($export->sections as $section) {
            if ($section->contributorCode === 'workspace.export') {
                $workspacePages[] = $section->records;
            }
        }
        self::assertNotEmpty($workspacePages);
        $workspaceRecords = array_merge(...$workspacePages);
        self::assertNotEmpty($workspaceRecords);
        self::assertContains($notice['id'], array_column($workspaceRecords, 'id'));
        self::assertNotContains($otherNotice['id'], array_column($workspaceRecords, 'id'));
        $ownNotifications = array_filter($workspaceRecords, static fn(array $row): bool => $row['type'] === 'notification');
        self::assertSame([$notice['id']], array_column($ownNotifications, 'id'));
        self::assertContains('preference', array_column($workspaceRecords, 'type'));
        $folders = array_filter(
            $workspaceRecords,
            static fn(array $record): bool => $record['type'] === 'drive_folder',
        );
        self::assertCount(201, $folders);
        self::assertCount(201, array_unique(array_column($folders, 'folderPath')));
        self::assertContains('Folder/201', array_column($folders, 'folderPath'));
        self::assertNotContains('Other private folder', array_column($folders, 'folderPath'));

        $itemId = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        self::assertTrue($this->erasureHandler->owns($user['personId'], $user['personId']));
        $res1 = $this->erasureHandler->execute($user['personId'], $user['personId'], 'delete', $itemId);
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM media.folders WHERE owner_person_id=CAST(:person AS uuid)',
            [':person' => $user['personId']],
        )->queryScalar());
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM notifications.items WHERE id = :id',
            [':id' => $notice['id']],
        )->queryScalar());
        self::assertSame('Folder/1', $this->media->asset($scope, $asset['assetId'])['metadata']['folderPath']);
        self::assertSame(['Other private folder'], $this->media->listAssets($peer, ['folder' => '/'])['folders']);
        $this->media->createFolder($scope, 'After erasure');
        $res2 = $this->erasureHandler->execute($user['personId'], $user['personId'], 'delete', $itemId);
        self::assertSame('deleted', $res1);
        self::assertSame('deleted', $res2);
        self::assertSame('deleted', $this->erasureHandler->reconcile($itemId));
        self::assertContains('After erasure', $this->media->listAssets($scope, ['folder' => '/'])['folders']);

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
        $scope = new MediaScope($org, $owner['identity']);
        $id = (string) $this->db->createCommand(
            "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                original_mime, size_bytes, sha256, storage_key, status, media_state)
             VALUES (:org::uuid, :person::uuid, :account::uuid, 'image', 'retry.jpg', 'image/jpeg',
                42, repeat('a',64), uuidv7(), 'READY', 'FAILED') RETURNING id::text",
            [':org' => $org, ':person' => $owner['personId'], ':account' => $owner['accountId']],
        )->queryScalar();
        try {
            $this->media->reprocess(new MediaScope($org, $other['identity']), $id);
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

    public function testTrashCancelsOnlyUnfinishedDerivativesAndStaleWorkersCannotCancelRestoredJobs(): void
    {
        $org = $this->createOrg('media-restore');
        $owner = $this->createMember($org, 'Owner', 'education.teacher')['identity'];
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $queue = $container->get(\App\Media\Application\MediaProcessingQueue::class);
        $processor = $container->get(\App\Media\Application\MediaProcessor::class);
        $scope = new MediaScope($org, $owner);
        $bytes = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true);
        $id = $this->media->reserveUpload($scope, 'image', 'original.png', 'image/png', strlen($bytes), hash('sha256', $bytes))['id'];
        $key = $queue->asset($id)['storageKey'];
        $this->createdStorageKeys[] = $key;
        $stream = (new ServerRequest())->getBody();
        $stream->write($bytes);
        $this->media->upload($scope, $id, $stream);
        self::assertSame('PENDING', $queue->asset($id)['mediaState']);
        $job = $this->db->createCommand(
            "UPDATE media.processing_jobs SET state='RUNNING', worker_id='old', attempt_count=1,
                lease_expires_at=now()+interval '1 minute' WHERE asset_id=:id RETURNING id::text",
            [':id' => $id],
        )->queryScalar();
        $old = $queue->job($job);
        self::assertNotNull($old);
        $state = fn(): array => [$queue->job($job)['state'], $queue->asset($id)['mediaState']];
        $item = $this->trash->moveToTrash($owner, $org, 'media.asset', $id);
        self::assertSame(['CANCELLED', 'CANCELLED'], $state());
        self::assertSame('cancelled', $processor->process($old, 'old'));
        $this->trash->restore($owner, $org, $item['id']);
        self::assertSame(['PENDING', 'PENDING'], $state());
        self::assertSame('cancelled', $processor->process($old, 'old'));
        self::assertSame(['PENDING', 'PENDING'], $state());
        $this->db->createCommand(
            "UPDATE media.processing_jobs SET state='RUNNING', worker_id='new', attempt_count=1,
                lease_expires_at=now()+interval '1 minute' WHERE id=:id",
            [':id' => $job],
        )->execute();
        self::assertSame('cancelled', $processor->process($old, 'old'));
        self::assertSame(['RUNNING', 'PENDING'], $state());
        self::assertTrue($this->storageAdapter->exists($key));
        $processed = $processor->process($queue->job($job), 'new');
        $variants = $this->db->createCommand(
            'SELECT storage_key::text FROM media.variants WHERE asset_id = :id',
            [':id' => $id],
        )->queryColumn();
        array_push($this->createdStorageKeys, ...$variants);
        self::assertSame('ready', $processed, (string) $this->db->createCommand(
            'SELECT error_code FROM media.processing_jobs WHERE id = :job',
            [':job' => $job],
        )->queryScalar());
        self::assertCount(1, $variants);
        $item = $this->trash->moveToTrash($owner, $org, 'media.asset', $id);
        $this->trash->restore($owner, $org, $item['id']);
        self::assertSame(['READY', 'READY'], $state());
        self::assertTrue($this->storageAdapter->exists($variants[0]));
    }

    public function testMediaInboxResolvesCurrentFileNamesOnlyForLivePersonalTargets(): void
    {
        $org = $this->createOrg('media-inbox');
        $owner = $this->createMember($org, 'Owner', 'education.student');
        $other = $this->createMember($org, 'Other', 'education.student');
        $foreign = $this->createOrg('foreign-inbox');
        $scope = new MediaScope($org, $owner['identity']);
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
                new NotificationRequest(
                    'media',
                    $kind,
                    'Processing status',
                    resourceType: 'media.asset',
                    resourceId: $id,
                    resourcePath: '/drive',
                    accountId: $owner['accountId'],
                    groupKey: 'media:' . $id,
                ),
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
            new NotificationRequest(
                'media',
                'media_processing_completed',
                'private.jpg',
                body: 'Private folder',
                accountId: $account,
            ),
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
            new NotificationRequest(
                'media',
                'media_processing_failed',
                'private.jpg',
                body: 'Private folder',
                accountId: $account,
            ),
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
            new NotificationRequest(
                'homework',
                'homework_published',
                'Should not be stored',
            ),
        ));
        self::assertNull($this->notifications->notify(
            $org,
            $member['personId'],
            new NotificationRequest(
                'homework',
                'homework_published',
                'Wrong account',
                accountId: $outsider['accountId'],
            ),
        ));

        $created = $this->notifications->notify(
            $org,
            $member['personId'],
            new NotificationRequest(
                'not-a-category',
                'media_processing_failed',
                'Media failure',
                eventKey: 'test:media-failure:' . bin2hex(random_bytes(4)),
            ),
        );
        self::assertIsArray($created);
        self::assertSame('media', $created['category']);

        $duplicate = $this->notifications->notify(
            $org,
            $member['personId'],
            new NotificationRequest(
                'media',
                'media_processing_failed',
                'Media failure',
                eventKey: 'test:media-failure-duplicate',
            ),
        );
        $sameEvent = $this->notifications->notify(
            $org,
            $member['personId'],
            new NotificationRequest(
                'media',
                'media_processing_failed',
                'Media failure',
                eventKey: 'test:media-failure-duplicate',
            ),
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
            new NotificationRequest(
                'homework',
                'homework_published',
                'Membership ended',
            ),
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
                new NotificationRequest(
                    'homework',
                    'homework_published',
                    'Algebra homework',
                    resourcePath: '/student/homework/123',
                    eventKey: 'test:notification-email',
                    accountId: $member['accountId'],
                ),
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
            new NotificationRequest(
                'homework',
                'homework_published',
                'Private assignment',
                eventKey: 'test:ownership:' . bin2hex(random_bytes(4)),
            ),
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
