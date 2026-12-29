<?php

declare(strict_types=1);

namespace App\Tests\Education;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Privacy\Application\CorrectionCommand;
use App\Core\Privacy\Application\CorrectionContext;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\PersonalDataCorrectionContributorRegistry;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Core\Privacy\Domain\DataCategoryDefinition;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionCandidate;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Core\Time\Application\ClockInterface;
use App\Education\Application\EducationAccess;
use App\Education\Application\CurriculumStore;
use App\Education\Application\EducationError;
use App\Education\Application\EducationService;
use App\Education\Application\EducationStore;
use App\Education\Application\FileStore;
use App\Education\Application\Input;
use App\Education\Application\Mutation;
use App\Education\Application\Scope;
use App\Education\Infrastructure\LawfulProcessingBasisContributor;
use App\Education\Infrastructure\EducationActivityJournalAdapter;
use App\Education\Infrastructure\ProcessingRestrictionContributor;
use App\Education\Infrastructure\RetentionCandidateContributor;
use App\Education\Infrastructure\WorkspaceErasureHandler;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Notifications\Application\NotificationPrivacy;
use App\Tests\Storage02\EducationS3Fixture;
use App\Environment;
use DateTimeImmutable;
use HttpSoft\Message\StreamFactory;
use HttpSoft\Message\UploadedFile;
use PHPUnit\Framework\TestCase;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require_once dirname(__DIR__) . '/Storage02/EducationS3Fixture.php';

final class WorkspaceTest extends TestCase
{
    private ConnectionInterface $db;
    private ContainerInterface $container;
    private TransactionInterface $transaction;
    private EducationAccess $access;
    private EducationStore $store;
    private EducationService $service;
    private FileStore $files;
    private AuthenticatedIdentity $actor;
    private Scope $scope;
    private string $organization;
    /** @var list<string> */
    private array $storedFiles = [];

    protected function setUp(): void
    {
        self::assertSame('1', getenv('EDUCATION_ENABLED'), 'Run the dedicated Education suite with its module enabled.');
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->container = $container;
        $this->db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($this->db);
        $this->transaction = $this->db->beginTransaction();
        $this->db->createCommand("UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code='education'")->execute();
        $this->store = $container->get(EducationStore::class);
        $this->access = $container->get(EducationAccess::class);
        $this->files = $container->get(FileStore::class);
        $clock = new class implements ClockInterface {
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable('2026-03-08T14:00:00Z');
            }
        };
        $this->service = new EducationService(
            $this->store,
            $this->access,
            $clock,
            $this->files,
            $container->get(Mutation::class),
            $container->get(PermissionService::class),
            $container->get(OrganizationRepository::class),
            activityEngine: $container->get(\App\Activity\Application\ActivityEngineService::class),
        );
        $this->organization = (string) $this->db->createCommand("INSERT INTO core.organizations(code,name)
            VALUES(:code,'Education test') RETURNING id::text", [':code' => 'education.test.' . bin2hex(random_bytes(8))])->queryScalar();
        $this->actor = $this->teacher('First');
        $this->scope = $this->access->scope($this->actor, $this->organization, 'education.access');
    }

    protected function tearDown(): void
    {
        $this->transaction->rollBack();
        EducationS3Fixture::removeOwned($this->storedFiles);
    }

    public function testOrganizationDomainRoleAndCurrentPermissionsAreAllRequired(): void
    {
        self::assertCount(1, $this->access->context($this->actor)['organizations']);
        $other = $this->teacher('Other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.access');
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Private class']);
        self::assertNull($this->store->group($otherScope, $group['id']));
        $this->assertError(404, fn() => $this->service->read('group', $otherScope, [], $group['id']));
        $this->assertError(403, fn() => $this->access->scope($this->actor, $this->id(), 'education.access'));
        $this->db->createCommand('DELETE FROM education.teachers WHERE account_id=CAST(:id AS uuid)', [':id' => $other->accountId])->execute();
        $this->assertError(403, fn() => $this->access->scope($other, $this->organization, 'education.access'));
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left',left_at=now()
            WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)",
            [':org' => $this->organization, ':person' => $this->actor->personId],
        )->execute();
        $this->assertError(403, fn() => $this->access->scope($this->actor, $this->organization, 'education.access'));
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='active',left_at=NULL
            WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)",
            [':org' => $this->organization, ':person' => $this->actor->personId],
        )->execute();
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id=CAST(:id AS uuid)', [':id' => $this->actor->accountId])->execute();
        $this->assertError(403, fn() => $this->access->scope($this->actor, $this->organization, 'education.access'));
        $this->db->createCommand("UPDATE core.modules SET enabled=false,disabled_at=now() WHERE code='education'")->execute();
        $this->assertError(404, fn() => $this->access->context($this->actor));
    }

    public function testPrivateNotesMoveOnlyWithinOwnerScopeAndPreserveDuration(): void
    {
        $values = [
            'kind' => 'note', 'title' => 'Plan', 'noteText' => "First line\nSecond line",
            'startsAt' => '2026-03-08T10:00:00Z', 'endsAt' => '2026-03-08T10:30:00Z',
        ];
        $note = $this->service->write('create_event', $this->scope, $values);
        $move = ['previousStartsAt' => $note['startsAt'], 'startsAt' => '2026-03-09T12:15:00Z'];
        $other = $this->access->scope($this->teacher('Other'), $this->organization, 'education.schedule.manage');
        $this->assertError(404, fn() => $this->service->write('move_note', $other, $move, $note['id']));
        $foreign = new Scope($this->id(), $this->scope->accountId, $this->scope->personId, 'en', 'UTC');
        $this->assertError(404, fn() => $this->service->write('move_note', $foreign, $move, $note['id']));
        $meeting = $this->service->write('create_event', $this->scope, [
            'kind' => 'meeting', 'title' => 'Call', 'startsAt' => $values['startsAt'], 'endsAt' => $values['endsAt'],
        ]);
        $this->assertError(404, fn() => $this->service->write('move_note', $this->scope, $move, $meeting['id']));
        $moved = $this->service->write('move_note', $this->scope, $move, $note['id']);
        self::assertSame($values['noteText'], $moved['noteText']);
        self::assertSame(strtotime($move['startsAt']), strtotime($moved['startsAt']));
        self::assertSame(1800, strtotime($moved['endsAt']) - strtotime($moved['startsAt']));
        self::assertSame($moved, $this->service->write('move_note', $this->scope, $move, $note['id']));
        $this->assertError(409, fn() => $this->service->write('move_note', $this->scope, [
            ...$move, 'startsAt' => '2026-03-09T15:00:00Z',
        ], $note['id']), 'version_conflict');
        $schedule = $this->service->read('schedule', $this->scope, ['from' => '2026-03-09', 'to' => '2026-03-09']);
        self::assertSame([$moved], $schedule['events']);
    }

    public function testRealLessonsTimelineAttendanceAndEmptyDay(): void
    {
        self::assertSame([], $this->service->read('timeline', $this->scope, ['date' => '2026-03-08'])['items']);
        self::assertNull($this->service->read('next', $this->scope, []));
        self::assertSame([], $this->service->read('attention', $this->scope, [])['items']);
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Python']);
        $studentPerson = $this->person('Student');
        $this->member($studentPerson);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $studentPerson]);
        $outside = $this->person('Outside');
        $this->assertError(403, fn() => $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $outside]));
        $current = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Current',
            'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T15:00:00Z', 'location' => 'Room 1']);
        self::assertSame(1, $current['studentCount']);
        self::assertSame($current['id'], $this->service->read('current', $this->scope, [])['id']);
        $event = $this->service->write('create_event', $this->scope, ['title' => 'Call', 'kind' => 'meeting',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T13:20:00Z']);
        $timeline = $this->service->read('timeline', $this->scope, ['date' => '2026-03-08']);
        self::assertSame([$event['id'], $current['id']], array_column($timeline['items'], 'id'));
        $yesterday = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Yesterday',
            'startsAt' => '2026-03-07T13:30:00Z', 'endsAt' => '2026-03-07T15:00:00Z']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'absent'], $yesterday['id'], $student['id']);
        self::assertSame(1, $this->service->read('attention', $this->scope, [])['items'][0]['absentCount']);
        self::assertSame('Student Test', $this->service->read('participants', $this->scope, [], $current['id'])['items'][0]['name']);
        self::assertSame([], $this->service->read('timeline', $this->scope, ['date' => '2026-03-09'])['items']);
        $audit = $this->db->createCommand(
            "SELECT metadata::text FROM core.audit_events WHERE action='education.create_group' AND resource_id=:id",
            [':id' => $group['id']],
        )->queryScalar();
        self::assertIsString($audit);
        self::assertStringNotContainsString('Python', $audit);
    }

    public function testGroupCompositionRenameTransferRemovalAndArchivePreserveHistory(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'First group']);
        $target = $this->service->write('create_group', $this->scope, ['name' => 'Second group']);
        self::assertNull($group['archivedAt']);
        self::assertSame(0, $group['studentCount']);
        $firstPerson = $this->person('Group first');
        $secondPerson = $this->person('Group second');
        $this->member($firstPerson);
        $this->member($secondPerson);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $firstPerson]);
        $duplicate = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $firstPerson]);
        self::assertSame($student['id'], $duplicate['id']);
        $composition = $this->service->read('group_students', $this->scope, [], $group['id']);
        self::assertCount(1, $composition['items']);
        self::assertSame('Group first Test', $composition['items'][0]['name']);
        self::assertSame(1, $this->service->read('group', $this->scope, [], $group['id'])['studentCount']);
        $renamed = $this->service->write('update_group', $this->scope, ['name' => 'Renamed group'], $group['id']);
        self::assertSame('Renamed group', $renamed['name']);
        $secondStudent = $this->service->write('enroll_student', $this->scope, ['groupId' => $target['id'], 'personId' => $secondPerson]);
        $this->service->write('transfer_student', $this->scope, ['groupId' => $target['id']], $group['id'], $student['id']);
        self::assertSame([], $this->service->read('group_students', $this->scope, [], $group['id'])['items']);
        $transferred = array_column($this->service->read('group_students', $this->scope, [], $target['id'])['items'], 'id');
        self::assertCount(2, $transferred);
        self::assertContains($student['id'], $transferred);
        $this->service->write('remove_group_student', $this->scope, [], $target['id'], $student['id']);
        self::assertSame([$secondStudent['id']], array_column($this->service->read('group_students', $this->scope, [], $target['id'])['items'], 'id'));
        self::assertContains($student['id'], array_column($this->service->read('students', $this->scope, [])['items'], 'id'));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM core.persons WHERE id=CAST(:person AS uuid)',
            [':person' => $firstPerson],
        )->queryScalar());
        $this->service->write('remove_group_student', $this->scope, [], $target['id'], $student['id']);

        $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $firstPerson]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Archived history',
            'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T15:00:00Z']);
        $this->assertError(409, fn() => $this->service->write('archive_group', $this->scope, [], $group['id']), 'group_has_scheduled_lessons');
        $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $lesson['id'], $student['id']);
        $archived = $this->service->write('archive_group', $this->scope, [], $group['id']);
        self::assertNotNull($archived['archivedAt']);
        self::assertSame($archived['archivedAt'], $this->service->write('archive_group', $this->scope, [], $group['id'])['archivedAt']);
        self::assertCount(1, $this->service->read('group_students', $this->scope, [], $group['id'])['items']);
        self::assertSame('completed', $this->service->read('lesson', $this->scope, [], $lesson['id'])['status']);
        self::assertSame('present', $this->service->read('participants', $this->scope, [], $lesson['id'])['items'][0]['status']);
        self::assertContains($group['id'], array_column($this->service->read('groups', $this->scope, [])['items'], 'id'));
        $this->assertError(409, fn() => $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'],
            'title' => 'Blocked', 'startsAt' => '2026-03-08T16:00:00Z', 'endsAt' => '2026-03-08T17:00:00Z']), 'group_archived');
        $this->assertError(409, fn() => $this->service->write('enroll_student', $this->scope, [
            'groupId' => $group['id'], 'personId' => $secondPerson,
        ]), 'group_archived');
        $this->assertError(409, fn() => $this->service->write('update_group', $this->scope, ['name' => 'Blocked'], $group['id']), 'group_archived');
        $this->assertError(409, fn() => $this->service->write('remove_group_student', $this->scope, [], $group['id'], $student['id']), 'group_archived');
        $this->assertError(409, fn() => $this->service->write('transfer_student', $this->scope, ['groupId' => $target['id']], $group['id'], $student['id']), 'group_archived');
        $this->assertError(409, fn() => $this->service->write('transfer_student', $this->scope, ['groupId' => $group['id']], $target['id'], $secondStudent['id']), 'group_archived');
    }

    public function testStudentSearchUsesVisibleNamesAndStudentIdsWithinTheTeacherRoster(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Lab']);
        $person = $this->person('Светлана');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $id = (string) $student['id'];
        $other = $this->access->scope($this->teacher('Other'), $this->organization, 'education.access');
        foreach (['  свЕТ  ', $id, strtoupper(substr($id, -17))] as $query) {
            $page = $this->service->read('students', $this->scope, ['q' => $query]);
            self::assertSame([$id], array_column($page['items'], 'id'));
            self::assertNull($page['nextOffset']);
            self::assertSame([], $this->service->read('students', $this->scope, ['q' => $query, 'offset' => '1'])['items']);
            self::assertSame([], $this->service->read('students', $other, ['q' => $query])['items']);
        }
        self::assertSame([], $this->service->read('students', $this->scope, ['q' => $person])['items']);
        $this->assertError(422, fn() => $this->service->read('students', $this->scope, ['q' => str_repeat('Я', 161)]), 'invalid_input');
    }

    public function testGroupStudentSearchCrossesPagesAndRespectsGroupScope(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Large class']);
        $id = (string) $group['id'];
        for ($i = 100; $i <= 150; $i++) {
            $person = $this->person('Ученик ' . $i);
            $this->member($person);
            $this->service->write('enroll_student', $this->scope, ['groupId' => $id, 'personId' => $person]);
        }
        $search = fn(array $query) => $this->service->read('group_students', $this->scope, $query, $id);
        $second = $search(['offset' => '50']);
        self::assertCount(1, $second['items']);
        $last = $second['items'][0];
        foreach (['  ' . mb_strtoupper($last['name']) . '  ', strtoupper(substr($last['id'], -17))] as $term) {
            $result = $search(['q' => $term]);
            self::assertSame([$last], $result['items']);
            self::assertNull($result['nextOffset']);
            self::assertSame([], $search(['q' => $term, 'offset' => '1'])['items']);
        }
        $first = $search(['q' => 'ученик']);
        self::assertCount(50, $first['items']);
        self::assertSame(50, $first['nextOffset']);
        self::assertSame($second, $search(['q' => 'ученик', 'offset' => '50']));
        $this->assertError(422, fn() => $search(['q' => str_repeat('Я', 161)]), 'invalid_input');

        $progress = fn(string $groupId, array $query) => $this->service->read('group_activity_progress', $this->scope, $query, $groupId);
        $selection = ['studentId' => $last['id']];
        self::assertSame([$last['id']], array_column($progress($id, $selection)['items'], 'studentId'));
        self::assertSame([$last['id']], array_column($progress($id, ['offset' => '50'])['items'], 'studentId'));
        self::assertSame([], $progress($id, $selection + ['offset' => '50'])['items']);
        $this->assertError(422, fn() => $progress($id, ['studentId' => 'invalid']), 'invalid_id');

        $empty = $this->service->write('create_group', $this->scope, ['name' => 'Other class']);
        self::assertSame([], $progress($empty['id'], $selection)['items']);
        self::assertSame([], $this->service->read('group_students', $this->scope, ['q' => $last['id']], $empty['id'])['items']);
        $other = $this->access->scope($this->teacher('Other'), $this->organization, 'education.access');
        $this->assertError(404, fn() => $this->service->read('group_students', $other, ['q' => $last['id']], $id));
    }

    public function testGroupAssignmentFilterPrecedesPaginationAndLimitsStudentNames(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Target group']);
        $other = $this->service->write('create_group', $this->scope, ['name' => 'Separate group']);
        $person = $this->person('Group student');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, [
            'groupId' => $group['id'], 'personId' => $person,
        ]);
        $this->db->createCommand(
            "WITH item AS (
                 INSERT INTO activity.items (organization_id, plugin_code, author_person_id, title)
                 VALUES (:org::uuid, 'platform-typing', :author::uuid, 'Typing') RETURNING id
             ), version AS (
                 INSERT INTO activity.versions (activity_id, version_number, title)
                 SELECT id, 1, 'Typing' FROM item RETURNING id, activity_id
             )
             INSERT INTO activity.assignments
                 (organization_id, activity_id, version_id, assigned_by_person_id, target_type, target_id, created_at)
             SELECT :org::uuid, activity_id, id, :author::uuid, CASE WHEN n=1 THEN 'student' ELSE 'group' END,
                    CASE WHEN n=1 THEN :student::uuid WHEN n=2 THEN :target::uuid ELSE :other::uuid END,
                    now() + n * interval '1 second'
             FROM version CROSS JOIN generate_series(1, 53) n",
            [':org' => $this->organization, ':author' => $this->actor->personId, ':student' => $student['id'],
                ':target' => $group['id'], ':other' => $other['id']],
        )->execute();
        $list = fn(string $id, int $offset = 0) => $this->service->read('activity_assignments', $this->scope, [
            'groupId' => $id, 'offset' => (string) $offset,
        ]);
        $rows = $list($group['id'])['items'];
        self::assertCount(2, $rows);
        self::assertSame($group['id'], $rows[0]['groupId']);
        self::assertArrayNotHasKey('studentName', $rows[0]);
        self::assertSame($student['id'], $rows[1]['studentId']);
        self::assertSame('Group student Test', $rows[1]['studentName']);
        self::assertSame(50, $list($other['id'])['nextOffset']);
        self::assertCount(1, $list($other['id'], 50)['items']);
        self::assertSame(50, $this->service->read('activity_assignments', $this->scope, [])['nextOffset']);
        $foreign = $this->access->scope($this->teacher('Other'), $this->organization, 'education.access');
        $this->assertError(404, fn() => $this->service->read('activity_assignments', $foreign, ['groupId' => $group['id']]));
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left',left_at=now()
             WHERE person_id=:person::uuid AND organization_id=:org::uuid",
            [':person' => $person, ':org' => $this->organization],
        )->execute();
        self::assertSame(
            json_encode([$rows[0]], JSON_THROW_ON_ERROR),
            json_encode($list($group['id'])['items'], JSON_THROW_ON_ERROR),
        );
    }

    public function testGroupSearchAndLinksRespectPagesOwnersAndArchive(): void
    {
        $service = $this->container->get(EducationService::class);
        foreach (['', " \t", "\u{00a0}", str_repeat('Я', 161)] as $invalid) {
            $this->assertError(422, fn() => $service->write('create_group', $this->scope, ['name' => $invalid]), 'invalid_input');
        }
        $name = str_repeat('Я', 160);
        $request = ['id' => $this->id(), 'name' => ' ' . $name . ' '];
        $first = $service->write('create_group', $this->scope, $request);
        self::assertSame($name, $first['name']);
        self::assertSame($first, $service->write('create_group', $this->scope, $request));
        $this->assertError(409, fn() => $service->write('create_group', $this->scope, [...$request, 'name' => 'Different']), 'group_create_conflict');
        for ($i = 0; $i < 60; $i++) {
            $service->write('create_group', $this->scope, ['name' => 'Group ' . $i]);
        }
        $second = $service->write('create_group', $this->scope, ['name' => $name]);
        $third = $service->write('create_group', $this->scope, ['name' => $name]);
        $service->write('archive_group', $this->scope, [], $third['id']);
        $prefix = ['activeOnly' => '1', 'sameOwnerAs' => $first['id'], 'excludeId' => $first['id']];
        $page = $service->read('groups', $this->scope, $prefix);
        self::assertSame(50, $page['nextOffset']);
        self::assertNotContains($second['id'], array_column($page['items'], 'id'));
        self::assertContains($second['id'], array_column($service->read('groups', $this->scope, $prefix + ['offset' => '50'])['items'], 'id'));
        $this->assertError(422, fn() => $service->read('groups', $this->scope, ['activeOnly' => 'oops']), 'invalid_input');
        $matches = $service->read('groups', $this->scope, $prefix + ['q' => 'яя']);
        self::assertSame([$second['id']], array_column($matches['items'], 'id'));
        self::assertSame([$second['id']], array_column($service->read('groups', $this->scope, $prefix + ['id' => $second['id']])['items'], 'id'));
        self::assertCount(2, $service->read('groups', $this->scope, ['q' => 'яя', 'activeOnly' => '1'])['items']);

        $other = $this->teacher('Delegated');
        $otherScope = $this->access->scope($other, $this->organization, 'education.people.manage');
        $private = $service->write('create_group', $otherScope, ['name' => 'Another owner']);
        $this->assertError(404, fn() => $service->write('link_group', $this->scope, [], $first['id'], $private['id']));
        $this->assertError(422, fn() => $service->write('link_group', $this->scope, [], $first['id'], $first['id']), 'same_group');
        $this->assertError(409, fn() => $service->write('link_group', $this->scope, [], $first['id'], $third['id']), 'group_archived');
        $service->write('link_group', $this->scope, [], $first['id'], $second['id']);
        $service->write('link_group', $this->scope, [], $second['id'], $first['id']);
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.group_links WHERE organization_id=CAST(:org AS uuid)',
            [':org' => $this->organization],
        )->queryScalar());
        $this->container->get(CurriculumStore::class)->setTeachers($this->scope, $first['id'], [$other->accountId]);
        $person = $this->person('Shared across staff');
        $this->member($person);
        $student = $service->write('enroll_student', $this->scope, ['personId' => $person, 'groupId' => $first['id']]);
        $this->assertError(409, fn() => $service->write('enroll_student', $otherScope, [
            'studentId' => $student['id'], 'groupId' => $private['id'],
        ]), 'group_owner_mismatch');
        self::assertSame([], $service->read('group_students', $otherScope, [], $private['id'])['items']);
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.students WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid)',
            [':org' => $this->organization, ':person' => $person],
        )->queryScalar());
        self::assertSame(
            ['items' => [], 'limit' => 50, 'offset' => 0, 'nextOffset' => null],
            $service->read('group_links', $otherScope, [], $first['id']),
        );
        $this->assertError(404, fn() => $service->write('unlink_group', $otherScope, [], $first['id'], $second['id']));
        $service->write('link_group', $otherScope, [], $first['id'], $private['id']);
        self::assertSame([$second['id']], array_column($service->read('group_links', $this->scope, [], $first['id'])['items'], 'id'));
        self::assertSame([$first['id']], array_column($service->read('group_links', $this->scope, [], $second['id'])['items'], 'id'));
        $service->write('archive_group', $this->scope, [], $second['id']);
        self::assertNotNull($service->read('group_links', $this->scope, [], $first['id'])['items'][0]['archivedAt']);
        $service->write('unlink_group', $this->scope, [], $second['id'], $first['id']);
        $service->write('unlink_group', $this->scope, [], $first['id'], $second['id']);
        self::assertSame([], $service->read('group_links', $this->scope, [], $second['id'])['items']);
    }

    public function testMembershipUsesTheSameStudentAndKeepsTheSnapshotAtLessonStart(): void
    {
        $a = $this->service->write('create_group', $this->scope, ['name' => 'Source']);
        $b = $this->service->write('create_group', $this->scope, ['name' => 'Destination']);
        $person = $this->person('Shared');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['personId' => $person, 'groupId' => $a['id']]);
        $enroll = fn(string $groupId): array => $this->service->write('enroll_student', $this->scope, ['studentId' => $student['id'], 'groupId' => $groupId]);
        $lesson = fn(array $group, string $start, string $end): array => $this->service->write('create_lesson', $this->scope, [
            'groupId' => $group['id'], 'title' => 'Snapshot', 'startsAt' => "2026-03-08T{$start}:00Z", 'endsAt' => "2026-03-08T{$end}:00Z",
        ]);
        $boundary = $lesson($a, '14:00', '14:30');
        $futureA = $lesson($a, '14:30', '15:00');
        $futureB = $lesson($b, '15:00', '15:30');
        $this->assertError(409, fn() => $this->serviceAt('2026-03-08T13:59:59.999999Z')
            ->write('mark_attendance', $this->scope, ['status' => 'present'], $boundary['id'], $student['id']), 'lesson_not_started');
        $this->assertError(422, fn() => $this->service->write('mark_attendance', $this->scope, ['status' => 'fake'], $boundary['id'], $student['id']));
        $this->assertError(404, fn() => $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $boundary['id'], $this->id()));
        foreach (['present', 'absent', 'pending', 'present'] as $status) {
            $this->service->write('mark_attendance', $this->scope, ['status' => $status], $boundary['id'], $student['id']);
            self::assertSame($status, $this->service->read('participants', $this->scope, [], $boundary['id'])['items'][0]['status']);
        }
        self::assertSame($student, $enroll($b['id']));
        self::assertSame($student, $enroll($b['id']));
        self::assertSame([$a['id'], $b['id']], array_column($this->service->read('student', $this->scope, [], $student['id'])['groups'], 'id'));
        $ids = fn(array $entry): array => array_column($this->service->read('participants', $this->scope, [], $entry['id'])['items'], 'id');
        self::assertSame([$student['id']], $ids($futureB));
        $this->assertError(422, fn() => $this->service->write('transfer_student', $this->scope, ['groupId' => $a['id']], $a['id'], $student['id']), 'same_group');
        $this->service->write('transfer_student', $this->scope, ['groupId' => $b['id']], $a['id'], $student['id']);
        $this->assertError(404, fn() => $this->service->write('transfer_student', $this->scope, ['groupId' => $b['id']], $a['id'], $student['id']));
        self::assertSame([], $ids($futureA));
        self::assertSame([$student['id']], $ids($boundary));
        self::assertSame([$student['id']], $ids($futureB));
        $this->assertError(409, fn() => $this->service->write('archive_group', $this->scope, [], $a['id']), 'group_has_scheduled_lessons');
        self::assertSame([$boundary['id'], $futureA['id']], array_column($this->service->read('group_scheduled_lessons', $this->scope, [], $a['id'])['items'], 'id'));
        $this->service->write('cancel_lesson', $this->scope, [], $futureA['id']);
        $this->service->write('complete_lesson', $this->scope, [], $boundary['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'mastered', 'comment' => 'History'], $boundary['id'], $student['id']);
        $this->service->write('archive_group', $this->scope, [], $a['id']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'absent'], $boundary['id'], $student['id']);
        $journal = $this->service->read('group_journal', $this->scope, [
            'from' => '2026-01-01', 'to' => '2026-06-01', 'studentId' => $student['id'], 'resultStatus' => 'mastered',
        ], $a['id']);
        self::assertSame($boundary['id'], $journal['items'][0]['id']);
        self::assertSame('absent', $journal['items'][0]['results'][0]['attendance']);
        self::assertSame('mastered', $journal['items'][0]['results'][0]['status']);
        self::assertSame('History', $journal['items'][0]['results'][0]['comment']);
        $studentScope = new Scope($this->organization, $this->scope->accountId, $person, 'en', 'UTC', $student['id']);
        self::assertSame($a['id'], $this->store->studentLesson($studentScope, $boundary['id'])['groupId']);
        self::assertNull($this->store->studentLesson($studentScope, $futureA['id']));
        self::assertSame($b['id'], $this->store->studentLesson($studentScope, $futureB['id'])['groupId']);
    }

    public function testScheduleSupportsSixCalendarWeeksWithoutChangingAttendanceLimits(): void
    {
        $range = ['from' => '2026-08-31', 'to' => '2026-10-11'];
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Calendar range']);
        $lesson = $this->service->write('create_lesson', $this->scope, [
            'groupId' => $group['id'], 'title' => 'Outside the central month',
            'startsAt' => '2026-10-11T14:00:00Z', 'endsAt' => '2026-10-11T14:30:00Z',
        ]);
        $actual = $this->service->read('schedule', $this->scope, $range);
        self::assertSame($range['from'], $actual['from']);
        self::assertSame($range['to'], $actual['to']);
        self::assertSame([$lesson['id']], array_column($actual['lessons'], 'id'));
        $this->assertError(422, fn() => $this->service->read(
            'schedule',
            $this->scope,
            ['from' => $range['from'], 'to' => '2026-12-02'],
        ), 'invalid_range');
        $this->assertError(422, fn() => $this->service->read(
            'group_attendance',
            $this->scope,
            $range,
            $group['id'],
        ), 'invalid_range');
    }

    public function testWeekAttendanceFiltersByGroupBeforeLimitsAndKeepsAllPages(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Week']);
        $other = $this->service->write('create_group', $this->scope, ['name' => 'Other week']);
        // Load beyond the organization calendar's 500-entry limit without making that unrelated range part of this read.
        foreach ([[$other['id'], 501, '00:00'], [$group['id'], 55, '12:00']] as [$id, $count, $start]) {
            $this->db->createCommand("INSERT INTO education.lessons(organization_id,owner_account_id,owner_person_id,group_id,title,starts_at,ends_at)
                SELECT CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),CAST(:group AS uuid),'Series',
                    CAST(:start AS timestamptz)+seq*interval '1 minute',CAST(:start AS timestamptz)+(seq+1)*interval '1 minute'
                FROM generate_series(0,CAST(:count AS integer)-1) seq", [
                ':org' => $this->organization, ':actor' => $this->actor->accountId, ':person' => $this->actor->personId,
                ':group' => $id, ':count' => $count, ':start' => '2026-03-08T' . $start . ':00Z',
            ])->execute();
        }
        $range = ['from' => '2026-03-02', 'to' => '2026-03-08'];
        $this->assertError(422, fn() => $this->service->read('schedule', $this->scope, $range), 'range_too_large');
        $page = $this->service->read('group_attendance', $this->scope, $range, $group['id']);
        $next = $this->service->read('group_attendance', $this->scope, $range + ['offset' => '50'], $group['id']);
        self::assertCount(50, $page['items']);
        self::assertSame(50, $page['nextOffset']);
        self::assertCount(5, $next['items']);
        self::assertNull($next['nextOffset']);
        $lessons = array_column([...$page['items'], ...$next['items']], 'lesson');
        self::assertSame([$group['id']], array_values(array_unique(array_column($lessons, 'groupId'))));
        self::assertCount(55, array_unique(array_column($lessons, 'id')));
    }

    public function testLessonEditingTransitionsOverlapAndAttendanceHistory(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Schedule group']);
        $otherGroup = $this->service->write('create_group', $this->scope, ['name' => 'Other schedule group']);
        $person = $this->person('Schedule first');
        $otherPerson = $this->person('Schedule second');
        $this->member($person);
        $this->member($otherPerson);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $otherStudent = $this->service->write('enroll_student', $this->scope, ['groupId' => $otherGroup['id'], 'personId' => $otherPerson]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Original',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z', 'location' => 'Room A']);
        $this->assertError(409, fn() => $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'],
            'title' => 'Overlap', 'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T14:30:00Z']), 'schedule_conflict');
        $adjacent = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Adjacent',
            'startsAt' => '2026-03-08T14:00:00Z', 'endsAt' => '2026-03-08T15:00:00Z']);
        $this->service->write('create_event', $this->scope, ['title' => 'Overlapping event', 'kind' => 'meeting',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $lesson['id'], $student['id']);
        $edited = $this->service->write('update_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Edited',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z', 'location' => 'Room B'], $lesson['id']);
        self::assertSame('Edited', $edited['title']);
        self::assertSame('Room B', $edited['location']);
        self::assertSame('present', $this->service->read('participants', $this->scope, [], $lesson['id'])['items'][0]['status']);
        $this->assertError(409, fn() => $this->service->write('update_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Edited',
            'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T14:30:00Z', 'location' => 'Room B'], $lesson['id']), 'schedule_conflict');
        $this->service->write('cancel_lesson', $this->scope, [], $adjacent['id']);
        self::assertSame('cancelled', $this->service->read('lesson', $this->scope, [], $adjacent['id'])['status']);
        self::assertSame('cancelled', $this->service->write('cancel_lesson', $this->scope, [], $adjacent['id'])['status']);
        $moved = $this->service->write('update_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Edited',
            'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T14:30:00Z', 'location' => 'Room B'], $lesson['id']);
        self::assertSame('2026-03-08T13:30:00.000000+00:00', $moved['startsAt']);
        $completed = $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);
        self::assertSame('completed', $completed['status']);
        self::assertNotNull($completed['completedAt']);
        self::assertSame('completed', $this->service->write('complete_lesson', $this->scope, [], $lesson['id'])['status']);
        $this->assertError(409, fn() => $this->service->write('cancel_lesson', $this->scope, [], $lesson['id']), 'invalid_status_transition');
        $locked = ['groupId' => $group['id'], 'title' => 'Edited', 'startsAt' => '2026-03-08T13:30:00Z',
            'endsAt' => '2026-03-08T14:30:00Z', 'location' => 'Room B'];
        self::assertSame('completed', $this->service->write('update_lesson', $this->scope, $locked, $lesson['id'])['status']);
        $this->assertError(409, fn() => $this->service->write('update_lesson', $this->scope, [...$locked, 'title' => 'Changed'], $lesson['id']), 'lesson_locked');
        $overCompleted = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Historical overlap',
            'startsAt' => '2026-03-08T13:30:00Z', 'endsAt' => '2026-03-08T14:30:00Z']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'absent'], $lesson['id'], $student['id']);
        self::assertSame('absent', $this->service->read('participants', $this->scope, [], $lesson['id'])['items'][0]['status']);

        $active = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Group change',
            'startsAt' => '2026-03-08T12:00:00Z', 'endsAt' => '2026-03-08T13:00:00Z']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $active['id'], $student['id']);
        $this->assertError(409, fn() => $this->service->write('update_lesson', $this->scope, ['groupId' => $otherGroup['id'],
            'title' => 'Group change', 'startsAt' => '2026-03-08T12:00:00Z', 'endsAt' => '2026-03-08T13:00:00Z',
            'location' => ''], $active['id']), 'attendance_recorded');
        $this->service->write('mark_attendance', $this->scope, ['status' => 'pending'], $active['id'], $student['id']);
        $changed = $this->service->write('update_lesson', $this->scope, ['groupId' => $otherGroup['id'],
            'title' => 'Group change', 'startsAt' => '2026-03-08T12:00:00Z', 'endsAt' => '2026-03-08T13:00:00Z',
            'location' => ''], $active['id']);
        self::assertSame($otherGroup['id'], $changed['groupId']);
        self::assertSame([$otherStudent['id']], array_column($this->service->read('participants', $this->scope, [], $active['id'])['items'], 'id'));
        $this->service->write('cancel_lesson', $this->scope, [], $active['id']);
        $this->assertError(409, fn() => $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $active['id'], $otherStudent['id']), 'lesson_cancelled');
        $this->assertError(409, fn() => $this->service->write('complete_lesson', $this->scope, [], $active['id']), 'invalid_status_transition');
        self::assertSame('cancelled', $this->service->write('update_lesson', $this->scope, ['groupId' => $otherGroup['id'],
            'title' => 'Group change', 'startsAt' => '2026-03-08T12:00:00Z', 'endsAt' => '2026-03-08T13:00:00Z',
            'location' => ''], $active['id'])['status']);
        $this->assertError(409, fn() => $this->service->write('update_lesson', $this->scope, ['groupId' => $otherGroup['id'],
            'title' => 'Changed after cancel', 'startsAt' => '2026-03-08T12:00:00Z', 'endsAt' => '2026-03-08T13:00:00Z',
            'location' => ''], $active['id']), 'lesson_locked');

        $future = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Future',
            'startsAt' => '2030-01-01T10:00:00Z', 'endsAt' => '2030-01-01T11:00:00Z']);
        $this->assertError(409, fn() => $this->service->write('complete_lesson', $this->scope, [], $future['id']), 'lesson_not_started');
        self::assertSame('cancelled', $this->service->write('cancel_lesson', $this->scope, [], $future['id'])['status']);
        self::assertSame('cancelled', $this->service->write('cancel_lesson', $this->scope, [], $future['id'])['status']);
        $schedule = $this->service->read('schedule', $this->scope, ['from' => '2026-03-08', 'to' => '2026-03-08']);
        $byId = array_column($schedule['lessons'], null, 'id');
        self::assertSame('completed', $byId[$lesson['id']]['status']);
        self::assertSame('cancelled', $byId[$adjacent['id']]['status']);
        self::assertSame('scheduled', $byId[$overCompleted['id']]['status']);
    }

    public function testMaterialDeletionIsScopedAndCompletedHistoryIsRetained(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Materials group']);
        $person = $this->person('Material student');
        $this->member($person);
        $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Materials lesson',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $bytes = "%PDF-1.4\nEducation material lifecycle\n%%EOF\n";
        $file = $this->service->upload($this->scope, new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            'lifecycle.pdf',
            'text/plain',
        ), $lesson['id'], false);
        $lessonFile = $this->store->file($this->scope, $file['id']);
        $this->storedFiles[] = $lessonFile['storageKey'];
        $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);
        self::assertSame($file['id'], $this->service->read('materials', $this->scope, [], $lesson['id'])['items'][0]['id']);
        self::assertSame('completed', $this->service->read('materials', $this->scope, [], $lesson['id'])['items'][0]['lessonStatus']);
        self::assertSame($bytes, EducationS3Fixture::bytes($this->service->download($this->scope, $file['id'])));
        $this->assertError(409, fn() => $this->service->write('delete_file', $this->scope, [], $file['id']), 'lesson_locked');
        self::assertNotNull($this->store->file($this->scope, $file['id']));

        $scheduled = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Cancelled materials',
            'startsAt' => '2026-03-08T15:00:00Z', 'endsAt' => '2026-03-08T16:00:00Z']);
        $cancelledFile = $this->service->upload($this->scope, new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            'cancelled.pdf',
            'application/pdf',
        ), $scheduled['id'], false);
        $cancelledRow = $this->store->file($this->scope, $cancelledFile['id']);
        $this->storedFiles[] = $cancelledRow['storageKey'];
        $this->service->write('cancel_lesson', $this->scope, [], $scheduled['id']);
        self::assertSame(true, $this->service->write('delete_file', $this->scope, [], $cancelledFile['id'])['deleted']);
        self::assertNull($this->store->file($this->scope, $cancelledFile['id']));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.object_cleanup WHERE object_key=:key',
            [':key' => 'objects/' . $cancelledRow['storageKey']],
        )->queryScalar());

        $unattached = $this->service->upload($this->scope, new UploadedFile(
            (new StreamFactory())->createStream($bytes),
            strlen($bytes),
            UPLOAD_ERR_OK,
            'unattached.pdf',
            'application/pdf',
        ), null, false);
        $unattachedRow = $this->store->file($this->scope, $unattached['id']);
        $this->storedFiles[] = $unattachedRow['storageKey'];
        self::assertSame(true, $this->service->write('delete_file', $this->scope, [], $unattached['id'])['deleted']);
        self::assertNull($this->store->file($this->scope, $unattached['id']));

        $other = $this->teacher('Materials other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.files.manage');
        $this->assertError(404, fn() => $this->service->write('delete_file', $otherScope, [], $file['id']));
        self::assertNotNull($this->store->file($this->scope, $file['id']));
        $png = base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAusB9Y9Zl1sAAAAASUVORK5CYII=', true);
        self::assertIsString($png);
        $avatar = $this->service->upload($this->scope, new UploadedFile(
            (new StreamFactory())->createStream($png),
            strlen($png),
            UPLOAD_ERR_OK,
            'avatar.png',
            'image/png',
        ), null, true);
        $avatarRow = $this->store->file($this->scope, $avatar['id']);
        $this->storedFiles[] = $avatarRow['storageKey'];
        $this->assertError(404, fn() => $this->service->write('delete_file', $this->scope, [], $avatar['id']));
    }

    public function testOtherTeachersAndRevokedPermissionsCannotUseNewOperations(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Protected group']);
        $person = $this->person('Protected student');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Protected lesson',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $other = $this->teacher('Protected other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.people.manage');
        $this->assertError(404, fn() => $this->service->read('group_students', $otherScope, [], $group['id']));
        $this->assertError(404, fn() => $this->service->write('update_group', $otherScope, ['name' => 'Hijacked'], $group['id']));
        $this->assertError(404, fn() => $this->service->write('archive_group', $otherScope, [], $group['id']));
        $this->assertError(404, fn() => $this->service->write('remove_group_student', $otherScope, [], $group['id'], $student['id']));
        $this->assertError(404, fn() => $this->service->write('transfer_student', $otherScope, ['groupId' => $this->id()], $group['id'], $student['id']));
        $scheduleScope = $this->access->scope($other, $this->organization, 'education.schedule.manage');
        $this->assertError(404, fn() => $this->service->write('update_lesson', $scheduleScope, ['groupId' => $group['id'],
            'title' => 'Hijacked', 'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z', 'location' => ''], $lesson['id']));
        $this->assertError(404, fn() => $this->service->write('complete_lesson', $scheduleScope, [], $lesson['id']));
        $this->assertError(404, fn() => $this->service->write('cancel_lesson', $scheduleScope, [], $lesson['id']));

        $this->db->createCommand(
            "DELETE FROM core.role_permissions rp USING core.roles r, core.permissions p
            WHERE rp.role_id=r.id AND rp.permission_id=p.id AND r.code='education.teacher'
            AND p.code='education.people.manage'",
        )->execute();
        $this->assertError(403, fn() => $this->access->scope($this->actor, $this->organization, 'education.people.manage'));
        self::assertSame($this->organization, $this->access->scope($this->actor, $this->organization, 'education.schedule.manage')->organizationId);
    }

    public function testTodayAndYesterdayFollowTheAccountDayWhenUtcOrDstDisagree(): void
    {
        foreach ([
            ['America/New_York', '2026-03-10T02:30:00Z', '2026-03-09', '2026-03-08'],
            ['Pacific/Kiritimati', '2026-03-09T10:00:00Z', '2026-03-10', '2026-03-09'],
            ['America/Nuuk', '2026-03-30T00:45:00Z', '2026-03-29', '2026-03-28'],
        ] as [$timezone, $moment, $today, $yesterday]) {
            $scope = new Scope($this->organization, $this->scope->accountId, $this->scope->personId, 'en', $timezone);
            $service = $this->serviceAt($moment);
            self::assertSame($today, $service->read('header', $scope, ['includeUnread' => '0'])['date'], $timezone);
            self::assertSame($yesterday, $service->read('attention', $scope, [])['date'], $timezone);
        }
    }

    public function testLocalDateRangesRespectBothDstTransitionsAndRejectInvalidInput(): void
    {
        [$start, $end] = Input::range('2026-03-08', '2026-03-08', 'America/New_York');
        self::assertSame(23 * 3600, strtotime($end) - strtotime($start));
        [$start, $end] = Input::range('2026-11-01', '2026-11-01', 'America/New_York');
        self::assertSame(25 * 3600, strtotime($end) - strtotime($start));
        // Clocks skip midnight in Cairo. The day starts at 01:00 and still ends at the next midnight.
        self::assertSame(
            ['2026-04-24T01:00:00+03:00', '2026-04-25T00:00:00+03:00'],
            Input::range('2026-04-24', '2026-04-24', 'Africa/Cairo'),
        );
        $this->assertError(422, fn() => Input::date('2026-02-30'));
        $this->assertError(422, fn() => Input::range('2026-01-01', '2026-02-01', 'UTC'));
        $this->assertError(422, fn() => Input::instant('2026-03-08T09:00:00'));
        $this->assertError(422, fn() => $this->service->write('create_group', $this->scope, ['name' => 'Test', 'ownerAccountId' => $this->id()]));
        $registry = new DataCategoryRegistry(additionalDefinitions: [new DataCategoryDefinition('education')]);
        self::assertNotNull($registry->get('identity'));
        self::assertNotNull($registry->get('education'));
    }


    public function testActualFileBytesMimeScopeAndAvatarProfile(): void
    {
        $bytes = "%PDF-1.4\nEducation integration test\n%%EOF\n";
        $upload = new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'lesson.pdf', 'text/html');
        $file = $this->service->upload($this->scope, $upload, null, false);
        $row = $this->store->file($this->scope, $file['id']);
        $this->storedFiles[] = $row['storageKey'];
        self::assertSame('application/pdf', $file['mime']);
        $download = $this->service->download($this->scope, $file['id']);
        self::assertSame($bytes, EducationS3Fixture::bytes($download));
        self::assertSame(hash('sha256', $bytes), $download['sha256']);
        $other = $this->teacher('Other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.files.manage');
        $this->assertError(404, fn() => $this->service->download($otherScope, $file['id']));
        $this->assertError(422, fn() => $this->service->write('save_profile', $this->scope, ['displayName' => 'Teacher', 'avatarFileId' => $file['id']]));
        $html = '<html><script>alert(1)</script></html>';
        $this->assertError(422, fn() => $this->service->upload(
            $this->scope,
            new UploadedFile((new StreamFactory())->createStream($html), strlen($html), UPLOAD_ERR_OK, 'safe.pdf', 'application/pdf'),
            null,
            false,
        ));
        $this->service->write('save_profile', $this->scope, ['displayName' => 'My real profile alias', 'avatarFileId' => null]);
        self::assertSame('My real profile alias', $this->service->read('header', $this->scope, [])['displayName']);
    }

    public function testSubjectExportCorrectionAndResourceProcessingBlock(): void
    {
        $this->service->write('save_profile', $this->scope, ['displayName' => 'Own alias', 'avatarFileId' => null]);
        $other = $this->teacher('Other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.access');
        $this->service->write('save_profile', $otherScope, ['displayName' => 'Other private alias', 'avatarFileId' => null]);
        $profile = $this->store->profile($this->scope);
        $export = $this->container->get(\App\Education\Infrastructure\PersonalDataContributor::class);
        $section = $export->collect(new \App\Core\Privacy\Application\PersonalDataExportContext(
            $this->scope->personId,
            $this->id(),
            $this->scope->personId,
            $this->scope->accountId,
            null,
            new DateTimeImmutable(),
        ));
        $profiles = array_values(array_filter($section->records, static fn(array $row): bool => $row['type'] === 'profile'));
        self::assertCount(1, $profiles);
        self::assertSame('Own alias', $profiles[0]['displayName']);
        $registry = $this->container->get(PersonalDataCorrectionContributorRegistry::class);
        $correction = $registry->get('education.profile');
        $context = new CorrectionContext($this->id(), $this->scope->personId);
        $command = new CorrectionCommand('education.profile', $profile['id'], ['displayName' => 'Corrected']);
        $correction->apply($context, $command);
        self::assertSame('Corrected', $this->service->read('header', $this->scope, [])['displayName']);
        try {
            $correction->apply(new CorrectionContext($this->id(), $otherScope->personId), $command);
            self::fail('Another subject corrected a private profile.');
        } catch (\DomainException) {
            self::assertSame('Corrected', $this->store->profile($this->scope)['displayName']);
        }
        foreach ([['displayName' => ' '], ['displayName' => str_repeat('Я', 161)], ['avatarFileId' => null]] as $invalid) {
            try {
                $correction->apply($context, new CorrectionCommand('education.profile', $profile['id'], $invalid));
                self::fail('Invalid profile correction was accepted.');
            } catch (\DomainException) {
                self::assertSame('Corrected', $this->store->profile($this->scope)['displayName']);
            }
        }
        foreach ([str_repeat('Я', 160), null] as $name) {
            $correction->apply($context, new CorrectionCommand('education.profile', $profile['id'], ['displayName' => $name]));
            self::assertSame($name, $this->store->profile($this->scope)['displayName']);
        }
        $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks(subject_person_id,scope_type,resource_type,resource_id,reason_code,created_by_account_id,started_at)
            VALUES(CAST(:person AS uuid),'resource','education.profile',CAST(:resource AS uuid),'subject_request',CAST(:actor AS uuid),now()-interval '1 minute')",
            [':person' => $this->scope->personId, ':resource' => $profile['id'], ':actor' => $this->scope->accountId],
        )->execute();
        $this->assertError(403, fn() => $this->service->read('header', $this->scope, []));
    }

    public function testPrivacyContributorsCoverEducationWorkspace(): void
    {
        $this->service->write('save_profile', $this->scope, ['displayName' => 'Retention subject', 'avatarFileId' => null]);
        $categories = new DataCategoryRegistry(additionalDefinitions: [new DataCategoryDefinition('education')]);
        $policies = new RetentionPolicyRegistry([
            new RetentionPolicyDefinition('education.workspace', 'withdrawal', null, 'delete'),
        ]);
        $purposes = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition(
                'education.consent',
                'consent',
                true,
                false,
                ['education'],
                ['person'],
                'education.workspace',
                'operator',
            ),
        ], $categories, $policies);
        $contributor = new RetentionCandidateContributor(
            $this->db,
            $purposes,
            $policies,
            $this->container->get(NotificationPrivacy::class),
            $this->container->get(SubjectLifecycle::class),
        );
        self::assertSame('education.workspace', $contributor->resourceType());
        self::assertTrue($contributor->supportsPurpose('education.consent'));
        $candidates = iterator_to_array($contributor->candidates(10, $this->scope->personId));
        self::assertCount(1, $candidates);
        self::assertSame('education.workspace', $candidates[0]->resourceType);
        self::assertSame($this->scope->personId, $candidates[0]->resourceId);
        self::assertSame('education.consent', $candidates[0]->purposeCode);
        self::assertSame('education.workspace', $candidates[0]->retentionPolicyCode);
        self::assertNull($candidates[0]->triggeredAt);

        $contracts = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition(
                'education.contract',
                'contract',
                false,
                false,
                ['education'],
                ['person'],
                'education.workspace',
                'operator',
            ),
        ], $categories, $policies);
        $basis = new LawfulProcessingBasisContributor($this->container->get(SubjectLifecycle::class), $contracts);
        $candidate = new RetentionCandidate(
            $this->scope->personId,
            'education.workspace',
            $this->scope->personId,
            'education.contract',
            'education.workspace',
            'withdrawal',
            null,
            'education.workspace_retention',
        );
        self::assertTrue($basis->supports('education.contract', 'education.workspace'));
        self::assertSame('active', $basis->resolve($candidate));
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left', left_at=now() WHERE person_id=CAST(:person AS uuid)",
            [':person' => $this->scope->personId],
        )->execute();
        $this->db->createCommand(
            "UPDATE core.accounts SET status='archived', archived_at=now() WHERE person_id=CAST(:person AS uuid)",
            [':person' => $this->scope->personId],
        )->execute();
        self::assertSame('inactive', $basis->resolve($candidate));

        $restriction = new ProcessingRestrictionContributor($purposes);
        self::assertTrue($restriction->supports('purpose', 'education.consent', null));
        self::assertFalse($restriction->supports('purpose', 'test.consent', null));
        $block = (string) $this->db->createCommand('SELECT uuidv7()')->queryScalar();
        $restriction->applyRestriction($block, $this->scope->personId);
        $restriction->releaseRestriction($block, $this->scope->personId);
    }

    public function testWorkspaceErasureProtectsAnotherPersonsEducationHold(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Retained group']);
        $learner = $this->person('Retained student');
        $this->member($learner);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $learner]);
        $this->container->get(\App\Core\Privacy\Application\LegalHoldService::class)->create(
            $this->actor,
            $learner,
            'subject',
            null,
            null,
            null,
            'test.hold',
        );
        $handler = $this->container->get(WorkspaceErasureHandler::class);
        $receipt = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        try {
            $handler->execute($this->scope->personId, $this->scope->personId, 'delete', $receipt);
            self::fail('A teacher erasure must respect the learner hold.');
        } catch (\DomainException) {
            self::assertNull($handler->reconcile($receipt));
            self::assertSame(1, (int) $this->db->createCommand(
                'SELECT count(*) FROM education.students WHERE id=:student',
                [':student' => $student['id']],
            )->queryScalar());
        }
    }

    public function testWorkspaceErasureRemovesDatabaseFilesAndIsIdempotent(): void
    {
        $this->service->write('save_profile', $this->scope, ['displayName' => 'Erase subject', 'avatarFileId' => null]);
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Erase group']);
        $studentPerson = $this->person('Erase student');
        $this->member($studentPerson);
        $student = $this->service->write('enroll_student', $this->scope, [
            'groupId' => $group['id'],
            'personId' => $studentPerson,
        ]);
        $lesson = $this->service->write('create_lesson', $this->scope, [
            'groupId' => $group['id'],
            'title' => 'Erase lesson',
            'startsAt' => '2026-03-08T13:30:00Z',
            'endsAt' => '2026-03-08T15:00:00Z',
        ]);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $lesson['id'], $student['id']);
        $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);
        $this->service->write('save_lesson_report', $this->scope, ['topic' => 'Erase report', 'summary' => 'Erase summary',
            'teacherComment' => null], $lesson['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'mastered', 'comment' => null], $lesson['id'], $student['id']);
        $this->service->write('create_event', $this->scope, [
            'title' => 'Erase event',
            'kind' => 'other',
            'startsAt' => '2026-03-08T16:00:00Z',
            'endsAt' => '2026-03-08T17:00:00Z',
        ]);
        $bytes = "%PDF-1.4\nEducation erasure test\n%%EOF\n";
        $file = $this->service->upload(
            $this->scope,
            new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'erase.pdf', 'application/pdf'),
            null,
            false,
        );
        $fileRow = $this->store->file($this->scope, $file['id']);
        $this->storedFiles[] = $fileRow['storageKey'];
        $recipient = $this->teacher('Erase recipient');
        $other = $this->teacher('Keep other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.access');
        $otherGroup = $this->service->write('create_group', $otherScope, ['name' => 'Keep group']);
        $sharedCopy = $this->service->upload(
            $otherScope,
            new UploadedFile((new StreamFactory())->createStream($bytes), strlen($bytes), UPLOAD_ERR_OK, 'copy.pdf', 'application/pdf'),
            null,
            false,
        );
        $otherKey = $this->store->file($otherScope, $sharedCopy['id'])['storageKey'];
        $this->storedFiles[] = $otherKey;
        self::assertNotSame($fileRow['storageKey'], $otherKey);

        $handler = $this->container->get(WorkspaceErasureHandler::class);
        self::assertTrue($handler->supportsAction('delete'));
        self::assertFalse($handler->supportsAction('anonymize'));
        self::assertTrue($handler->owns($this->scope->personId, $this->scope->personId));
        self::assertFalse($handler->owns($this->scope->personId, $recipient->personId));
        $item = (string) $this->db->createCommand('SELECT uuidv7()')->queryScalar();
        self::assertSame('deleted', $handler->execute(
            $this->scope->personId,
            $this->scope->personId,
            'delete',
            $item,
        ));
        self::assertSame('deleted', $handler->reconcile($item));

        $count = fn(string $sql, array $params = []): int => (int) $this->db->createCommand($sql, $params)->queryScalar();
        $person = [':person' => $this->scope->personId];
        self::assertSame(0, $count('SELECT count(*) FROM education.profiles WHERE person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count('SELECT count(*) FROM education.teachers WHERE person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count('SELECT count(*) FROM education.groups WHERE owner_person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count('SELECT count(*) FROM education.lessons WHERE owner_person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count('SELECT count(*) FROM education.events WHERE owner_person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count('SELECT count(*) FROM education.files WHERE owner_person_id = CAST(:person AS uuid)', $person));
        self::assertSame(0, $count(
            'SELECT count(*) FROM education.students WHERE person_id = CAST(:person AS uuid)'
            . ' OR owner_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:person AS uuid))',
            $person,
        ));
        self::assertSame(0, $count(
            'SELECT count(*) FROM education.attendance WHERE lesson_id = CAST(:lesson AS uuid) OR student_id = CAST(:student AS uuid)',
            [':lesson' => $lesson['id'], ':student' => $student['id']],
        ));
        self::assertSame(0, $count(
            'SELECT count(*) FROM education.group_students WHERE group_id = CAST(:group AS uuid) OR student_id = CAST(:student AS uuid)',
            [':group' => $group['id'], ':student' => $student['id']],
        ));
        self::assertSame(0, $count(
            'SELECT count(*) FROM education.lesson_results WHERE lesson_id = CAST(:lesson AS uuid) OR student_id = CAST(:student AS uuid)',
            [':lesson' => $lesson['id'], ':student' => $student['id']],
        ));
        self::assertSame(0, $count('SELECT count(*) FROM education.lesson_reports WHERE lesson_id = CAST(:lesson AS uuid)', [':lesson' => $lesson['id']]));
        self::assertSame(0, $count(
            'SELECT count(*) FROM education.result_revisions WHERE owner_account_id=CAST(:actor AS uuid)',
            [':actor' => $this->scope->accountId],
        ));
        self::assertSame(1, $count('SELECT count(*) FROM education.privacy_receipts WHERE item_id=CAST(:item AS uuid)', [':item' => $item]));
        self::assertSame(1, $count('SELECT count(*) FROM education.groups WHERE id = CAST(:group AS uuid)', [':group' => $otherGroup['id']]));
        self::assertSame(1, $count('SELECT count(*) FROM education.teachers WHERE person_id = CAST(:person AS uuid)', [':person' => $recipient->personId]));
        self::assertSame($otherKey, $this->store->file($otherScope, $sharedCopy['id'])['storageKey']);
        $pending = 'SELECT count(*) FROM education.object_cleanup WHERE object_key = :key AND completed_at IS NULL';
        self::assertSame(1, $count($pending, [':key' => 'objects/' . $fileRow['storageKey']]));
        self::assertSame(0, $count($pending, [':key' => 'objects/' . $otherKey]));
    }

    public function testWorkspaceErasureHandlerIsRegisteredInContainer(): void
    {
        $registry = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        self::assertInstanceOf(WorkspaceErasureHandler::class, $registry->forAction('education.workspace', 'delete'));
        self::assertNull($registry->forAction('education.workspace', 'anonymize'));
    }

    public function testLessonReportsAndResultsRequireCompletedLessonAndKeepCorrectionHistory(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Results group']);
        $person = $this->person('Results student');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Results lesson',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $this->assertError(409, fn() => $this->service->write('save_lesson_report', $this->scope, [
            'topic' => 'Vectors', 'summary' => 'Scalar product', 'teacherComment' => 'Next: basis',
        ], $lesson['id']), 'lesson_not_completed');
        $this->assertError(409, fn() => $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'mastered', 'comment' => null,
        ], $lesson['id'], $student['id']), 'lesson_not_completed');
        $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);

        $report = $this->service->write('save_lesson_report', $this->scope, [
            'topic' => 'Vectors', 'summary' => 'Scalar product', 'teacherComment' => 'Next: basis',
        ], $lesson['id']);
        self::assertSame('Vectors', $report['topic']);
        self::assertSame('Scalar product', $report['summary']);
        self::assertSame('Next: basis', $report['teacherComment']);
        $reapplied = $this->service->write('save_lesson_report', $this->scope, [
            'topic' => 'Vectors', 'summary' => 'Scalar product', 'teacherComment' => 'Next: basis',
        ], $lesson['id']);
        self::assertSame($report['id'], $reapplied['id']);
        $this->service->write('save_lesson_report', $this->scope, [
            'topic' => 'Vector algebra', 'summary' => 'Scalar product and basis', 'teacherComment' => null,
        ], $lesson['id']);
        $results = $this->service->read('lesson_results', $this->scope, [], $lesson['id']);
        self::assertNull($results['report']['teacherComment']);
        self::assertSame('Vector algebra', $results['report']['topic']);
        self::assertSame('pending', $results['items'][0]['status']);
        self::assertNull($results['items'][0]['comment']);

        $saved = $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'mastered', 'comment' => 'Confident',
        ], $lesson['id'], $student['id']);
        self::assertSame('mastered', $saved['status']);
        self::assertSame('Confident', $saved['comment']);
        $corrected = $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'developing', 'comment' => 'Needs more practice',
        ], $lesson['id'], $student['id']);
        self::assertSame($saved['id'], $corrected['id']);
        self::assertSame($corrected, $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'developing', 'comment' => 'Needs more practice',
        ], $lesson['id'], $student['id']));
        $revisions = $this->store->lessonResultRevisions($this->scope, $lesson['id'], $student['id']);
        self::assertCount(2, $revisions);
        self::assertSame('mastered', $revisions[0]['status']);
        self::assertSame('developing', $revisions[1]['status']);
        $results = $this->service->read('lesson_results', $this->scope, [], $lesson['id']);
        self::assertSame('developing', $results['items'][0]['status']);
        self::assertSame('Needs more practice', $results['items'][0]['comment']);

        $this->service->write('remove_group_student', $this->scope, [], $group['id'], $student['id']);
        $results = $this->service->read('lesson_results', $this->scope, [], $lesson['id']);
        self::assertCount(1, $results['items']);
        self::assertSame('developing', $results['items'][0]['status']);

        $cancelled = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Cancelled results',
            'startsAt' => '2026-03-08T15:00:00Z', 'endsAt' => '2026-03-08T16:00:00Z']);
        $this->service->write('cancel_lesson', $this->scope, [], $cancelled['id']);
        $this->assertError(409, fn() => $this->service->write('save_lesson_report', $this->scope, [
            'topic' => 'Blocked', 'summary' => 'Blocked', 'teacherComment' => null,
        ], $cancelled['id']), 'lesson_cancelled');
        $this->assertError(409, fn() => $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'mastered', 'comment' => null,
        ], $cancelled['id'], $student['id']), 'lesson_cancelled');

        $other = $this->teacher('Results other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.schedule.manage');
        $this->assertError(404, fn() => $this->service->read('lesson_results', $otherScope, [], $lesson['id']));
        $this->assertError(404, fn() => $this->service->write('save_lesson_report', $otherScope, [
            'topic' => 'Hijacked', 'summary' => 'Hijacked', 'teacherComment' => null,
        ], $lesson['id']));
        $this->assertError(404, fn() => $this->service->write('save_lesson_result', $otherScope, [
            'status' => 'mastered', 'comment' => null,
        ], $lesson['id'], $student['id']));
        $this->assertError(422, fn() => $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'five', 'comment' => null,
        ], $lesson['id'], $student['id']));
        $this->assertError(404, fn() => $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'mastered', 'comment' => null,
        ], $lesson['id'], $this->id()));
    }

    public function testActivityPublicationRetractionRestoresPriorManualLessonResult(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Publication group']);
        $person = $this->person('Publication student');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $lesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Publication lesson',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $this->service->write('complete_lesson', $this->scope, [], $lesson['id']);
        $this->service->write('save_lesson_result', $this->scope, [
            'status' => 'developing', 'comment' => 'Independent teacher assessment',
        ], $lesson['id'], $student['id']);

        $assignment = $this->db->createCommand(
            "WITH item AS (
                 INSERT INTO activity.items (organization_id, plugin_code, author_person_id, title)
                 VALUES (CAST(:org AS uuid), 'platform-assessment', CAST(:author AS uuid), 'Published activity') RETURNING id
             ), version AS (
                 INSERT INTO activity.versions (activity_id, version_number, title)
                 SELECT id, 1, 'Published activity' FROM item RETURNING id, activity_id
             )
             INSERT INTO activity.assignments (organization_id, activity_id, version_id, assigned_by_person_id, target_type, target_id)
             SELECT CAST(:org AS uuid), activity_id, id, CAST(:author AS uuid), 'lesson', CAST(:lesson AS uuid) FROM version
             RETURNING id::text, activity_id::text",
            [':org' => $this->organization, ':author' => $this->actor->personId, ':lesson' => $lesson['id']],
        )->queryOne();
        self::assertIsArray($assignment);
        $adapter = $this->container->get(EducationActivityJournalAdapter::class);
        $attemptId = $this->id();
        $attempt = [
            'participantPersonId' => $person,
            'participantAccountId' => null,
            'activityId' => $assignment['activity_id'],
            'assignmentId' => $assignment['id'],
            'activityTitle' => 'Published activity',
            'state' => 'EVALUATED',
            'revision' => 2,
            'isEvaluated' => true,
            'rawScore' => 5,
            'maxScore' => 5,
            'percentage' => 100,
            'passed' => true,
            'resultsPublished' => true,
        ];
        $adapter->onResultChanged($this->organization, $attemptId, $attempt);
        $published = $this->service->read('lesson_results', $this->scope, [], $lesson['id'])['items'][0];
        self::assertSame('mastered', $published['status']);
        self::assertSame('Published activity: 5/5 (100%)', $published['comment']);

        $unpublished = [...$attempt, 'revision' => 3, 'resultsPublished' => false];
        $adapter->onResultChanged($this->organization, $attemptId, $unpublished);
        $adapter->onResultChanged($this->organization, $attemptId, $unpublished);
        $adapter->onResultChanged($this->organization, $attemptId, $attempt);
        $retracted = $this->service->read('lesson_results', $this->scope, [], $lesson['id'])['items'][0];
        self::assertSame('developing', $retracted['status']);
        self::assertSame('Independent teacher assessment', $retracted['comment']);
        self::assertCount(3, $this->store->lessonResultRevisions($this->scope, $lesson['id'], $student['id']));
    }

    public function testGroupJournalListsCompletedLessonsWithFiltersAndPagination(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Journal group']);
        $firstPerson = $this->person('Journal first');
        $secondPerson = $this->person('Journal second');
        $this->member($firstPerson);
        $this->member($secondPerson);
        $first = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $firstPerson]);
        $second = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $secondPerson]);
        $firstLesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'First conducted',
            'startsAt' => '2026-03-07T13:00:00Z', 'endsAt' => '2026-03-07T14:00:00Z']);
        $secondLesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Second conducted',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $scheduled = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Still scheduled',
            'startsAt' => '2026-03-08T16:00:00Z', 'endsAt' => '2026-03-08T17:00:00Z']);
        $this->service->write('complete_lesson', $this->scope, [], $firstLesson['id']);
        $this->service->write('complete_lesson', $this->scope, [], $secondLesson['id']);
        $this->service->write('save_lesson_report', $this->scope, ['topic' => 'Topic one', 'summary' => 'Summary one',
            'teacherComment' => null], $firstLesson['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'mastered', 'comment' => null], $firstLesson['id'], $first['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'developing', 'comment' => 'Try again'], $secondLesson['id'], $first['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'mastered', 'comment' => null], $secondLesson['id'], $second['id']);

        $journal = $this->service->read('group_journal', $this->scope, [], $group['id']);
        self::assertSame([$secondLesson['id'], $firstLesson['id']], array_column($journal['items'], 'id'));
        self::assertSame('Topic one', $journal['items'][1]['report']['topic']);
        self::assertNull($journal['items'][0]['report']);
        self::assertSame('Try again', $journal['items'][0]['results'][0]['comment']);
        self::assertCount(2, $journal['items'][0]['results']);
        self::assertSame('pending', $journal['items'][1]['results'][1]['status']);

        $filtered = $this->service->read('group_journal', $this->scope, ['studentId' => $second['id']], $group['id']);
        self::assertSame([$secondLesson['id'], $firstLesson['id']], array_column($filtered['items'], 'id'));
        self::assertSame([$second['id']], array_column($filtered['items'][0]['results'], 'studentId'));
        self::assertSame('mastered', $filtered['items'][0]['results'][0]['status']);
        self::assertSame('pending', $filtered['items'][1]['results'][0]['status']);

        $period = $this->service->read('group_journal', $this->scope, ['from' => '2026-03-07', 'to' => '2026-03-07'], $group['id']);
        self::assertSame([$firstLesson['id']], array_column($period['items'], 'id'));
        $this->assertError(422, fn() => $this->service->read('group_journal', $this->scope, ['from' => '2026-03-07'], $group['id']), 'invalid_range');
        $this->assertError(404, fn() => $this->service->read('group_journal', $this->scope, ['studentId' => $this->id()], $group['id']));

        $other = $this->teacher('Journal other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.people.manage');
        $this->assertError(404, fn() => $this->service->read('group_journal', $otherScope, [], $group['id']));
        self::assertNotContains($scheduled['id'], array_column($journal['items'], 'id'));
    }

    public function testStudentCardKeepsHistoryAcrossRemovalTransferAndArchive(): void
    {
        $group = $this->service->write('create_group', $this->scope, ['name' => 'Card group']);
        $target = $this->service->write('create_group', $this->scope, ['name' => 'Card target']);
        $person = $this->person('Card student');
        $this->member($person);
        $student = $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $firstLesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Card first',
            'startsAt' => '2026-03-07T13:00:00Z', 'endsAt' => '2026-03-07T14:00:00Z']);
        $secondLesson = $this->service->write('create_lesson', $this->scope, ['groupId' => $group['id'], 'title' => 'Card second',
            'startsAt' => '2026-03-08T13:00:00Z', 'endsAt' => '2026-03-08T14:00:00Z']);
        $this->service->write('complete_lesson', $this->scope, [], $firstLesson['id']);
        $this->service->write('complete_lesson', $this->scope, [], $secondLesson['id']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'present'], $firstLesson['id'], $student['id']);
        $this->service->write('mark_attendance', $this->scope, ['status' => 'absent'], $secondLesson['id'], $student['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'mastered', 'comment' => 'Great work'], $firstLesson['id'], $student['id']);
        $this->service->write('save_lesson_result', $this->scope, ['status' => 'needs_support', 'comment' => 'Review basics'], $secondLesson['id'], $student['id']);

        $card = $this->service->read('student', $this->scope, [], $student['id']);
        self::assertSame('Card student Test', $card['name']);
        self::assertSame([$group['id']], array_column($card['groups'], 'id'));

        $attendance = $this->service->read('student_attendance', $this->scope, ['from' => '2026-03-07', 'to' => '2026-03-08'], $student['id']);
        self::assertSame('absent', $attendance['items'][0]['attendance']);
        self::assertSame('present', $attendance['items'][1]['attendance']);

        $results = $this->service->read('student_results', $this->scope, [], $student['id']);
        self::assertSame([$secondLesson['id'], $firstLesson['id']], array_column($results['items'], 'lessonId'));
        self::assertSame('Great work', $results['items'][1]['comment']);

        $progress = $this->service->read('student_progress', $this->scope, ['from' => '2026-03-07', 'to' => '2026-03-08'], $student['id']);
        self::assertSame('2026-03-07', $progress['from']);
        self::assertSame('2026-03-08', $progress['to']);
        self::assertSame(['mastered' => 1, 'developing' => 0, 'needs_support' => 1], $progress['results']);
        self::assertSame(['present' => 1, 'absent' => 1], $progress['attendance']);

        $this->service->write('transfer_student', $this->scope, ['groupId' => $target['id']], $group['id'], $student['id']);
        self::assertCount(2, $this->service->read('student_results', $this->scope, [], $student['id'])['items']);
        self::assertSame([$target['id']], array_column($this->service->read('student', $this->scope, [], $student['id'])['groups'], 'id'));
        $this->service->write('remove_group_student', $this->scope, [], $target['id'], $student['id']);
        self::assertSame([], $this->service->read('student', $this->scope, [], $student['id'])['groups']);
        self::assertSame('mastered', $this->service->read('student_results', $this->scope, [], $student['id'])['items'][1]['status']);
        $this->service->write('enroll_student', $this->scope, ['groupId' => $group['id'], 'personId' => $person]);
        $this->service->write('archive_group', $this->scope, [], $group['id']);
        self::assertSame([$group['id']], array_column($this->service->read('student', $this->scope, [], $student['id'])['groups'], 'id'));
        self::assertCount(2, $this->service->read('student_results', $this->scope, [], $student['id'])['items']);

        $other = $this->teacher('Card other');
        $otherScope = $this->access->scope($other, $this->organization, 'education.people.manage');
        $this->assertError(404, fn() => $this->service->read('student', $otherScope, [], $student['id']));
        $this->assertError(404, fn() => $this->service->read('student_results', $otherScope, [], $student['id']));
    }

    private function teacher(string $name): AuthenticatedIdentity
    {
        $person = $this->person($name);
        $this->member($person);
        $account = (string) $this->db->createCommand("INSERT INTO core.accounts(person_id,account_type,status,label)
            VALUES(CAST(:person AS uuid),'human','active',:label) RETURNING id::text", [':person' => $person, ':label' => $name])->queryScalar();
        $this->db->createCommand("INSERT INTO core.account_roles(account_id,role_id)
            SELECT CAST(:account AS uuid),id FROM core.roles WHERE code='education.teacher'", [':account' => $account])->execute();
        $this->store->grantTeacher($this->organization, $account, $person);
        return new AuthenticatedIdentity($account, $person, $this->id(), ['education.teacher'], [], 'en-US', 'America/New_York');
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

    private function id(): string
    {
        return (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
    }

    private function assertError(int $status, callable $action, ?string $reason = null): void
    {
        try {
            $action();
            self::fail('Expected Education request rejection.');
        } catch (EducationError $error) {
            self::assertSame($status, $error->status);
            if ($reason !== null) {
                self::assertSame($reason, $error->reason);
            }
        }
    }

    private function serviceAt(string $moment): EducationService
    {
        $clock = new class ($moment) implements ClockInterface {
            public function __construct(private readonly string $moment) {}
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable($this->moment);
            }
        };
        return new EducationService(
            $this->store,
            $this->access,
            $clock,
            $this->files,
            $this->container->get(Mutation::class),
            $this->container->get(PermissionService::class),
            $this->container->get(OrganizationRepository::class),
        );
    }
}
