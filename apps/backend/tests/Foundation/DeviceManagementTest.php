<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Privacy\Application\CorePrivacyContributorCoverage;
use App\Core\Privacy\Application\ErasureCaseService;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\PersonalDataContributorRegistry;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\ProcessingBlockService;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Core\Time\Application\ClockInterface;
use App\DeviceManagement\Application\DeviceAccess;
use App\DeviceManagement\Application\DeviceError;
use App\DeviceManagement\Application\DeviceService;
use App\DeviceManagement\Application\DeviceSessionPrivacy;
use App\DeviceManagement\Application\DeviceStore;
use App\DeviceManagement\Application\Scope;
use App\Education\Application\CurriculumService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationService;
use App\Education\Application\EducationStore;
use App\Education\Application\FileStore;
use App\Environment;
use App\Storage\Application\StorageService;
use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class DeviceManagementTest extends TestCase
{
    private ConnectionInterface $db;
    private ContainerInterface $container;
    private TransactionInterface $transaction;
    private DeviceAccess $access;
    private DeviceStore $store;
    private DeviceService $service;
    private EducationService $education;
    private EducationAccess $educationAccess;
    private EducationStore $educationStore;
    private AuthenticatedIdentity $teacher;
    private Scope $scope;
    private string $organization;

    protected function setUp(): void
    {
        self::assertSame('1', getenv('EDUCATION_ENABLED'), 'Run the dedicated Education suite with its module enabled.');
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->container = $container;
        $this->db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($this->db);
        $this->transaction = $this->db->beginTransaction();
        foreach (['education', 'device_management'] as $module) {
            $this->db->createCommand(
                "UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code=:code",
                [':code' => $module],
            )->execute();
        }
        $this->store = $container->get(DeviceStore::class);
        $this->access = $container->get(DeviceAccess::class);
        $this->service = $container->get(DeviceService::class);
        $this->educationAccess = $container->get(EducationAccess::class);
        $educationStore = $container->get(EducationStore::class);
        $this->educationStore = $educationStore;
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
            VALUES(:code,'Device test') RETURNING id::text", [':code' => 'device.test.' . bin2hex(random_bytes(8))])->queryScalar();
        $person = $this->person('Device teacher');
        $this->member($person);
        $account = $this->account($person, 'Device teacher', 'education.teacher');
        $this->educationStore->grantTeacher($this->organization, $account, $person);
        $this->teacher = new AuthenticatedIdentity($account, $person, $this->id(), ['education.teacher'], [], 'en-US', 'UTC');
        $this->scope = $this->access->scope($this->teacher, $this->organization);
    }

    private function approvedItem(string $person): string
    {
        return (string) $this->db->createCommand(<<<'SQL'
            WITH c AS (
                INSERT INTO core.privacy_erasure_cases (subject_person_id, reason_code, status, created_at, updated_at, created_by_account_id)
                VALUES (:person, 'test.request', 'in_progress', now(), now(), :account) RETURNING id
            )
            INSERT INTO core.privacy_erasure_items
                (case_id, resource_type, resource_id, policy_code, planned_action, status, created_at, updated_at)
            SELECT id, 'device.account', :person, 'test.approved', 'delete', 'in_progress', now(), now() FROM c RETURNING id::text
            SQL, [':person' => $person, ':account' => $this->teacher->accountId])->queryScalar();
    }

    public function testDeviceInventoryBlocksMissingPolicyAndErasureRequiresReleasedPersonalResources(): void
    {
        $person = $this->scope->personId;
        $device = $this->service->write('create_device', $this->scope, ['name' => 'Private', 'number' => '12']);
        $id = $device['id'];
        $code = $this->service->write('device_enroll', $this->scope, [], $id);
        $agent = $this->service->agentEnroll(['code' => $code['code']]);
        $this->service->agentEvent($id, ['kind' => 'boot', 'payload' => ['version' => '1.0']]);
        $coverage = $this->container->get(CorePrivacyContributorCoverage::class);
        self::assertContains('device.account:retention', $coverage->missingForSubject($person, []));
        $references = $this->container->get(\App\DeviceManagement\Infrastructure\DevicePrivacyReferences::class);
        self::assertContains($person, $references->subjects(1000, null));
        $contributors = array_values(array_filter(
            $this->container->get(PersonalDataContributorRegistry::class)->all(),
            static fn($c): bool => $c->code() === 'device_management.export',
        ));
        self::assertCount(1, $contributors);
        $export = fn() => $contributors[0]->collect(new PersonalDataExportContext(
            $person,
            $this->id(),
            $person,
            $this->teacher->accountId,
            null,
            new DateTimeImmutable(),
        ));
        $before = $export();
        self::assertSame(['device'], $before->dataCategories);
        self::assertContains('device', array_column($before->records, 'type'));
        self::assertContains('credential', array_column($before->records, 'type'));
        self::assertStringNotContainsString($agent['credential'], json_encode($before->records, JSON_THROW_ON_ERROR));
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('device.account', 'delete');
        self::assertNotNull($handler);
        $item = $this->approvedItem($person);
        $erase = fn() => $handler->execute($person, $person, 'delete', $item);
        try {
            $erase();
            self::fail('An enrolled agent must not be deleted.');
        } catch (\DomainException) {
            self::assertNull($handler->reconcile($item));
            self::assertSame($before->records, $export()->records);
        }
        $this->service->write('revoke_device', $this->scope, [], $id);
        $holds = $this->container->get(LegalHoldService::class);
        $hold = $holds->create($this->teacher, $person, 'resource', null, 'device', $id, 'test.hold');
        self::assertNull($holds->findForResources($person, 'device', [$person]));
        self::assertSame($hold, $holds->findForResources($person, 'device', [$person, $id]));
        try {
            $erase();
            self::fail('A retained device must not be deleted.');
        } catch (\DomainException) {
            self::assertNull($handler->reconcile($item));
            self::assertContains('credential', array_column($export()->records, 'type'));
        }
        $holds->release($this->teacher, $hold, 'test.release');
        self::assertNull($holds->findForResources($person, 'device', [$person, $id]));
        self::assertSame('deleted', $erase());
        self::assertSame('deleted', $erase());
        self::assertSame('deleted', $handler->reconcile($item));
        self::assertSame([], $export()->records);
        self::assertNotContains('device.account:retention', $coverage->missingForSubject($person, []));
    }

    public function testCompletedCommandAuthorshipIsRemovedWithoutDeletingAnotherOwnersDevice(): void
    {
        $device = $this->service->write('create_device', $this->scope, ['name' => 'Other', 'number' => '31']);
        $subject = $this->person('Support');
        $account = $this->account($subject, 'Support', 'core.admin');
        $id = $this->db->createCommand(
            "INSERT INTO device_management.device_commands (device_id,kind,expires_at,state,authorized_by_account_id)
             VALUES (:device,'maintenance',now(),'queued',:actor) RETURNING id::text",
            [':device' => $device['id'], ':actor' => $account],
        )->queryScalar();
        $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('device.account', 'delete');
        self::assertNotNull($handler);
        self::assertTrue($handler->owns($subject, $subject));
        $item = $this->approvedItem($subject);
        $checks = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        self::assertSame(['device.command.pending_review'], $checks->blockers($subject));
        try {
            $handler->execute($subject, $subject, 'delete', $item);
            self::fail('A live command must retain its author.');
        } catch (\DomainException) {
            self::assertTrue($handler->owns($subject, $subject));
        }
        $this->db->createCommand("UPDATE device_management.device_commands SET state = 'expired' WHERE id = :id", [':id' => $id])->execute();
        self::assertSame([], $checks->blockers($subject));
        self::assertSame('deleted', $handler->execute($subject, $subject, 'delete', $item));
        self::assertSame($device['id'], $this->db->createCommand(
            'SELECT device_id::text FROM device_management.device_commands WHERE id = :id AND authorized_by_account_id IS NULL',
            [':id' => $id],
        )->queryScalar());
        $this->db->createCommand(
            "UPDATE device_management.device_commands SET payload = jsonb_build_object('studentPersonId', CAST(:person AS text)) WHERE id = :id",
            [':person' => $subject, ':id' => $id],
        )->execute();
        self::assertTrue($handler->owns($subject, $subject));
        self::assertSame(['device.student.command'], $checks->blockers($subject));
        self::assertSame(['device.teacher.command'], $checks->blockers($this->scope->personId));
    }

    public function testEverySessionStateAndCommandHistoryProtectTheStudentLink(): void
    {
        $guard = $this->container->get(DeviceSessionPrivacy::class);
        $device = $this->service->write('create_device', $this->scope, ['name' => 'History', 'number' => '18']);
        $other = $this->id();
        foreach (['CLOSED', 'FAILED', 'RECOVERY_REQUIRED'] as $status) {
            $student = $this->id();
            $guard->assertStudentsCanBeRemoved([$student]);
            $this->db->createCommand(
                'INSERT INTO device_management.device_sessions(device_id, student_id, organization_id, owner_account_id, status)
                 VALUES (:device, :student, :org, :account, :status)',
                [':device' => $device['id'], ':student' => $student, ':org' => $this->organization,
                    ':account' => $this->teacher->accountId, ':status' => $status],
            )->execute();
            $this->assertStudentReviewRequired($guard, $student);
            $guard->assertStudentsCanBeRemoved([$other]);
        }
        $this->db->createCommand(
            "INSERT INTO device_management.device_commands(device_id, kind, state, payload, expires_at)
             VALUES (:device, 'history', 'expired', jsonb_build_object('studentId', upper(CAST(:id AS text))), now())",
            [':device' => $device['id'], ':id' => $other],
        )->execute();
        $this->assertStudentReviewRequired($guard, $other);
        $guard->assertStudentsCanBeRemoved([$this->id()]);
    }

    private function assertStudentReviewRequired(DeviceSessionPrivacy $guard, string $student): void
    {
        try {
            $guard->assertStudentsCanBeRemoved([$student]);
            self::fail('A student link was released while device references remained.');
        } catch (\DomainException $error) {
            self::assertSame('Device session history requires separate retention review.', $error->getMessage());
        }
    }

    public function testErasurePreflightSeparatesSharedHistoryWithoutModifyingTheCaseOrTheRoster(): void
    {
        $person = $this->person('Learner');
        $this->member($person);
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Shared']);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $device = $this->service->write('create_device', $this->scope, ['name' => 'Private', 'number' => '19']);
        $item = $this->approvedItem($person);
        $case = (string) $this->db->createCommand(
            'SELECT case_id::text FROM core.privacy_erasure_items WHERE id = :id',
            [':id' => $item],
        )->queryScalar();
        $cases = $this->container->get(ErasureCaseService::class);
        $checks = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        $before = $cases->get($case);
        self::assertSame([], $cases->preflight($case));
        $this->db->createCommand(<<<'SQL'
            INSERT INTO device_management.device_sessions(device_id, student_id, organization_id, owner_account_id, status)
            SELECT :device, :student, :org, :account, state FROM (VALUES ('CLOSED'), ('CLOSED'), ('FAILED'), ('SYNC_PENDING')) s(state)
            SQL, [':device' => $device['id'], ':student' => $student['id'], ':org' => $this->organization,
            ':account' => $this->teacher->accountId])->execute();
        $this->db->createCommand(
            "INSERT INTO device_management.device_commands(device_id, kind, state, payload, expires_at)
             VALUES (:device, 'history', 'expired', jsonb_build_object('studentId', upper(CAST(:id AS text))), now())",
            [':device' => $device['id'], ':id' => $student['id']],
        )->execute();
        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code IN ('education','device_management')")->execute();
        $expected = ['device.student.command', 'device.student.session_closed', 'device.student.session_failed', 'device.student.session_open'];
        self::assertSame($expected, $cases->preflight($case));
        self::assertSame($expected, $cases->preflight($case));
        self::assertSame(str_replace('.student.', '.teacher.', $expected), $checks->blockers($this->scope->personId));
        self::assertSame([], $checks->blockers($this->person('Unrelated')));
        self::assertSame($before, $cases->get($case));
        self::assertSame(4, (int) $this->db->createCommand(
            'SELECT count(*) FROM device_management.device_sessions WHERE student_id = :id',
            [':id' => $student['id']],
        )->queryScalar());
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM device_management.device_commands WHERE device_id = :id',
            [':id' => $device['id']],
        )->queryScalar());
        $this->assertStudentReviewRequired($this->container->get(DeviceSessionPrivacy::class), $student['id']);
    }

    public function testPreflightFindsTeacherRosterReferencesOnAnotherTeachersComputer(): void
    {
        $person = $this->person('Roster');
        $this->member($person);
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Roster']);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $other = $this->person('Computer owner');
        $this->member($other);
        $owner = $this->account($other, 'Owner', 'education.teacher');
        $this->db->createCommand(<<<'SQL'
            WITH device AS (
                INSERT INTO device_management.devices(organization_id, owner_account_id, owner_person_id)
                VALUES (:org, :owner, :other) RETURNING id, organization_id, owner_account_id
            )
            INSERT INTO device_management.device_sessions(device_id, student_id, organization_id, owner_account_id, status)
            SELECT id, :student, organization_id, owner_account_id, 'CLOSED' FROM device
            SQL, [':org' => $this->organization, ':owner' => $owner, ':other' => $other, ':student' => $student['id']])->execute();
        $checks = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        self::assertSame(['device.student.session_closed'], $checks->blockers($person));
        self::assertSame(['device.teacher.session_closed'], $checks->blockers($other));
        self::assertSame(['device.teacher.session_closed'], $checks->blockers($this->scope->personId));
    }

    public function testSharedSessionsRemainInBothInventoriesAndBlockPartialErasure(): void
    {
        $person = $this->person('Learner');
        $this->member($person);
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Shared']);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $device = $this->service->write('create_device', $this->scope, ['name' => 'Shared', 'number' => '17']);
        $this->db->createCommand(<<<'SQL'
            INSERT INTO device_management.device_sessions(device_id, student_id, organization_id, owner_account_id, status)
            VALUES (:device, :student, :org, :account, 'CLOSED')
            SQL, [':device' => $device['id'], ':student' => $student['id'], ':org' => $this->organization, ':account' => $this->teacher->accountId])->execute();
        $this->service->write('revoke_device', $this->scope, [], $device['id']);
        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code IN ('education','device_management')")->execute();
        $coverage = $this->container->get(CorePrivacyContributorCoverage::class);
        $handlers = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        $handler = $handlers->forAction('device.account', 'delete');
        self::assertNotNull($handler);
        foreach ([$person, $this->scope->personId] as $subject) {
            self::assertContains('device.account:retention', $coverage->missingForSubject($subject, []));
            $item = $this->approvedItem($subject);
            try {
                $handler->execute($subject, $subject, 'delete', $item);
                self::fail('A shared session requires separate retention review.');
            } catch (\DomainException) {
                self::assertNull($handler->reconcile($item));
            }
        }
        $education = $handlers->forAction('education.workspace', 'delete');
        self::assertNotNull($education);
        try {
            $education->execute($person, $person, 'delete', $this->id());
            self::fail('Student linkage must survive a blocked device erasure.');
        } catch (\DomainException) {
            self::assertTrue($handler->owns($person, $person));
        }
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM device_management.device_sessions WHERE device_id = :id',
            [':id' => $device['id']],
        )->queryScalar());
    }

    /**
     * Only the synthetic roster and equipment need to be visible to both
     * connections. Account, case and permissions fixtures stay uncommitted.
     */
    private function withSessionWriter(callable $scenario, bool $archivedRoom = false): void
    {
        $worker = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $worker->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        self::assertNotSame($this->db->createCommand('SELECT pg_backend_pid()')->queryScalar(), $db->createCommand('SELECT pg_backend_pid()')->queryScalar());
        $store = $worker->get(DeviceStore::class);
        $person = $this->person('Learner');
        $student = $this->id();
        $device = $this->id();
        $room = $archivedRoom ? $this->id() : null;
        $owner = [':org' => $this->organization, ':account' => $this->scope->accountId];
        $scope = $this->db->beginTransaction();
        try {
            $db->createCommand(
                'INSERT INTO education.students (id, person_id, organization_id, owner_account_id)
                 VALUES (:id, :person, :org, :account)',
                [...$owner, ':id' => $student, ':person' => $person],
            )->execute();
            if ($room !== null) {
                $db->createCommand(
                    "INSERT INTO device_management.classrooms(id, owner_person_id, organization_id, owner_account_id, name, archived_at)
                     VALUES (:room, :person, :org, :account, 'Archived', now())",
                    [...$owner, ':room' => $room, ':person' => $this->scope->personId],
                )->execute();
            }
            $db->createCommand(<<<'SQL'
                INSERT INTO device_management.devices (id, owner_person_id, organization_id, owner_account_id, classroom_id,
                    enrollment_state, status, last_seen_at, agent_state)
                VALUES (:id, :person, :org, :account, :room, 'confirmed', 'AVAILABLE', now(), '{"machineReady":true}')
                SQL, [...$owner, ':id' => $device, ':person' => $this->scope->personId, ':room' => $room])->execute();
            $scenario($db, $store, $device, $student, $person, $room);
        } finally {
            $scope->rollBack();
            $db->getTransaction()?->rollBack();
            foreach (['device_commands', 'device_sessions'] as $table) {
                $db->createCommand("DELETE FROM device_management.$table WHERE device_id = :id", [':id' => $device])->execute();
            }
            $db->createCommand('DELETE FROM device_management.devices WHERE id = :id', [':id' => $device])->execute();
            if ($room !== null) {
                $db->createCommand('DELETE FROM device_management.classrooms WHERE id = :id', [':id' => $room])->execute();
            }
            $db->createCommand('DELETE FROM education.students WHERE id = :id', [':id' => $student])->execute();
        }
    }

    private function assertWaitingOnOtherTransaction(ConnectionInterface $db, callable $operation): void
    {
        $attempt = $db->beginTransaction();
        try {
            $db->createCommand("SET LOCAL lock_timeout = '250ms'")->execute();
            $operation();
            self::fail('Concurrent write crossed the uncommitted erasure/session boundary.');
        } catch (\Yiisoft\Db\Exception\Exception $error) {
            self::assertStringContainsString('55P03', $error->getMessage());
        } finally {
            $attempt->rollBack();
        }
    }

    public function testErasingAStudentPreventsAStaleSessionAndItsCommand(): void
    {
        $this->withSessionWriter(function (ConnectionInterface $db, DeviceStore $store, string $device, string $student, string $person): void {
            $details = ['personId' => $person, 'name' => 'Learner'];
            $erase = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('education.workspace', 'delete');
            self::assertNotNull($erase);
            $item = $this->id();
            self::assertSame('deleted', $erase->execute($person, $person, 'delete', $item));
            $this->assertWaitingOnOtherTransaction($db, fn() => $store->startSession($this->scope, $device, $student, $details));
            self::assertSame('deleted', $erase->execute($person, $person, 'delete', $item));
            $this->assertError(404, fn() => $this->store->startSession($this->scope, $device, $student, $details), 'not_found');
            self::assertNull($this->store->activeSession($device));
            self::assertSame([], $this->store->commands($this->scope, $device));
        });
    }

    public function testSessionRevalidatesTheStudentOwnerAndSubjectInsideTheWrite(): void
    {
        $this->withSessionWriter(function (ConnectionInterface $db, DeviceStore $store, string $device, string $student, string $person): void {
            $start = fn(string $id) => $store->startSession($this->scope, $device, $student, ['personId' => $id, 'name' => 'Learner']);
            $this->assertError(404, fn() => $start($this->id()), 'not_found');
            $db->createCommand('UPDATE education.students SET owner_account_id=uuidv7() WHERE id=:id', [':id' => $student])->execute();
            $this->assertError(404, fn() => $start($person), 'not_found');
            $db->createCommand(
                'UPDATE education.students SET owner_account_id=:owner, organization_id=uuidv7() WHERE id=:id',
                [':id' => $student, ':owner' => $this->scope->accountId],
            )->execute();
            $this->assertError(404, fn() => $start($person), 'not_found');
            self::assertNull($store->activeSession($device));
            self::assertSame([], $store->commands($this->scope, $device));
        });
    }

    public function testAssignedGroupTeacherCanStartASessionOnlyWhileAuthorized(): void
    {
        $person = $this->person('Learner');
        $this->member($person);
        $owner = $this->educationScope();
        $group = $this->education->write('create_group', $owner, ['name' => 'Joint teaching']);
        $student = $this->education->write('enroll_student', $owner, ['groupId' => $group['id'], 'personId' => $person])['id'];
        $colleague = $this->person('Colleague');
        $this->member($colleague);
        $account = $this->account($colleague, 'Colleague', 'education.teacher');
        $this->educationStore->grantTeacher($this->organization, $account, $colleague);
        $scope = $this->access->scope(
            new AuthenticatedIdentity($account, $colleague, $this->id(), ['education.teacher'], [], 'en-US', 'UTC'),
            $this->organization,
        );
        $curriculum = $this->container->get(CurriculumService::class);
        $curriculum->write('set_group_teachers', $owner, ['accountIds' => [$account]], $group['id']);
        $device = $this->service->write('create_device', $scope, ['number' => '11'])['id'];
        $enrollment = $this->service->write('device_enroll', $scope, [], $device);
        $this->service->agentEnroll(['code' => $enrollment['code']]);
        $this->service->agentHeartbeat($device, ['state' => ['machineReady' => true]]);
        $visible = $this->access->visibleStudents($scope, [$student]);
        self::assertSame($person, $visible[$student]['personId']);
        $step = $this->db->beginTransaction();
        try {
            $session = $this->service->write('device_session', $scope, ['studentId' => $student], $device);
            self::assertSame($person, $session['studentPersonId']);
            $checks = $this->container->get(PersonalDataErasureHandlerRegistry::class);
            foreach ([$owner->personId, $colleague] as $teacher) {
                self::assertContains('device.teacher.session_open', $checks->blockers($teacher));
            }
        } finally {
            $step->rollBack();
        }
        $curriculum->write('set_group_teachers', $owner, ['accountIds' => [$owner->accountId]], $group['id']);
        $this->assertError(404, fn() => $this->store->startSession($scope, $device, $student, $visible[$student]), 'not_found');
        self::assertSame([], $this->store->commands($scope, $device));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['group_teachers'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['group_students'])]
    public function testSessionCannotCrossRevocationOfAnAssignedTeachersRosterLink(string $link): void
    {
        $this->withSessionWriter(function (ConnectionInterface $db, DeviceStore $store, string $device, string $student, string $person) use ($link): void {
            $colleague = $this->person('Assigned teacher');
            $this->member($colleague);
            $actor = $this->account($colleague, 'Assigned teacher', 'education.teacher');
            $scope = new Scope($this->organization, $actor, $colleague, 'en-US', 'UTC');
            $group = $this->id();
            $this->db->createCommand(
                'UPDATE device_management.devices SET owner_account_id=:actor, owner_person_id=:person WHERE id=:device',
                [':actor' => $actor, ':person' => $colleague, ':device' => $device],
            )->execute();
            $start = fn() => $this->store->startSession($scope, $device, $student, ['personId' => $person, 'name' => 'Learner']);
            try {
                $db->createCommand(
                    'INSERT INTO education.teachers(organization_id,account_id,person_id) VALUES (:org,:actor,:person)',
                    [':org' => $this->organization, ':actor' => $actor, ':person' => $colleague],
                )->execute();
                $db->createCommand(
                    "INSERT INTO education.groups(id,organization_id,owner_account_id,owner_person_id,name)
                     VALUES (:id,:org,:owner,:person,'Shared roster')",
                    [':id' => $group, ':org' => $this->organization, ':owner' => $this->scope->accountId, ':person' => $this->scope->personId],
                )->execute();
                $db->createCommand(
                    'INSERT INTO education.group_students(group_id,student_id,organization_id,owner_account_id)
                     SELECT :group,id,organization_id,owner_account_id FROM education.students WHERE id=:student',
                    [':group' => $group, ':student' => $student],
                )->execute();
                $db->createCommand(
                    'INSERT INTO education.group_teachers(group_id,organization_id,account_id,assigned_by_account_id)
                     SELECT id,organization_id,:actor,owner_account_id FROM education.groups WHERE id=:group',
                    [':group' => $group, ':actor' => $actor],
                )->execute();
                $revocation = $db->beginTransaction();
                self::assertSame(1, $db->createCommand("DELETE FROM education.$link WHERE group_id=:id", [':id' => $group])->execute());
                $this->assertWaitingOnOtherTransaction($this->db, $start);
                $revocation->commit();
                $this->assertError(404, $start, 'not_found');
                self::assertNull($this->store->activeSession($device));
                self::assertSame([], $this->store->commands($scope, $device));
            } finally {
                $db->getTransaction()?->rollBack();
                $db->createCommand('DELETE FROM education.group_teachers WHERE group_id=:id', [':id' => $group])->execute();
                $db->createCommand('DELETE FROM education.group_students WHERE group_id=:id', [':id' => $group])->execute();
                $db->createCommand('DELETE FROM education.groups WHERE id=:id', [':id' => $group])->execute();
                $db->createCommand('DELETE FROM education.teachers WHERE account_id=:actor', [':actor' => $actor])->execute();
            }
        });
    }

    public static function classroomChanges(): iterable
    {
        yield 'unchanged archived room' => [false, 'classroom_archived'];
        yield 'computer moved during wait' => [true, 'state_version_conflict'];
    }

    #[DataProvider('classroomChanges')]
    public function testTeacherErasureAndSessionStartLockTheClassroomBeforeTheComputer(bool $move, string $expected): void
    {
        $this->withSessionWriter(function (ConnectionInterface $db, DeviceStore $store, string $device, string $student, string $person, string $room) use ($move, $expected): void {
            $teacher = $this->scope->personId;
            $handler = $this->container->get(PersonalDataErasureHandlerRegistry::class)->forAction('device.account', 'delete');
            self::assertNotNull($handler);
            $item = $this->approvedItem($teacher);
            $locking = $this->db->beginTransaction();
            $worker = null;
            try {
                // Pause erasure after its first resource lock. The session writer
                // must not already hold the computer while waiting on this room.
                $this->db->createCommand(
                    'SELECT id FROM device_management.classrooms WHERE id=:room FOR UPDATE',
                    [':room' => $room],
                )->queryScalar();
                $worker = proc_open([
                    PHP_BINARY, dirname(__DIR__) . '/Support/device-session-race-worker.php',
                    $this->organization, $this->scope->accountId, $teacher, $device, $student, $person,
                ], [1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
                self::assertIsResource($worker);
                $read = [$pipes[1]];
                $write = $except = null;
                self::assertSame(1, stream_select($read, $write, $except, 10));
                $pid = (int) fgets($pipes[1]);
                self::assertGreaterThan(0, $pid);
                $deadline = microtime(true) + 10;
                do {
                    $waiting = $this->db->createCommand(
                        'SELECT pg_backend_pid() = ANY(pg_blocking_pids(:pid))',
                        [':pid' => $pid],
                    )->queryScalar();
                    if ($waiting) {
                        break;
                    }
                    usleep(10000);
                } while (microtime(true) < $deadline);
                self::assertTrue($waiting, 'The session writer never waited for the classroom.');
                try {
                    $handler->execute($teacher, $teacher, 'delete', $item);
                    self::fail('An in-use device must still require review.');
                } catch (\DomainException $error) {
                    self::assertSame('An assigned device requires ownership review.', $error->getMessage());
                }
                if ($move) {
                    $store->updateDevice($this->scope, $device, null, 'Moved', '27');
                }
                $locking->rollBack();
                $outcome = stream_get_contents($pipes[1]);
                $errors = stream_get_contents($pipes[2]);
                self::assertSame(0, proc_close($worker), (string) $errors);
                self::assertSame($expected, $outcome);
                self::assertNull($handler->reconcile($item));
                self::assertNull($store->activeSession($device));
            } finally {
                if ($locking->isActive()) {
                    $locking->rollBack();
                }
                if (is_resource($worker)) {
                    proc_terminate($worker);
                    proc_close($worker);
                }
            }
        }, archivedRoom: true);
    }

    public static function sessionDependencies(): iterable
    {
        yield 'student roster link' => ['education.workspace', false];
        yield 'teacher roster' => ['education.workspace', true];
        yield 'student with prior command' => ['device.account', false];
        yield 'teacher device' => ['device.account', true];
    }

    #[DataProvider('sessionDependencies')]
    public function testErasureWaitsForSessionAndCommandAndRechecksOnRetry(string $resource, bool $teacher): void
    {
        $this->withSessionWriter(function (ConnectionInterface $db, DeviceStore $store, string $device, string $student, string $person) use ($resource, $teacher): void {
            $subject = $teacher ? $this->scope->personId : $person;
            if ($resource === 'device.account' && !$teacher) {
                $account = $this->account($person, 'Prior operator', 'core.admin');
                $other = $this->service->write('create_device', $this->scope, ['number' => '23']);
                $this->db->createCommand(
                    "INSERT INTO device_management.device_commands (device_id,kind,expires_at,state,authorized_by_account_id)
                     VALUES (:device,'maintenance',now(),'expired',:actor)",
                    [':device' => $other['id'], ':actor' => $account],
                )->execute();
            }
            $registry = $this->container->get(PersonalDataErasureHandlerRegistry::class);
            $handler = $registry->forAction($resource, 'delete');
            self::assertNotNull($handler);
            $item = $resource === 'device.account' ? $this->approvedItem($subject) : $this->id();
            $erase = fn() => $handler->execute($subject, $subject, 'delete', $item);
            $writing = $db->beginTransaction();
            $session = $store->startSession($this->scope, $device, $student, ['personId' => $person, 'name' => 'Learner']);
            self::assertSame([], $registry->blockers($subject));
            $this->assertWaitingOnOtherTransaction($this->db, $erase);
            $writing->commit();
            $role = $teacher ? 'teacher' : 'student';
            $expected = ["device.$role.command", "device.$role.session_open"];
            if ($teacher) {
                array_unshift($expected, 'device.command.pending_review');
            }
            self::assertSame($expected, $registry->blockers($subject));
            try {
                $erase();
                self::fail('Shared session history must remain blocked.');
            } catch (\DomainException) {
                self::assertNull($handler->reconcile($item));
            }
            self::assertSame($session['id'], $this->store->activeSession($device)['id']);
            self::assertCount(1, $this->store->commands($this->scope, $device));
            self::assertSame($person, $this->educationStore->student($this->educationScope(), $student)['personId']);
        });
    }

    public function testUnlicensedInstallationRejectsGrowth(): void
    {
        $this->db->createCommand("INSERT INTO platform_runtime.installations
            (deployment_mode, environment, application_version, release_id, release_channel)
            VALUES ('on_prem', 'test', '1.0', 'test', 'stable')")->execute();
        $this->expectException(\App\PlatformRuntime\PlanLimitExceeded::class);
        $this->store->createDevice($this->scope, null, 'Unlicensed', '12');
    }

    protected function tearDown(): void
    {
        $this->transaction->rollBack();
    }

    public function testClassroomAndComputerFiltersPreserveZeroAndRejectInvalidIds(): void
    {
        $room = $this->service->write('create_classroom', $this->scope, ['name' => 'Зал 0']);
        $this->service->write('create_classroom', $this->scope, ['name' => 'Зал 1']);
        $device = $this->service->write('create_device', $this->scope, ['number' => '10', 'classroomId' => $room['id']]);
        $this->service->write('create_device', $this->scope, ['number' => '11']);

        foreach (['%', '_', '!'] as $literal) {
            foreach (['classrooms', 'devices'] as $collection) {
                self::assertSame([], $this->service->read($collection, $this->scope, ['search' => $literal])['items']);
            }
        }
        self::assertSame([$room['id']], array_column($this->service->read('classrooms', $this->scope, ['search' => '0'])['items'], 'id'));
        self::assertSame([$device['id']], array_column($this->service->read('devices', $this->scope, ['search' => '0'])['items'], 'id'));
        self::assertSame([$device['id']], array_column($this->service->read('devices', $this->scope, ['classroomId' => $room['id']])['items'], 'id'));
        self::assertSame([$device['id']], array_column($this->service->read('devices', $this->scope, ['classroomId' => strtoupper($room['id'])])['items'], 'id'));
        self::assertSame([], $this->service->read('devices', $this->scope, ['classroomId' => 'ABCDEF01-1111-0000-CCCC-1234567890AB'])['items']);
        $this->assertError(422, fn() => $this->service->read('devices', $this->scope, ['classroomId' => $room['id'] . "\n\n"]));
        $this->assertError(422, fn() => $this->service->read('devices', $this->scope, ['classroomId' => '0']));
        $this->assertError(422, fn() => $this->service->write('update_device', $this->scope, [
            'number' => '10', 'classroomId' => '0',
        ], $device['id']));
        self::assertSame($room['id'], $this->service->read('device', $this->scope, [], $device['id'])['classroomId']);
    }

    public function testDeviceNamesAndSearchUseCharacterLimits(): void
    {
        $name = str_repeat('Я', 160);
        $room = $this->service->write('create_classroom', $this->scope, ['name' => $name]);
        $device = $this->service->write('create_device', $this->scope, [
            'name' => $name, 'number' => str_repeat('Б', 40), 'classroomId' => $room['id'],
        ]);
        foreach (['classrooms' => $room, 'devices' => $device] as $operation => $item) {
            $page = $this->service->read($operation, $this->scope, ['search' => str_repeat('Я', 80)]);
            self::assertSame([$item['id']], array_column($page['items'], 'id'));
            $this->assertError(422, fn() => $this->service->read($operation, $this->scope, ['search' => str_repeat('Я', 81)]));
        }
        $this->assertError(422, fn() => $this->service->write('create_classroom', $this->scope, ['name' => $name . 'Я']));
        $this->assertError(422, fn() => $this->service->write('create_device', $this->scope, ['number' => str_repeat('Б', 41)]));
    }

    public function testDeviceEnrollmentIsSingleUseAndYieldsAgentCredential(): void
    {
        $classroom = $this->service->write('create_classroom', $this->scope, ['name' => 'Room 1']);
        $device = $this->service->write('create_device', $this->scope, ['classroomId' => $classroom['id'], 'name' => 'PC 2', 'number' => '2']);
        self::assertSame('pending', $device['enrollmentState']);
        $enrollment = $this->service->write('device_enroll', $this->scope, [], $device['id']);
        self::assertNotEmpty($enrollment['code']);

        $agent = $this->service->agentEnroll(['code' => $enrollment['code']]);
        self::assertSame($device['id'], $agent['deviceId']);
        self::assertNotEmpty($agent['credential']);
        $this->assertError(409, fn() => $this->service->agentEnroll(['code' => $enrollment['code']]), 'enrollment_invalid');
        $this->assertError(404, fn() => $this->service->agentEnroll(['code' => str_repeat('0', 24)]));

        $detail = $this->service->read('device', $this->scope, [], $device['id']);
        self::assertArrayHasKey('activeSession', $detail);
        self::assertNull($detail['activeSession']);
        self::assertSame('confirmed', $detail['enrollmentState']);
        self::assertSame('OFFLINE', $detail['status']);
        self::assertFalse($detail['online']);
        self::assertNotContains('assign', $detail['availableActions']);
        self::assertSame($classroom['name'], $detail['classroomName']);
        self::assertSame('Room 1', $this->service->read('classrooms', $this->scope, [])['items'][0]['name']);

        $this->service->agentHeartbeat($device['id'], ['state' => ['cpu' => 12]]);
        $this->service->agentEvent($device['id'], ['kind' => 'boot', 'payload' => ['version' => '1.0']]);
        $detail = $this->service->read('device', $this->scope, [], $device['id']);
        self::assertNotNull($detail['lastSeenAt']);
        self::assertCount(1, $this->service->read('device_events', $this->scope, [], $device['id'])['items']);
    }

    public function testHeartbeatAdvancesLivenessWithoutDuplicatingSnapshotsOrLiveEvents(): void
    {
        $device = $this->service->write('create_device', $this->scope, ['name' => 'Lab', 'number' => '12']);
        $id = $device['id'];
        $enrollment = $this->service->write('device_enroll', $this->scope, [], $id);
        $this->service->agentEnroll(['code' => $enrollment['code']]);
        $realtime = $this->container->get(\App\Realtime\Application\RealtimeService::class);
        $cursor = $realtime->latestSeq($this->organization);
        $updates = fn() => array_values(array_filter($realtime->sinceSeq(
            $this->scope->accountId,
            $this->scope->personId,
            $this->organization,
            'user:' . $this->scope->personId,
            $cursor,
        ), static fn(array $row): bool => $row['eventType'] === 'classroom.device.updated'));
        $snapshots = fn() => (int) $this->db->createCommand(
            'SELECT count(*) FROM device_management.device_heartbeats WHERE device_id=CAST(:id AS uuid)',
            [':id' => $id],
        )->queryScalar();
        $state = ['machineReady' => true, 'hasUnfinishedDocuments' => false];
        $this->service->agentHeartbeat($id, ['state' => $state]);
        self::assertSame('AVAILABLE', $this->store->device($this->scope, $id)['status']);
        $first = $this->store->device($this->scope, $id)['lastSeenAt'];
        $this->service->agentHeartbeat($id, ['state' => array_reverse($state, true)]);
        self::assertGreaterThan($first, $this->store->device($this->scope, $id)['lastSeenAt']);
        self::assertSame(1, $snapshots());
        self::assertSame([['deviceId' => $id]], array_column($updates(), 'payload'));

        $this->db->createCommand(
            "UPDATE device_management.devices SET last_seen_at=now()-interval '91 seconds' WHERE id=CAST(:id AS uuid)",
            [':id' => $id],
        )->execute();
        self::assertSame('OFFLINE', $this->store->device($this->scope, $id)['status']);
        $this->service->agentHeartbeat($id, ['state' => $state]);
        self::assertSame(2, $snapshots());
        self::assertSame('AVAILABLE', $this->store->device($this->scope, $id)['status']);
        $this->service->agentHeartbeat($id, ['state' => ['machineReady' => false, 'hasUnfinishedDocuments' => true]]);
        self::assertSame('OFFLINE', $this->store->device($this->scope, $id)['status']);
        self::assertSame(3, $snapshots());
        self::assertCount(3, $updates());

        $this->service->write('revoke_device', $this->scope, [], $id);
        self::assertCount(4, $updates());
        $this->assertError(409, fn() => $this->service->agentHeartbeat($id, ['state' => $state]), 'device_revoked');
        self::assertSame(3, $snapshots());
        self::assertCount(4, $updates());
    }

    public function testSessionLifecycleTransitionsAndSingleActiveSessionInvariant(): void
    {
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Device group']);
        $person = $this->person('Device student');
        $this->member($person);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $secondPerson = $this->person('Second student');
        $this->member($secondPerson);
        $secondStudent = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $secondPerson]);

        $device = $this->service->write('create_device', $this->scope, ['name' => 'PC 1', 'number' => '1']);
        $enrollment = $this->service->write('device_enroll', $this->scope, [], $device['id']);
        $agent = $this->service->agentEnroll(['code' => $enrollment['code']]);

        $this->assertError(409, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']), 'device_not_ready');
        $this->service->agentHeartbeat($device['id'], ['state' => ['machineReady' => true]]);

        $blocks = $this->container->get(ProcessingBlockService::class);
        $restriction = $blocks->createBlock($this->teacher, $person, 'resource', null, 'device.account', $person, 'test.restriction');
        $this->assertError(403, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']), 'access_denied');
        self::assertSame([], $this->service->agentCommands($device['id'])['items']);
        self::assertTrue($blocks->releaseBlock($this->teacher, $restriction, 'test.release'));
        $session = $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']);
        self::assertSame('AUTHORIZED', $session['status']);
        self::assertSame($person, $session['studentPersonId']);
        self::assertSame('Device student Test', $session['studentName']);
        self::assertSame($session['studentName'], $this->service->read('device', $this->scope, [], $device['id'])['sessions'][0]['studentName']);
        $this->assertError(409, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $secondStudent['id']], $device['id']), 'device_busy');

        $commandPayload = $this->db->createCommand(
            "SELECT payload::text FROM device_management.device_commands WHERE device_id=CAST(:id AS uuid) AND kind='start_session'",
            [':id' => $device['id']],
        )->queryScalar();
        $required = ['sessionId' => $session['id'], 'studentId' => $student['id']];
        self::assertEquals($required, json_decode((string) $commandPayload, true, flags: JSON_THROW_ON_ERROR));
        self::assertSame(1, $this->db->createCommand(
            "UPDATE device_management.device_commands
             SET payload=payload||jsonb_build_object('personId',CAST(:person AS text))
             WHERE device_id=CAST(:id AS uuid) AND kind='start_session'",
            [':person' => $person, ':id' => $device['id']],
        )->execute());
        $commands = $this->service->agentCommands($device['id']);
        self::assertCount(1, $commands['items']);
        self::assertSame('start_session', $commands['items'][0]['kind']);
        self::assertSame($session['id'], $commands['items'][0]['payload']['sessionId']);
        self::assertSame($student['id'], $commands['items'][0]['payload']['studentId']);
        self::assertEquals($required, $commands['items'][0]['payload']);
        $commandId = $commands['items'][0]['id'];
        self::assertSame([], $this->service->agentCommands($device['id'])['items']);
        $this->service->agentAcknowledge($device['id'], $commandId, []);
        self::assertTrue($this->service->agentAcknowledge($device['id'], $commandId, [])['acknowledged']);

        $this->reportActive($device['id'], $session['id']);
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM realtime.outbox_events
             WHERE organization_id=CAST(:org AS uuid) AND event_type='classroom.session.updated'
             AND channel=:channel AND payload->>'sessionId'=:session AND payload->>'status'='ACTIVE'",
            [':org' => $this->organization, ':channel' => 'user:' . $this->scope->personId, ':session' => $session['id']],
        )->queryScalar());
        $realtime = $this->container->get(\App\Realtime\Application\RealtimeService::class);
        $history = fn() => array_column($realtime->sinceSeq(
            $this->scope->accountId,
            $this->scope->personId,
            $this->organization,
            'user:' . $this->scope->personId,
            0,
        ), 'eventType');
        self::assertContains('classroom.session.updated', $history());
        self::assertSame([$session['id']], $this->access->visibleResourceIds(
            $this->teacher,
            $this->organization,
            'classroom.session',
            [$session['id'], $device['id']],
        ));
        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='device_management'")->execute();
        self::assertNotContains('classroom.session.updated', $history());
        $this->db->createCommand("UPDATE core.modules SET enabled=true, disabled_at=NULL WHERE code='device_management'")->execute();
        self::assertContains('classroom.session.updated', $history());
        $this->assertError(409, fn() => $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'CLEANUP']), 'invalid_transition');
        $this->assertError(422, fn() => $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'NONSENSE']));

        foreach (['device.account' => $person, 'classroom.session' => $session['id']] as $type => $resource) {
            $restriction = $blocks->createBlock($this->teacher, $person, 'resource', null, $type, $resource, 'test.restriction');
            self::assertSame([], $this->service->read('device_sessions', $this->scope, [], $device['id'])['items']);
            self::assertSame([], $this->access->visibleResourceIds($this->teacher, $this->organization, 'classroom.session', [$session['id']]));
            self::assertNotContains('classroom.session.updated', $history());
            self::assertTrue($blocks->releaseBlock($this->teacher, $restriction, 'test.release'));
            self::assertContains('classroom.session.updated', $history());
        }
        $block = $blocks->createBlock($this->teacher, $person, 'resource', null, 'education.student', $student['id'], 'test.restriction');
        self::assertNotContains('classroom.session.updated', $history());
        $detail = $this->service->read('device', $this->scope, [], $device['id']);
        self::assertSame([], $detail['sessions']);
        self::assertSame('ACTIVE', $detail['activeSession']['status']);
        self::assertSame(['end_session'], $detail['availableActions']);
        self::assertTrue($this->service->write('device_session_end', $this->scope, ['sessionId' => $detail['activeSession']['id']], $device['id'])['ending']);
        self::assertTrue($blocks->releaseBlock($this->teacher, $block, 'test.release'));
        $commands = $this->service->agentCommands($device['id']);
        self::assertSame('end_session', $commands['items'][0]['kind']);
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'ENDING']);
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'SYNCING_OUT', 'evidence' => ['sessionEnded' => true]]);
        $this->confirmStorageAndClose($device['id'], $session['id']);
        $next = $this->service->write('device_session', $this->scope, ['studentId' => $secondStudent['id']], $device['id']);
        self::assertSame('AUTHORIZED', $next['status']);
        self::assertNotSame($session['id'], $next['id']);
        self::assertCount(2, $this->service->read('device', $this->scope, [], $device['id'])['sessions']);
    }

    public function testSessionHistoryFiltersBeforePagingAndKeepsOnlyOperationalDataAfterMembershipEnds(): void
    {
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'History']);
        $person = $this->person('Private student');
        $other = $this->person('Visible student');
        $this->member($person);
        $this->member($other);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $visible = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $other]);
        $id = $this->service->write('create_device', $this->scope, ['name' => 'History PC', 'number' => '4'])['id'];
        $enrollment = $this->service->write('device_enroll', $this->scope, [], $id);
        $this->service->agentEnroll(['code' => $enrollment['code']]);
        $this->service->agentHeartbeat($id, ['state' => ['machineReady' => true, 'version' => 'platform-agent/1.1']]);
        $session = $this->service->write('device_session', $this->scope, ['studentId' => strtoupper($student['id'])], $id);
        $this->db->createCommand(
            "UPDATE core.persons SET personal_name_pending=true, given_name='', family_name='' WHERE id=CAST(:id AS uuid)",
            [':id' => $person],
        )->execute();
        self::assertSame('', $this->service->read('device_sessions', $this->scope, [], $id)['items'][0]['studentName']);
        $this->db->createCommand(
            "UPDATE core.persons SET display_name='Private alias' WHERE id=CAST(:id AS uuid)",
            [':id' => $person],
        )->execute();
        self::assertSame('Private alias', $this->service->read('device', $this->scope, [], $id)['sessions'][0]['studentName']);

        $this->db->createCommand(<<<'SQL'
            INSERT INTO device_management.device_sessions
                (device_id, student_id, organization_id, owner_account_id, status, desired_status, created_at, started_at, ended_at)
            SELECT CAST(:device AS uuid), CAST(:student AS uuid), CAST(:org AS uuid), CAST(:actor AS uuid),
                'CLOSED', 'CLOSED', now()-i*interval '1 day', now()-i*interval '1 day', now()-i*interval '1 day'+interval '1 hour'
            FROM generate_series(1,50) i
            SQL, [':device' => $id, ':student' => $visible['id'], ':org' => $this->organization, ':actor' => $this->scope->accountId])->execute();
        self::assertSame(50, $this->service->read('device_sessions', $this->scope, [], $id)['nextOffset']);
        $blocks = $this->container->get(ProcessingBlockService::class);
        $wrong = $blocks->createBlock($this->teacher, $other, 'resource', null, 'classroom.session', $session['id'], 'test.restriction');
        self::assertSame(50, $this->service->read('device_sessions', $this->scope, [], $id)['nextOffset']);
        self::assertTrue($blocks->releaseBlock($this->teacher, $wrong, 'test.release'));
        $restriction = $blocks->createBlock($this->teacher, $person, 'resource', null, 'classroom.session', $session['id'], 'test.restriction');
        $restricted = $this->service->read('device_sessions', $this->scope, [], $id);
        self::assertCount(50, $restricted['items']);
        self::assertNull($restricted['nextOffset']);
        self::assertNotContains($session['id'], array_column($restricted['items'], 'id'));
        self::assertTrue($blocks->releaseBlock($this->teacher, $restriction, 'test.release'));
        $membership = $this->container->get(OrganizationRepository::class)->leave($this->organization, $person);
        self::assertNotNull($membership);
        $technicalLinks = fn(): array => $this->access->visibleResourceIds(
            $this->teacher,
            $this->organization,
            'classroom.session',
            [$session['id'], $id],
        );
        self::assertSame([$session['id']], $technicalLinks());
        foreach ([
            'education.person' => $person,
            'education.student' => $student['id'],
            'device.account' => $person,
            'classroom.session' => $session['id'],
        ] as $type => $resource) {
            $block = $blocks->createBlock($this->teacher, $person, 'resource', null, $type, $resource, 'test.restriction');
            self::assertSame([], $technicalLinks(), $type);
            self::assertTrue($blocks->releaseBlock($this->teacher, $block, 'test.release'));
            self::assertSame([$session['id']], $technicalLinks(), $type);
        }
        $this->service->agentEvent($id, ['kind' => 'agent_error', 'payload' => [
            'message' => 'Private alias', 'personId' => $person, 'nested' => ['studentId' => $student['id']],
        ]]);
        $this->service->agentHeartbeat($id, ['state' => [
            'version' => 'platform-agent/1.1', 'sessionId' => $session['id'],
            'progress' => ['stage' => 'sync_out', 'completed' => 3, 'total' => 7, 'file' => 'Private alias'],
        ]]);
        $detail = $this->service->read('device', $this->scope, [], $id);
        $page = $this->service->read('device_sessions', $this->scope, [], $id);
        self::assertCount(50, $page['items']);
        self::assertNull($page['nextOffset']);
        self::assertSame([], $this->service->read('device_sessions', $this->scope, ['offset' => 50], $id)['items']);
        self::assertSame($page['items'], $detail['sessions']);
        self::assertSame(['Visible student Test'], array_unique(array_column($page['items'], 'studentName')));
        self::assertSame('RESERVED', $detail['status']);
        self::assertSame(['id' => $session['id'], 'status' => 'AUTHORIZED', 'desiredStatus' => 'AUTHORIZED'], $detail['activeSession']);
        self::assertSame(['cancel_assignment'], $detail['availableActions']);
        self::assertNull($detail['progress']);
        self::assertSame('platform-agent/1.1', $detail['agentVersion']);
        self::assertSame('agent_error', $detail['lastError']['code']);
        $commands = $this->service->read('device_commands', $this->scope, [], $id);
        self::assertSame(['sessionId' => $session['id']], $commands['items'][0]['payload']);
        $events = $this->service->read('device_events', $this->scope, [], $id);
        foreach ([$person, $student['id'], 'Private alias'] as $private) {
            self::assertStringNotContainsString($private, json_encode([$detail, $page, $commands, $events], JSON_THROW_ON_ERROR));
        }
        self::assertTrue($this->service->write('cancel_assignment', $this->scope, [
            'sessionId' => $detail['activeSession']['id'], 'stateVersion' => $detail['stateVersion'],
        ], $id)['cancelled']);
        self::assertNull($this->service->read('device', $this->scope, [], $id)['activeSession']);
        $this->assertError(403, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $id), 'access_denied');
    }

    public function testSyncPendingBlocksNextSessionAndRevokedDeviceStops(): void
    {
        $group = $this->education->write('create_group', $this->educationScope(), ['name' => 'Block group']);
        $person = $this->person('Block student');
        $this->member($person);
        $student = $this->education->write('enroll_student', $this->educationScope(), ['groupId' => $group['id'], 'personId' => $person]);
        $device = $this->service->write('create_device', $this->scope, ['name' => 'PC 3', 'number' => '3']);
        $enrollment = $this->service->write('device_enroll', $this->scope, [], $device['id']);
        $agent = $this->service->agentEnroll(['code' => $enrollment['code']]);
        $this->service->agentHeartbeat($device['id'], ['state' => ['machineReady' => true]]);

        $session = $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']);
        $this->reportActive($device['id'], $session['id']);
        $this->service->write('device_session_end', $this->scope, ['sessionId' => $session['id']], $device['id']);
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'ENDING']);
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'SYNCING_OUT', 'evidence' => ['sessionEnded' => true]]);
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'SYNC_PENDING']);
        $this->assertError(409, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']), 'sync_pending');
        $blocks = $this->container->get(ProcessingBlockService::class);
        $block = $blocks->createBlock($this->teacher, $person, 'subject', null, null, null, 'test.restriction');
        self::assertTrue($blocks->isBlocked($person));
        $detail = $this->service->read('device', $this->scope, [], $device['id']);
        self::assertSame([], $detail['sessions']);
        self::assertSame('SYNC_PENDING', $detail['activeSession']['status']);
        self::assertSame(['retry_recovery'], $detail['availableActions']);
        self::assertTrue($this->service->write('retry_recovery', $this->scope, ['stateVersion' => $detail['stateVersion']], $device['id'])['retrying']);
        self::assertTrue($blocks->releaseBlock($this->teacher, $block, 'test.release'));
        self::assertFalse($blocks->isBlocked($person));
        $this->service->agentSessionState($device['id'], $session['id'], ['status' => 'SYNCING_OUT', 'evidence' => ['sessionEnded' => true]]);
        $this->confirmStorageAndClose($device['id'], $session['id']);

        $this->service->write('revoke_device', $this->scope, [], $device['id']);
        $this->assertError(409, fn() => $this->service->write('device_session', $this->scope, ['studentId' => $student['id']], $device['id']), 'device_revoked');
        self::assertNull($this->store->credentialDevice(hash('sha256', $agent['credential'])));
        self::assertFalse($this->service->read('device', $this->scope, [], $device['id'])['online']);
    }

    private function reportActive(string $deviceId, string $sessionId): void
    {
        foreach ([
            'PREPARING' => [],
            'WINDOWS_PROFILE_READY' => ['profilePrepared' => true],
            'SYNCING_IN' => [],
            'ACTIVE' => ['profilePrepared' => true, 'windowsLogonConfirmed' => true],
        ] as $status => $evidence) {
            self::assertSame($status, $this->service->agentSessionState($deviceId, $sessionId, [
                'status' => $status, 'evidence' => $evidence,
            ])['status']);
        }
    }

    private function confirmStorageAndClose(string $deviceId, string $sessionId): void
    {
        $confirmation = $this->container->get(StorageService::class)->agentSync($deviceId, ['version' => 0, 'entries' => []]);
        self::assertTrue($confirmation['confirmed']);
        foreach (['STORAGE_CONFIRMED', 'CLEANUP', 'CLOSED'] as $status) {
            self::assertSame($status, $this->service->agentSessionState($deviceId, $sessionId, [
                'status' => $status,
                'evidence' => ['storageConfirmed' => true, 'sessionEnded' => true, 'cleanupDone' => $status === 'CLOSED'],
            ])['status']);
        }
    }

    public function testOtherTeacherCannotSeeOrManageForeignDevices(): void
    {
        $device = $this->service->write('create_device', $this->scope, ['name' => 'PC 9', 'number' => '9']);
        $otherPerson = $this->person('Other teacher');
        $this->member($otherPerson);
        $otherAccount = $this->account($otherPerson, 'Other teacher', 'education.teacher');
        $this->educationStore->grantTeacher($this->organization, $otherAccount, $otherPerson);
        $otherIdentity = new AuthenticatedIdentity($otherAccount, $otherPerson, $this->id(), ['education.teacher'], [], 'en-US', 'UTC');
        $otherScope = $this->access->scope($otherIdentity, $this->organization);
        self::assertSame([$device['id']], $this->access->visibleResourceIds($this->teacher, $this->organization, 'device', [$device['id']]));
        self::assertSame([], $this->access->visibleResourceIds($otherIdentity, $this->organization, 'device', [$device['id']]));
        $tx = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (code, enabled, rollout_percent, config)
                 VALUES ('module.device_management', true, 100, CAST(:config AS jsonb))",
                [':config' => json_encode(['organizations' => [$this->organization => false]], JSON_THROW_ON_ERROR)],
            )->execute();
            self::assertSame([], $this->access->visibleResourceIds($this->teacher, $this->organization, 'device', [$device['id']]));
        } finally {
            $tx->rollBack();
        }
        $this->assertError(404, fn() => $this->service->read('device', $otherScope, [], $device['id']));
        $this->assertError(404, fn() => $this->service->write('device_enroll', $otherScope, [], $device['id']));
        self::assertSame([], array_filter(
            $this->service->read('devices', $otherScope, [])['items'],
            static fn(array $row): bool => $row['id'] === $device['id'],
        ));
    }

    private function educationScope(): \App\Education\Application\Scope
    {
        return $this->educationAccess->scope($this->teacher, $this->organization, 'education.people.manage');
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
            self::fail('Expected DeviceManagement request rejection.');
        } catch (DeviceError $error) {
            self::assertSame($status, $error->status);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }
}
