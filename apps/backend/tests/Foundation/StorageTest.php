<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Api\Shared\ResponseFactory;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Core\Time\Application\ClockInterface;
use App\DeviceManagement\Application\DeviceService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationFileTransfers;
use App\Education\Application\EducationService;
use App\Education\Application\EducationStore;
use App\Education\Application\FileStore;
use App\Education\Application\HomeworkFileService;
use App\Education\Application\StoredFile;
use App\Education\Infrastructure\EducationStorageReferences;
use App\Environment;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Media\Infrastructure\MediaStorageReferences;
use App\PlatformRuntime\ControlPlaneConnection;
use App\PlatformRuntime\EffectiveRuntimeEntitlements;
use App\PlatformRuntime\InstallationAccess;
use App\PlatformRuntime\PlanLimitExceeded;
use App\Shared\Application\HttpError;
use App\Storage\Api\StorageAction;
use App\Storage\Application\StorageAccess;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageScope;
use App\Storage\Application\StorageService;
use App\Storage\Application\StorageStore;
use App\Storage\Infrastructure\StorageCapacity;
use App\Storage\Infrastructure\StorageTransferService;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use DateTimeImmutable;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\DataResponse\DataStream\DataStream;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Router\CurrentRoute;
use Yiisoft\Router\Route;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class StorageTest extends TestCase
{
    private ConnectionInterface $db;
    private ContainerInterface $container;
    private TransactionInterface $transaction;
    private StorageAccess $access;
    private StorageStore $store;
    private StorageService $service;
    private EducationService $education;
    private EducationAccess $educationAccess;
    private DeviceService $devices;
    private AuthenticatedIdentity $teacher;
    private AuthenticatedIdentity $studentIdentity;
    private StorageScope $studentScope;
    private string $studentId;
    private string $organization;

    protected function setUp(): void
    {
        self::assertSame('1', getenv('EDUCATION_ENABLED'), 'Run the dedicated Education suite with its module enabled.');
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->container = $container;
        $this->db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($this->db);
        $this->transaction = $this->db->beginTransaction();
        foreach (['education', 'storage', 'device_management'] as $module) {
            $this->db->createCommand(
                "UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code=:code",
                [':code' => $module],
            )->execute();
        }
        $this->store = $container->get(StorageStore::class);
        $this->access = $container->get(StorageAccess::class);
        $this->service = $container->get(StorageService::class);
        $this->devices = $container->get(DeviceService::class);
        $this->educationAccess = $container->get(EducationAccess::class);
        $educationStore = $container->get(EducationStore::class);
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-03-08T14:00:00Z');
            }
        };
        $this->education = new EducationService(
            $educationStore,
            $this->educationAccess,
            $clock,
            $container->get(FileStore::class),
            $container->get(\App\Education\Application\Mutation::class),
            $container->get(PermissionService::class),
            $container->get(OrganizationRepository::class),
        );
        $this->organization = (string) $this->db->createCommand("INSERT INTO core.organizations(code,name)
            VALUES(:code,'Storage test') RETURNING id::text", [':code' => 'storage.test.' . bin2hex(random_bytes(8))])->queryScalar();
        $person = $this->person('Storage teacher');
        $this->member($person);
        $teacherAccount = $this->account($person, 'Storage teacher', 'education.teacher');
        $educationStore->grantTeacher($this->organization, $teacherAccount, $person);
        $this->teacher = new AuthenticatedIdentity($teacherAccount, $person, $this->id(), ['education.teacher'], [], 'en-US', 'UTC');
        $studentPerson = $this->person('Storage student');
        $this->member($studentPerson);
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Storage group']);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $studentPerson]);
        $this->studentId = (string) $student['id'];
        $studentAccount = $this->account($studentPerson, 'Storage student', 'education.student');
        $invite = $this->education->write('invite_student', $this->educationScope(), [], $student['id']);
        $this->studentIdentity = new AuthenticatedIdentity($studentAccount, $studentPerson, $this->id(), ['education.student'], [], 'ru-RU', 'UTC');
        $this->education->activateInvite($this->studentIdentity, $studentPerson, ['code' => $invite['code']]);
        $this->studentScope = $this->access->studentScope($this->studentIdentity, $this->organization);
    }

    public function testUnlicensedInstallationRejectsGrowth(): void
    {
        $this->manageInstallation();
        $this->expectException(PlanLimitExceeded::class);
        $this->store->storeVersion($this->studentScope, 'item.txt', 5, hash('sha256', 'hello'), $this->id(), null);
    }

    private function manageInstallation(): void
    {
        $this->db->createCommand("INSERT INTO platform_runtime.installations
            (deployment_mode, environment, application_version, release_id, release_channel)
            VALUES ('on_prem', 'test', '1.0', 'test', 'stable')")->execute();
    }

    private function assignment(): string
    {
        return (string) $this->db->createCommand(
            "INSERT INTO education.homework_assignments(organization_id,author_account_id,author_person_id,title,type)
             VALUES (:org::uuid,:account::uuid,:person::uuid,'Quota','files') RETURNING id::text",
            [':org' => $this->organization, ':account' => $this->teacher->accountId, ':person' => $this->teacher->personId],
        )->queryScalar();
    }

    public function testInstallationUsageCountsSharedOriginalsAndLiveReservationsOnce(): void
    {
        $capacity = $this->container->get(StorageCapacity::class);
        $baseline = $capacity->usedBytes();
        $scope = $this->educationScope();
        $key = $this->id();
        $hash = hash('sha256', 'hello');
        $version = $this->store->storeVersion($this->studentScope, 'item.txt', 5, $hash, $key, null);
        $this->education->uploadStored($scope, new StoredFile($key, 'file.txt', 'text/plain', 5, $hash), null, false);
        self::assertSame($baseline + 5, $capacity->usedBytes());
        $this->container->get(HomeworkFileService::class)->uploadStored(
            $scope,
            $this->assignment(),
            new StoredFile($this->id(), 'task.txt', 'text/plain', 5, $hash),
        );
        $media = $this->container->get(MediaService::class);
        $drive = new MediaScope($this->organization, $this->teacher);
        $asset = $media->reserveUpload($drive, 'image', 'quota.png', 'image/png', 8, str_repeat('a', 64));
        $transfer = $this->container->get(EducationFileTransfers::class)->start($scope, 'file', null, [
            'name' => 'document.txt', 'sizeBytes' => 6, 'sha256' => str_repeat('b', 64),
        ]);
        self::assertSame($baseline + 24, $capacity->usedBytes());
        $this->db->createCommand(
            "UPDATE media.upload_sessions SET expires_at=now()-interval '1 minute' WHERE asset_id=:id::uuid",
            [':id' => $asset['id']],
        )->execute();
        self::assertSame($baseline + 16, $capacity->usedBytes());
        $this->db->createCommand("UPDATE media.assets SET status='READY' WHERE id=:id::uuid", [':id' => $asset['id']])->execute();
        $this->db->createCommand("INSERT INTO media.variants(asset_id,variant_key,storage_key,mime_type,size_bytes)
            VALUES (:id::uuid,'preview',uuidv7(),'image/png',3)", [':id' => $asset['id']])->execute();
        $this->db->createCommand(
            "UPDATE education.file_transfers SET expires_at=now()-interval '1 minute' WHERE id=:id::uuid",
            [':id' => $transfer['id']],
        )->execute();
        self::assertSame($baseline + 18, $capacity->usedBytes());

        $this->manageInstallation();
        $entitlements = $this->createStub(EffectiveRuntimeEntitlements::class);
        $entitlements->method('forInstallation')->willReturn(['limit.storage_bytes' => $baseline + 19]);
        $managed = new StorageCapacity($this->db, new InstallationAccess($this->db, $entitlements, new ControlPlaneConnection('', '')), [
            $this->container->get(MediaStorageReferences::class),
            $this->container->get(EducationStorageReferences::class),
        ]);
        $managed->assertGrowth(1);
        $managed->assertPublication($key, 5);
        // Replacing the shared copy leaves the original charged to Education.
        $this->expectException(PlanLimitExceeded::class);
        $managed->assertVersion($version['fileId'], 2, $this->id());
    }

    public function testUnlicensedInstallationRejectsDriveAndEducationGrowthButAllowsRemoval(): void
    {
        $media = $this->container->get(MediaService::class);
        $drive = new MediaScope($this->organization, $this->teacher);
        $reserve = fn() => $media->reserveUpload($drive, 'image', 'quota.png', 'image/png', 8, str_repeat('a', 64));
        $asset = $reserve();
        $this->db->createCommand("UPDATE media.assets SET status='READY' WHERE id=:id::uuid", [':id' => $asset['id']])->execute();
        $scope = $this->educationScope();
        $assignment = $this->assignment();
        $stored = new StoredFile($this->id(), 'file.txt', 'text/plain', 5, hash('sha256', 'hello'));
        $this->manageInstallation();
        foreach ([
            $reserve,
            fn() => $media->copyAsset($drive, $asset['id']),
            fn() => $this->container->get(EducationFileTransfers::class)->start($scope, 'file', null, [
                'name' => $stored->name, 'sizeBytes' => $stored->size, 'sha256' => $stored->sha256,
            ]),
            fn() => $this->education->uploadStored($scope, $stored, null, false),
            fn() => $this->container->get(HomeworkFileService::class)->uploadStored($scope, $assignment, $stored),
        ] as $operation) {
            try {
                $operation();
                self::fail('Managed growth without an active entitlement must fail.');
            } catch (PlanLimitExceeded $error) {
                self::assertSame('No active entitlement.', $error->getMessage());
            }
        }
        $trash = $this->container->get(WorkspaceTrashService::class);
        $item = $trash->moveToTrash($this->teacher, $this->organization, 'media.asset', $asset['id']);
        $this->expectException(PlanLimitExceeded::class);
        $trash->restore($this->teacher, $this->organization, $item['id']);
    }

    public function testReplacingASharedObjectCannotClaimItsBytesForAReservation(): void
    {
        $file = new StoredFile($this->id(), 'file.txt', 'text/plain', 5, hash('sha256', 'hello'));
        $this->store->storeVersion($this->studentScope, $file->name, $file->size, $file->sha256, $file->key, null);
        $this->education->uploadStored($this->educationScope(), $file, null, false);
        $ticket = $this->service->write('ticket', $this->studentScope, [
            'purpose' => 'upload', 'path' => $file->name, 'expectedSize' => 2, 'expectedSha256' => hash('sha256', 'hi'),
        ]);
        $this->manageInstallation();
        $this->expectException(PlanLimitExceeded::class);
        $this->container->get(StorageTransferService::class)->start($this->studentScope, [
            'ticketId' => $ticket['id'], 'token' => $ticket['token'],
        ]);
    }

    public function testHomeworkTrashReleasesAndRechecksAllAttachments(): void
    {
        $capacity = $this->container->get(StorageCapacity::class);
        $baseline = $capacity->usedBytes();
        $assignment = $this->assignment();
        foreach (['first.txt', 'second.txt'] as $name) {
            $this->container->get(HomeworkFileService::class)->uploadStored(
                $this->educationScope(),
                $assignment,
                new StoredFile($this->id(), $name, 'text/plain', 5, hash('sha256', 'hello')),
            );
        }
        self::assertSame($baseline + 10, $capacity->usedBytes());
        $trash = $this->container->get(WorkspaceTrashService::class);
        $item = $trash->moveToTrash($this->teacher, $this->organization, 'education.homework', $assignment);
        self::assertSame($baseline, $capacity->usedBytes());
        $this->manageInstallation();
        $this->expectException(PlanLimitExceeded::class);
        $trash->restore($this->teacher, $this->organization, $item['id']);
    }

    protected function tearDown(): void
    {
        $this->transaction->rollBack();
    }

    public function testCreatingASpaceBindsItsStudentToTheOrganizationAndResolvesAgentOwnership(): void
    {
        $foreign = new StorageScope($this->id(), '', '', 'en-US', 'UTC', $this->studentId);
        $this->assertError(409, fn() => $this->store->space($foreign));
        self::assertNull($this->store->spaceByStudent($foreign->organizationId, $foreign->studentId));

        $agent = new StorageScope($this->organization, '', '', 'en-US', 'UTC', $this->studentId);
        $space = $this->store->space($agent);
        self::assertSame($this->teacher->accountId, $space['accountId']);
        self::assertSame($this->studentScope->personId, $space['subjectPersonId']);
        self::assertSame($space['id'], $this->store->space($this->studentScope)['id']);
    }

    public function testCreatingASpaceRejectsAnotherSubjectAndUsesTheStudentAccount(): void
    {
        $forged = new StorageScope($this->organization, $this->teacher->accountId, $this->teacher->personId, 'en-US', 'UTC', $this->studentId);
        $this->assertError(403, fn() => $this->store->space($forged));
        self::assertNull($this->store->spaceByStudent($this->organization, $this->studentId));
        $space = $this->store->space($this->studentScope);
        self::assertSame($this->studentScope->accountId, $space['accountId']);
        $recovery = $this->container->get(\App\Storage\Infrastructure\RecoveryDependencyContributor::class);
        self::assertFalse($recovery->hasPendingRecovery($this->studentScope->personId));
    }

    public function testStudentUploadsVersionsAndDownloadsWithTickets(): void
    {
        $space = $this->service->read('space', $this->studentScope, []);
        self::assertSame(0, $space['fileCount']);

        $uploadTicket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'upload', 'path' => 'docs/hello.txt']);
        $content = 'Hello documents';
        $first = $this->service->uploadWithTicket($uploadTicket['token'], $this->stream($content), hash('sha256', $content));
        self::assertSame(1, $first['version']);
        $this->assertError(404, fn() => $this->service->uploadWithTicket($uploadTicket['token'], $this->stream($content), null));

        $files = $this->service->read('files', $this->studentScope, []);
        self::assertSame(
            [['path' => 'docs/hello.txt', 'version' => 1]],
            array_map(static fn(array $row): array => ['path' => $row['path'], 'version' => $row['version']], $files['items']),
        );

        $downloadTicket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'download', 'path' => 'docs/hello.txt']);
        $download = $this->service->downloadWithTicket($downloadTicket['token']);
        self::assertSame($content, stream_get_contents($download['stream']));
        self::assertSame(hash('sha256', $content), $download['sha256']);
        $this->assertError(404, fn() => $this->service->downloadWithTicket($downloadTicket['token']));

        $secondContent = 'Hello documents v2';
        $secondTicket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'upload', 'path' => 'docs/hello.txt']);
        $second = $this->service->uploadWithTicket($secondTicket['token'], $this->stream($secondContent), hash('sha256', $secondContent));
        self::assertSame(2, $second['version']);
        self::assertSame(1, $this->service->read('space', $this->studentScope, [])['fileCount']);
    }

    public function testPathTraversalAndLimitsAreRejected(): void
    {
        $this->assertError(422, fn() => $this->service->write(
            'ticket',
            $this->studentScope,
            ['purpose' => 'upload', 'path' => '../secret.txt'],
        ));
        $this->assertError(422, fn() => $this->service->write(
            'ticket',
            $this->studentScope,
            ['purpose' => 'upload', 'path' => '/absolute.txt'],
        ));
        $this->assertError(422, fn() => $this->service->write(
            'ticket',
            $this->studentScope,
            ['purpose' => 'upload', 'path' => 'a/../b.txt'],
        ));
        $this->assertError(422, fn() => $this->service->write(
            'ticket',
            $this->studentScope,
            ['purpose' => 'upload', 'path' => ''],
        ));
        $this->assertError(422, fn() => $this->service->write(
            'ticket',
            $this->studentScope,
            ['purpose' => 'nonsense', 'path' => 'a.txt'],
        ));
        $ticket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'upload', 'path' => 'nested\\folder\\a.txt']);
        $content = str_repeat('x', 1024);
        $this->service->uploadWithTicket($ticket['token'], $this->stream($content), hash('sha256', $content));
        self::assertSame('nested/folder/a.txt', $this->service->read('files', $this->studentScope, [])['items'][0]['path']);
    }

    public function testDirectoryPagesDoNotFlattenSubfoldersOrTreatWildcardsAsPatterns(): void
    {
        $space = $this->store->space($this->studentScope);
        $this->db->createCommand(
            "INSERT INTO storage.files(space_id,path)
             SELECT CAST(:space AS uuid), path FROM (
                SELECT 'work_%/file-' || lpad(i::text,4,'0') || '.txt' AS path FROM generate_series(1,1001) i
                UNION ALL VALUES ('work_%/child/a.txt'), ('work_%/child/deep/b.txt'), ('work_%/other/c.txt'),
                                 ('work_foo/not-a-match.txt'), ('root.txt')
             ) source",
            [':space' => $space['id']],
        )->execute();
        [$code, $root] = $this->storageRequest('files', 'GET', query: ['folder' => '']);
        self::assertSame(200, $code);
        self::assertSame(['root.txt'], array_column($root['items'], 'path'));
        self::assertSame(['work_%', 'work_foo'], $root['folders']);
        self::assertNull($root['nextOffset']);

        [$code, $first] = $this->storageRequest('files', 'GET', query: ['folder' => 'work_%']);
        self::assertSame(200, $code);
        self::assertCount(50, $first['items']);
        self::assertSame('work_%/file-0001.txt', $first['items'][0]['path']);
        self::assertSame('work_%/file-0050.txt', $first['items'][49]['path']);
        self::assertSame(['work_%/child', 'work_%/other'], $first['folders']);
        self::assertSame(50, $first['nextOffset']);

        [$code, $last] = $this->storageRequest('files', 'GET', query: ['folder' => 'work_%', 'offset' => '1000']);
        self::assertSame(200, $code);
        self::assertSame(['work_%/file-1001.txt'], array_column($last['items'], 'path'));
        self::assertSame($first['folders'], $last['folders']);
        self::assertNull($last['nextOffset']);

        [, $flat] = $this->storageRequest('files', 'GET');
        self::assertCount(50, $flat['items']);
        self::assertArrayNotHasKey('folders', $flat);
        self::assertContains('work_%/child/a.txt', array_column($flat['items'], 'path'));
    }

    public function testStudentDeleteUsesWorkspaceAndRestorePreservesVersionsBytesAndQuota(): void
    {
        $path = 'course/work.txt';
        $v1 = 'first version of the original document';
        $v2 = 'verified second version';
        $this->uploadDocument($path, $v1);
        $this->uploadDocument($path, $v2);
        $file = $this->store->fileByPath($this->studentScope, $path);
        self::assertNotNull($file);
        $body = ['path' => $path, 'fileId' => $file['id']];
        $before = $this->outboxCount('storage.file.changed', $file['id']);
        $realtime = $this->container->get(\App\Realtime\Application\RealtimeService::class);
        $cursor = $realtime->latestSeq($this->organization);
        $history = fn() => array_column($realtime->sinceSeq(
            $this->studentScope->accountId,
            $this->studentScope->personId,
            $this->organization,
            'user:' . $this->studentScope->personId,
            $cursor,
        ), 'eventType');
        self::assertSame([$file['id']], $this->access->visibleFileIds($this->studentIdentity, $this->organization, [$file['id'], $this->id()]));
        self::assertSame([], $this->access->visibleFileIds($this->teacher, $this->organization, [$file['id']]));
        $tx = $this->db->beginTransaction();
        try {
            foreach (['storage', 'education'] as $module) {
                $this->db->createCommand(
                    "INSERT INTO core.feature_flags (code, enabled, rollout_percent, config)
                     VALUES (:code, true, 100, CAST(:config AS jsonb))",
                    [':code' => 'module.' . $module, ':config' => json_encode(['users' => [$this->studentIdentity->accountId => false]], JSON_THROW_ON_ERROR)],
                )->execute();
                self::assertSame([], $this->access->visibleFileIds($this->studentIdentity, $this->organization, [$file['id']]));
                $this->db->createCommand('DELETE FROM core.feature_flags WHERE code=:code', [':code' => 'module.' . $module])->execute();
            }
        } finally {
            $tx->rollBack();
        }
        [$code, $deleted] = $this->storageRequest('delete_file', 'DELETE', $body);
        self::assertSame(200, $code);
        self::assertTrue($deleted['deleted']);
        self::assertSame($path, $deleted['path']);
        $trashId = $deleted['trashItemId'];
        self::assertSame([$code, $deleted], $this->storageRequest('delete_file', 'DELETE', $body));
        self::assertSame([200, ['path' => $path, 'deleted' => true]], $this->storageRequest('delete_file', 'DELETE', ['path' => $path]));
        self::assertNull($this->store->fileByPath($this->studentScope, $path));
        self::assertSame(0, $this->store->space($this->studentScope)['fileCount']);
        self::assertSame($before + 1, $this->outboxCount('storage.file.changed', $file['id']));
        self::assertSame(1, $this->outboxCount('workspace.trash.updated', $trashId));
        self::assertSame([], $this->access->visibleFileIds($this->studentIdentity, $this->organization, [$file['id']]));
        self::assertContains('storage.file.changed', $history());
        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='storage'")->execute();
        self::assertNotContains('storage.file.changed', $history());
        $this->db->createCommand("UPDATE core.modules SET enabled=true, disabled_at=NULL WHERE code='storage'")->execute();
        self::assertContains('storage.file.changed', $history());

        $trash = $this->container->get(WorkspaceTrashService::class);
        $items = $trash->listTrash($this->studentIdentity, $this->organization, ['category' => 'files'])['items'];
        self::assertSame([$trashId], array_column($items, 'id'));
        self::assertSame(hash('sha256', $v2), $items[0]['metadata']['sha256']);
        self::assertSame([2, 1], array_column($this->store->fileVersions($this->studentScope, $path), 'version'));
        // An offline Agent still sees the original path as deleted, not as a vacant upload target.
        $device = $this->devices->write('create_device', $this->deviceScope(), ['name' => 'Stale sync PC', 'number' => '6']);
        $manifest = $this->store->mergeManifest($this->studentScope, 1, [[
            'path' => $path, 'op' => 'update', 'sha256' => hash('sha256', $v1),
            'size' => strlen($v1), 'baseSha256' => hash('sha256', $v2),
        ]], $device['id']);
        self::assertCount(1, $manifest['conflicts']);
        self::assertTrue($manifest['conflicts'][0]['serverDeleted']);
        self::assertSame(hash('sha256', $v2), $this->store->conflicts($this->studentScope, 0)[0]['serverSha256']);
        self::assertSame([], $manifest['uploads']);

        $this->uploadDocument($path, 'same-name replacement');
        $replacement = $this->store->fileByPath($this->studentScope, $path);
        self::assertNotNull($replacement);
        self::assertNotSame($file['id'], $replacement['id']);
        self::assertSame([$code, $deleted], $this->storageRequest('delete_file', 'DELETE', $body));
        self::assertSame($replacement['id'], $this->store->fileByPath($this->studentScope, $path)['id']);
        $otherOrganization = $this->id();
        [$wrongOrganizationCode] = $this->storageRequest('delete_file', 'DELETE', $body, organization: $otherOrganization);
        self::assertContains($wrongOrganizationCode, [403, 404]);
        try {
            $trash->restore($this->studentIdentity, $otherOrganization, $trashId);
            self::fail('Cross-organization restore was authorized.');
        } catch (HttpError $error) {
            self::assertSame(403, $error->status);
        }

        try {
            $trash->restore($this->studentIdentity, $this->organization, $trashId);
            self::fail('Restore silently overwrote a replacement.');
        } catch (HttpError $error) {
            self::assertSame(409, $error->status);
            self::assertSame('restore_conflict', $error->reason);
            self::assertSame($replacement['id'], $error->meta['existingId']);
        }
        $space = $this->store->space($this->studentScope);
        $this->db->createCommand('UPDATE storage.spaces SET max_files=1 WHERE id=CAST(:id AS uuid)', [':id' => $space['id']])->execute();
        try {
            $trash->restore($this->studentIdentity, $this->organization, $trashId, true);
            self::fail('Restore exceeded the space quota.');
        } catch (HttpError $error) {
            self::assertSame(409, $error->status);
            self::assertSame('quota_exceeded', $error->reason);
        }
        self::assertSame(1, $this->outboxCount('workspace.trash.updated', $trashId));

        $this->db->createCommand(
            'UPDATE storage.spaces SET max_files=2,max_bytes=:max WHERE id=CAST(:id AS uuid)',
            [':id' => $space['id'], ':max' => strlen('same-name replacement') + strlen($v2) - 1],
        )->execute();
        try {
            $trash->restore($this->studentIdentity, $this->organization, $trashId, true);
            self::fail('Restore exceeded the byte quota.');
        } catch (HttpError $error) {
            self::assertSame(409, $error->status);
            self::assertSame('quota_exceeded', $error->reason);
        }
        $this->db->createCommand(
            'UPDATE storage.spaces SET max_bytes=:max WHERE id=CAST(:id AS uuid)',
            [':id' => $space['id'], ':max' => strlen('same-name replacement') + strlen($v2)],
        )->execute();
        $restored = $trash->restore($this->studentIdentity, $this->organization, $trashId, true);
        self::assertTrue($restored['renamed']);
        $restorePath = 'course/' . $restored['restoredTitle'];
        self::assertSame($file['id'], $this->store->fileByPath($this->studentScope, $restorePath)['id']);
        $versions = $this->store->fileVersions($this->studentScope, $restorePath);
        self::assertSame([2, 1], array_column($versions, 'version'));
        self::assertSame([hash('sha256', $v2), hash('sha256', $v1)], array_column($versions, 'sha256'));
        self::assertSame(2, $this->outboxCount('workspace.trash.updated', $trashId));
        self::assertSame($before + 2, $this->outboxCount('storage.file.changed', $file['id']));
        $ticket = $this->service->write('ticket', $this->studentScope, ['path' => $restorePath, 'purpose' => 'download']);
        $download = $this->service->downloadWithTicket($ticket['token'], actorScope: $this->studentScope);
        try {
            self::assertSame($v2, stream_get_contents($download['stream']));
        } finally {
            fclose($download['stream']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function purges(): iterable
    {
        yield 'one item' => ['deletePermanent'];
        yield 'emptied trash' => ['emptyTrash'];
        yield 'expired trash' => ['cleanupExpired'];
    }

    #[DataProvider('purges')]
    public function testDownloadedAndSynchronizedFilesCanBePurgedWithoutLosingManifestHistory(string $purge): void
    {
        $device = $this->devices->write('create_device', $this->deviceScope(), ['name' => 'Purge PC', 'number' => '7']);
        $enrollment = $this->devices->write('device_enroll', $this->deviceScope(), [], $device['id']);
        $this->devices->agentEnroll(['code' => $enrollment['code']]);
        $this->devices->agentHeartbeat($device['id'], ['state' => ['machineReady' => true]]);
        $this->devices->write('device_session', $this->deviceScope(), ['studentId' => $this->studentId], $device['id']);
        $content = 'synchronized content';
        $sha = hash('sha256', $content);
        $manifest = $this->service->agentManifest($device['id'], [
            'version' => 1,
            'entries' => [['path' => 'notes.txt', 'op' => 'add', 'sha256' => $sha, 'size' => strlen($content)]],
        ]);
        $this->service->uploadWithTicket($manifest['uploads'][0]['token'], $this->stream($content), $sha);
        $this->service->agentSync($device['id'], ['version' => 1]);
        $used = $this->service->write('ticket', $this->studentScope, ['purpose' => 'download', 'path' => 'notes.txt']);
        self::assertSame($content, stream_get_contents($this->service->downloadWithTicket($used['token'])['stream']));
        $pending = $this->service->write('ticket', $this->studentScope, ['purpose' => 'download', 'path' => 'notes.txt']);
        $file = $this->store->fileByPath($this->studentScope, 'notes.txt');
        self::assertNotNull($file);

        $trash = $this->container->get(WorkspaceTrashService::class);
        $item = $trash->moveToTrash($this->studentIdentity, $this->organization, 'storage.file', $file['id']);
        if ($purge === 'cleanupExpired') {
            $this->db->createCommand(
                "UPDATE workspace.trash_items SET expires_at = '2000-01-01' WHERE id = CAST(:id AS uuid)",
                [':id' => $item['id']],
            )->execute();
            $trash->cleanupExpired(1);
        } elseif ($purge === 'emptyTrash') {
            self::assertSame(1, $trash->emptyTrash($this->studentIdentity, $this->organization)['purgedCount']);
        } else {
            self::assertTrue($trash->deletePermanent($this->studentIdentity, $this->organization, $item['id'])['purged']);
        }

        self::assertSame('purged', $this->db->createCommand(
            'SELECT restore_status FROM workspace.trash_items WHERE id = CAST(:id AS uuid)',
            [':id' => $item['id']],
        )->queryScalar());
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM storage.files WHERE id = CAST(:id AS uuid)',
            [':id' => $file['id']],
        )->queryScalar());
        self::assertSame(
            ['path' => 'notes.txt', 'state' => 'verified', 'sha' => $sha, 'size' => strlen($content), 'version' => null],
            $this->db->createCommand(
                'SELECT path, state, verified_sha256 AS sha, verified_size AS size, verified_version_id::text AS version
                 FROM storage.manifest_entries WHERE manifest_id = CAST(:id AS uuid)',
                [':id' => $manifest['manifestId']],
            )->queryOne(),
        );
        // A new document at the same path must not become reachable through the ticket of the purged one.
        $this->uploadDocument('notes.txt', $content);
        $this->assertError(404, fn() => $this->service->downloadWithTicket($pending['token']), 'not_found');
    }

    public function testVersionKeyCannotBeDiscardedWhileTransactionIsUnresolved(): void
    {
        $this->uploadDocument('test.txt', 'original');
        $file = $this->store->fileByPath($this->studentScope, 'test.txt');
        $version = $this->store->versionByNumber($this->studentScope, (string) $file['id'], 1);
        self::assertFalse($this->store->confirmedUnusedVersionKey($this->studentScope, $version['storageKey']));
        self::assertFalse($this->store->confirmedUnusedVersionKey($this->studentScope, $this->id()));
    }

    public function testRestoreVersionChecksQuotaAndPublishesOnceAfterSuccess(): void
    {
        $path = 'course/versions.txt';
        $this->uploadDocument($path, 'older and larger');
        $this->uploadDocument($path, 'new');
        $file = $this->store->fileByPath($this->studentScope, $path);
        $space = $this->store->space($this->studentScope);
        $before = $this->outboxCount('storage.file.changed', $file['id']);
        $restore = fn() => $this->service->write('restore_file', $this->studentScope, ['path' => $path, 'version' => 1]);
        $setQuota = fn(int $size) => $this->db->createCommand(
            'UPDATE storage.spaces SET max_bytes = :bytes WHERE id = :id',
            [':bytes' => $size, ':id' => $space['id']],
        )->execute();
        $setQuota(3);
        $this->assertError(409, $restore, 'quota_exceeded');
        self::assertCount(2, $this->store->fileVersions($this->studentScope, $path));
        self::assertSame($before, $this->outboxCount('storage.file.changed', $file['id']));
        $setQuota(strlen('older and larger'));
        self::assertSame(3, $restore()['version']);
        self::assertSame($before + 1, $this->outboxCount('storage.file.changed', $file['id']));
    }

    public function testWorkspaceOutboxFailureRollsBackStorageDeletionAndAllowsRetry(): void
    {
        $path = 'failure.txt';
        $this->uploadDocument($path, 'must remain visible');
        $file = $this->store->fileByPath($this->studentScope, $path);
        self::assertNotNull($file);
        $body = ['path' => $path, 'fileId' => $file['id']];
        $before = $this->outboxCount('storage.file.changed', $file['id']);
        $this->db->createCommand(<<<'SQL'
            CREATE FUNCTION pg_temp.fixture_workspace_outbox_failure() RETURNS trigger AS $$
            BEGIN
                IF NEW.event_type='workspace.trash.updated' THEN
                    RAISE EXCEPTION 'fixture_workspace_outbox_failure';
                END IF;
                RETURN NEW;
            END;
            $$ LANGUAGE plpgsql
            SQL)->execute();
        $this->db->createCommand(
            'CREATE TRIGGER fixture_workspace_outbox_failure BEFORE INSERT ON realtime.outbox_events
             FOR EACH ROW EXECUTE FUNCTION pg_temp.fixture_workspace_outbox_failure()',
        )->execute();

        try {
            $this->storageRequest('delete_file', 'DELETE', $body);
            self::fail('The deliberately broken outbox event did not abort the mutation.');
        } catch (\Yiisoft\Db\Exception\Exception $error) {
            self::assertStringContainsString('fixture_workspace_outbox_failure', $error->getMessage());
        }
        self::assertSame($file['id'], $this->store->fileByPath($this->studentScope, $path)['id']);
        self::assertSame($before, $this->outboxCount('storage.file.changed', $file['id']));
        $trash = $this->container->get(WorkspaceTrashService::class);
        self::assertSame([], $trash->listTrash($this->studentIdentity, $this->organization)['items']);

        $this->db->createCommand('DROP TRIGGER fixture_workspace_outbox_failure ON realtime.outbox_events')->execute();
        [$code, $result] = $this->storageRequest('delete_file', 'DELETE', $body);
        self::assertSame(200, $code);
        self::assertSame(1, $this->outboxCount('workspace.trash.updated', $result['trashItemId']));
    }

    private function uploadDocument(string $path, string $contents): void
    {
        $ticket = $this->service->write('ticket', $this->studentScope, ['path' => $path, 'purpose' => 'upload']);
        $stream = $this->stream($contents);
        try {
            $this->service->uploadWithTicket($ticket['token'], $stream, hash('sha256', $contents), actorScope: $this->studentScope);
        } finally {
            fclose($stream);
        }
    }

    private function outboxCount(string $event, string $resource): int
    {
        return (int) $this->db->createCommand(
            'SELECT count(*) FROM realtime.outbox_events WHERE event_type=:event AND aggregate_id=:resource',
            [':event' => $event, ':resource' => $resource],
        )->queryScalar();
    }

    /** @return array{int,array} */
    private function storageRequest(
        string $operation,
        string $method,
        array $body = [],
        array $query = [],
        ?string $organization = null,
        ?AuthenticatedIdentity $identity = null,
        ?string $id = null,
    ): array {
        $route = new CurrentRoute();
        $route->setRouteWithArguments(Route::get('/files'), ['operation' => $operation] + ($id !== null ? ['id' => $id] : []));
        $request = (new ServerRequest(method: $method, queryParams: $query, headers: ['X-Education-Organization' => $organization ?? $this->organization]))
            ->withParsedBody($body)
            ->withAttribute(AuthenticatedIdentity::ATTRIBUTE, $identity ?? $this->studentIdentity);
        $response = (new StorageAction())(
            $request,
            $route,
            $this->access,
            $this->service,
            $this->container->get(StorageTransferService::class),
            $this->container->get(ResponseFactory::class),
        );
        $stream = $response->getBody();
        self::assertInstanceOf(DataStream::class, $stream);
        $json = $stream->getData();
        return [$response->getStatusCode(), $json['data'] ?? $json];
    }

    public function testAgentManifestUploadAndConflictResolution(): void
    {
        $device = $this->devices->write('create_device', $this->deviceScope(), ['name' => 'Sync PC', 'number' => '5']);
        $enrollment = $this->devices->write('device_enroll', $this->deviceScope(), [], $device['id']);
        $agent = $this->devices->agentEnroll(['code' => $enrollment['code']]);
        $this->devices->agentHeartbeat($device['id'], ['state' => ['machineReady' => true]]);
        $this->devices->write('device_session', $this->deviceScope(), ['studentId' => $this->studentId], $device['id']);

        $space = $this->service->read('space', $this->studentScope, []);
        $content = 'manifest content';
        $sha = hash('sha256', $content);
        $manifest = $this->service->agentManifest($device['id'], [
            'version' => 1,
            'entries' => [['path' => 'notes.txt', 'op' => 'add', 'sha256' => $sha, 'size' => strlen($content)]],
        ]);
        self::assertCount(1, $manifest['uploads']);
        $uploaded = $this->service->uploadWithTicket($manifest['uploads'][0]['token'], $this->stream($content), $sha);
        self::assertSame(1, $uploaded['version']);
        $confirmed = $this->service->agentSync($device['id'], ['version' => 1]);
        self::assertTrue($confirmed['confirmed']);

        $manifestTwo = $this->service->agentManifest($device['id'], [
            'version' => 2,
            'entries' => [['path' => 'notes.txt', 'op' => 'update', 'sha256' => str_repeat('a', 64), 'size' => 12]],
        ]);
        self::assertCount(1, $manifestTwo['conflicts']);
        self::assertSame($sha, $manifestTwo['conflicts'][0]['serverSha256']);
        self::assertSame(1, $this->service->read('space', $this->studentScope, [])['fileCount']);
        self::assertSame($agent['credential'], $agent['credential']);
        self::assertSame($space['id'], $this->service->agentSpace($device['id'])['id']);
    }

    public function testWorkspaceLinksUseTheSameDocumentScopeAsTheTarget(): void
    {
        $search = $this->container->get(WorkspaceSearchService::class);
        $dashboard = $this->container->get(WorkspaceDashboardService::class);
        $adminPerson = $this->person('Workspace administrator');
        $this->member($adminPerson);
        $adminAccount = $this->account($adminPerson, 'Administrator', 'core.superadmin');
        $admin = new AuthenticatedIdentity($adminAccount, $adminPerson, $this->id(), ['core.superadmin'], [], 'ru-RU', 'UTC');
        $org = $this->organization;
        $student = $this->studentIdentity;
        $ticket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'upload', 'path' => 'private/evidence.txt']);
        $this->service->uploadWithTicket($ticket['token'], $this->stream('body'), hash('sha256', 'body'));
        $file = $this->store->fileByPath($this->studentScope, 'private/evidence.txt');
        self::assertNotNull($file);
        $fileId = (string) $file['id'];
        $query = ['q' => 'evidence', 'category' => 'files'];
        $found = $search->search($student, $org, $query);
        self::assertSame(1, $found['total']);
        self::assertSame('/student/documents?fileId=' . $fileId, $found['items'][0]['route']);
        self::assertSame([], $search->search($admin, $org, $query)['items']);
        self::assertSame(0, $search->search($admin, $org, $query)['total']);

        $mediaId = $this->id();
        $this->db->createCommand(
            "INSERT INTO media.assets (id, organization_id, owner_person_id, owner_account_id, kind,
                        original_name, original_mime, size_bytes, sha256, storage_key, status, created_at, updated_at)
             SELECT CASE WHEN n = 0 THEN CAST(:media AS uuid) ELSE uuidv7() END, CAST(:org AS uuid),
                    CASE WHEN n = 0 THEN CAST(:student AS uuid) ELSE CAST(:admin AS uuid) END,
                    CASE WHEN n = 0 THEN CAST(:owner AS uuid) ELSE CAST(:account AS uuid) END,
                    'image', 'portfolio.png', 'image/png', 8, repeat('5', 64), uuidv7(), 'READY',
                    now() - interval '1 day', now() - CASE WHEN n = 0 THEN interval '1 day' ELSE interval '0' END
             FROM generate_series(0, 201) n",
            [':media' => $mediaId, ':org' => $org, ':student' => $student->personId, ':admin' => $adminPerson,
                ':owner' => $student->accountId, ':account' => $adminAccount],
        )->execute();
        $found = $search->search($student, $org, ['q' => 'portfolio', 'category' => 'documents']);
        self::assertSame(1, $found['total']);
        self::assertSame(1, $found['facets']['documents']);
        self::assertSame('/drive?assetId=' . $mediaId, $found['items'][0]['route']);

        $view = $dashboard->getDashboard($student, $org);
        self::assertSame(1, $view['summary']['storageFilesCount']);
        self::assertSame(1, $view['summary']['mediaAssetsCount']);
        $routes = array_column($view['recentActivity'], 'route');
        self::assertContains('/student/documents?fileId=' . $fileId, $routes);
        self::assertContains('/drive?assetId=' . $mediaId, $routes);
        $other = $dashboard->getDashboard($admin, $org);
        self::assertSame(201, $other['summary']['mediaAssetsCount']);
        self::assertSame(0, $other['summary']['storageFilesCount']);
        self::assertStringNotContainsString('private/evidence.txt', json_encode($other, JSON_THROW_ON_ERROR));

        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='storage'")->execute();
        self::assertSame(0, $search->search($student, $org, $query)['total']);
        self::assertSame(404, $this->storageRequest('file_details', 'GET', id: $fileId)[0]);
    }

    public function testStudentCannotTouchAnotherSpace(): void
    {
        $secondPerson = $this->person('Other storage student');
        $this->member($secondPerson);
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Other group']);
        $secondStudent = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $secondPerson]);
        $secondAccount = $this->account($secondPerson, 'Other storage student', 'education.student');
        $invite = $this->education->write('invite_student', $this->educationScope(), [], $secondStudent['id']);
        $secondIdentity = new AuthenticatedIdentity($secondAccount, $secondPerson, $this->id(), ['education.student'], [], 'ru-RU', 'UTC');
        $this->education->activateInvite($secondIdentity, $secondPerson, ['code' => $invite['code']]);
        $secondScope = $this->access->studentScope($secondIdentity, $this->organization);

        $ticket = $this->service->write('ticket', $this->studentScope, ['purpose' => 'upload', 'path' => 'mine.txt']);
        $this->service->uploadWithTicket($ticket['token'], $this->stream('mine'), hash('sha256', 'mine'));
        $file = $this->store->fileByPath($this->studentScope, 'mine.txt');
        self::assertNotNull($file);
        [$status, $entry] = $this->storageRequest('file_details', 'GET', id: $file['id']);
        self::assertSame(200, $status);
        self::assertSame($file['id'], $entry['id']);
        self::assertSame('mine.txt', $entry['path']);
        self::assertArrayNotHasKey('storageKey', $entry);
        self::assertArrayNotHasKey('versionId', $entry);
        self::assertSame(404, $this->storageRequest('file_details', 'GET', identity: $secondIdentity, id: $file['id'])[0]);
        self::assertSame(404, $this->storageRequest('file_details', 'GET', id: $this->id())[0]);
        self::assertSame(422, $this->storageRequest('file_details', 'GET', id: 'invalid')[0]);
        self::assertSame(403, $this->storageRequest('file_details', 'GET', identity: $this->teacher, id: $file['id'])[0]);
        self::assertSame(403, $this->storageRequest('file_details', 'GET', organization: $this->id(), id: $file['id'])[0]);
        [$code] = $this->storageRequest('delete_file', 'DELETE', ['path' => 'mine.txt', 'fileId' => $file['id']], identity: $secondIdentity);
        self::assertSame(404, $code);
        [$code] = $this->storageRequest('delete_file', 'DELETE', ['path' => 'mine.txt', 'fileId' => $file['id']], identity: $this->teacher);
        self::assertSame(403, $code);
        $secondSpace = $this->service->read('space', $secondScope, []);
        $this->assertError(404, fn() => $this->service->agentSpace($this->id()));
        self::assertSame(0, $secondSpace['fileCount']);
        self::assertSame(1, $this->service->read('space', $this->studentScope, [])['fileCount']);
    }

    private function educationScope(): \App\Education\Application\Scope
    {
        return $this->educationAccess->scope($this->teacher, $this->organization, 'education.people.manage');
    }

    private function deviceScope(): \App\DeviceManagement\Application\Scope
    {
        return $this->container->get(\App\DeviceManagement\Application\DeviceAccess::class)->scope($this->teacher, $this->organization);
    }

    /** @return resource */
    private function stream(string $content)
    {
        $stream = fopen('php://temp', 'w+b');
        self::assertNotFalse($stream);
        fwrite($stream, $content);
        rewind($stream);
        return $stream;
    }

    private function person(string $name): string
    {
        return (string) $this->db->createCommand("INSERT INTO core.persons(given_name,family_name) VALUES(:name,'Test') RETURNING id::text", [':name' => $name])->queryScalar();
    }

    private function member(string $person): void
    {
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships(organization_id,person_id) VALUES(CAST(:org AS uuid),CAST(:person AS uuid))',
            [':org' => $this->organization, ':person' => $person],
        )->execute();
    }

    private function account(string $person, string $label, string $role): string
    {
        $account = (string) $this->db->createCommand("INSERT INTO core.accounts(person_id,account_type,status,label)
            VALUES(CAST(:person AS uuid),'human','active',:label) RETURNING id::text", [':person' => $person, ':label' => $label])->queryScalar();
        $this->db->createCommand("INSERT INTO core.account_roles(account_id,role_id)
            SELECT CAST(:account AS uuid),id FROM core.roles WHERE code=:role", [':account' => $account, ':role' => $role])->execute();
        return $account;
    }

    private function id(): string
    {
        return (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
    }

    private function assertError(int $status, callable $action, ?string $reason = null): void
    {
        try {
            $action();
            self::fail('Expected Storage request rejection.');
        } catch (StorageError $error) {
            self::assertSame($status, $error->status);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }
}
