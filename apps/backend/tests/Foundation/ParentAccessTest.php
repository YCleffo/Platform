<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityPrivacyService;
use App\Activity\Application\ActivityDomainPolicyInterface;
use App\Activity\Application\ActivityEngineService;
use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Messaging\Application\OutboxEvent;
use App\Core\Module\Application\ModuleRepository;
use App\Activity\Application\DefaultActivityDomainPolicy;
use App\Chat\Application\ChatService;
use App\Shared\Application\HttpError;
use App\Tests\Support\OpenApiResponse;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Application\ClientContextResolver;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use App\Education\Application\ParentFamily;
use App\Education\Application\ParentReadService;
use App\Education\Application\ParentScope;
use App\Education\Application\Scope;
use App\Education\Infrastructure\ParentNotifications;
use App\Education\Infrastructure\PersonalDataContributor;
use App\Education\Infrastructure\WorkspaceErasureHandler;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaScope;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use App\Realtime\Application\RealtimeService;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use DateInterval;
use HttpSoft\Message\ServerRequest;

require_once __DIR__ . '/ActivityPrivacyFixture.php';
require_once __DIR__ . '/HomeworkFixture.php';

/** Independent adversarial tests against production services and real PostgreSQL. */
final class ParentAccessTest extends HomeworkFixture
{
    public function testCandidatePagesPreserveOrganizationOrderAfterMembershipAndPersonPrivacy(): void
    {
        $this->db->createCommand(
            "WITH people AS (
            INSERT INTO core.persons(given_name,family_name)
            SELECT 'Candidate', 'Test ' || n FROM generate_series(1,132) n RETURNING id)
            INSERT INTO core.organization_memberships(organization_id,person_id,joined_at)
            SELECT CAST(:org AS uuid),id,now()-interval '1 day' FROM people",
            [':org' => $this->teacher->organizationId],
        )->execute();
        $rows = $this->db->createCommand(
            "SELECT id::text,person_id::text FROM core.organization_memberships
            WHERE organization_id=CAST(:org AS uuid) AND joined_at<now()-interval '1 hour' ORDER BY joined_at,id",
            [':org' => $this->teacher->organizationId],
        )->queryAll();
        self::assertCount(132, $rows);
        $this->block($rows[3]['person_id'], 'education.person', $rows[3]['person_id']);
        $this->block($rows[52]['person_id'], 'core.organization_membership', $rows[52]['id']);
        unset($rows[3], $rows[52]);
        $expected = array_column($rows, 'person_id');
        $first = $this->education->read('candidates', $this->teacher, []);
        self::assertSame(array_slice($expected, 0, 50), array_column($first['items'], 'id'));
        self::assertSame(50, $first['nextOffset']);
        $second = $this->education->read('candidates', $this->teacher, ['offset' => '50']);
        self::assertSame(array_slice($expected, 50, 50), array_column($second['items'], 'id'));
        self::assertSame(100, $second['nextOffset']);
        $third = $this->education->read('candidates', $this->teacher, ['offset' => '100']);
        self::assertSame(array_slice($expected, 100), array_slice(array_column($third['items'], 'id'), 0, 30));
        self::assertNotContains($this->outsider->personId, array_column($third['items'], 'id'));
    }

    public function testParentSeesConfirmedGamesAndAwardsWithResourcePrivacyAndNoPrivateExercise(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $typing = $this->education->write('student_start_attempt', $this->learner['scope'], ['language' => 'en','timeLimitSeconds' => 15], 'platform-typing');
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => substr($typing['exercise']['text'], 0, 25),'elapsedSeconds' => 15], $typing['attempt']['id']);
        $logic = $this->education->write('student_start_attempt', $this->learner['scope'], ['language' => 'en','difficulty' => 2,'rounds' => 5], 'platform-logic');
        $snapshot = json_decode((string) $this->db->createCommand('SELECT draft_state FROM activity.attempts WHERE id=CAST(:id AS uuid)', [':id' => $logic['attempt']['id']])->queryScalar(), true, flags: JSON_THROW_ON_ERROR);
        $answers = is_array($snapshot['_answerKey'] ?? null) ? $snapshot['_answerKey'] : [];
        $result = $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $logic['attempt']['id']);
        $this->sameResponse($result, $this->education->write('student_finish_attempt', $this->learner['scope'], ['answers' => $answers], $logic['attempt']['id']));
        $period = ['from' => gmdate('Y-m-d', time() - 86400),'to' => gmdate('Y-m-d', time() + 86400)];
        $progress = $this->parents->read('progress', $scope, $period);
        OpenApiResponse::assertComponent('education-parent.yaml', 'Progress', $progress);
        self::assertSame(1, $progress['activityProgress']['typing']['attempts']);
        self::assertSame(1, $progress['activityProgress']['logic']['attempts']);
        self::assertEquals($result['score'], $progress['activityProgress']['logic']['bestScore']);
        $rounds = $progress['activityProgress']['logic']['history'][0];
        self::assertSame(5, $rounds['correctAnswers']);
        self::assertSame(5, $rounds['totalRounds']);
        self::assertSame(0, $rounds['errors']);
        self::assertNotEmpty(array_filter($progress['achievements'], static fn(array $award): bool => $award['code'] === 'first-logic' && $award['unlockedAt'] !== null));
        $json = json_encode($progress, JSON_THROW_ON_ERROR);
        foreach (['correctOptionId','exercise_payload','clientState','explanation','accountId'] as $secret) {
            self::assertStringNotContainsString($secret, $json);
        }
        $notices = $this->notifications->listNotifications($parent['identity'], $scope->organizationId, [], $scope->studentId)['items'];
        self::assertContains('parent_activity_finished', array_column($notices, 'kind'));
        self::assertContains('parent_achievement_unlocked', array_column($notices, 'kind'));
        $keys = array_map(static fn(array $notice): string => $notice['kind'] . ':' . $notice['resourceId'], $notices);
        self::assertCount(count(array_unique($keys)), $keys);
        $this->block($parent['personId'], 'education.attempt', $logic['attempt']['id']);
        $filtered = $this->parents->read('progress', $scope, $period);
        self::assertSame(0, $filtered['activityProgress']['logic']['attempts']);
        self::assertNull($filtered['activityProgress']['logic']['bestScore']);
        self::assertStringNotContainsString($logic['attempt']['id'], json_encode($filtered, JSON_THROW_ON_ERROR));
        $this->block($this->learner['personId'], 'education.attempt', $typing['attempt']['id']);
        self::assertSame(0, $this->parents->read('progress', $scope, $period)['activityProgress']['typing']['attempts']);
    }

    public function testActivityExportAndErasureIncludeNewEvidenceWithoutAnswerKeys(): void
    {
        $typing = $this->education->write('student_start_attempt', $this->learner['scope'], ['language' => 'en','timeLimitSeconds' => 15], 'platform-typing');
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => substr($typing['exercise']['text'], 0, 25),'elapsedSeconds' => 15], $typing['attempt']['id']);
        $context = new PersonalDataExportContext($this->learner['personId'], $this->id(), $this->learner['personId'], $this->learner['accountId'], null, $this->clock->now());
        $export = $this->container->get(PersonalDataContributor::class)->collect($context);
        $attempts = $this->container->get(ActivityPrivacyService::class)->collect($context);
        self::assertStringNotContainsString('exercise_payload', json_encode($attempts->toArray(), JSON_THROW_ON_ERROR));
        foreach (['activity_attempt','activity_result','achievement_event','achievement_unlock'] as $type) {
            self::assertContains($type, array_column([...$export->records, ...$attempts->records], 'type'));
        }
        self::assertStringNotContainsString('exercise_payload', json_encode($export->toArray(), JSON_THROW_ON_ERROR));
        $this->container->get(WorkspaceErasureHandler::class)->execute($this->learner['personId'], $this->learner['personId'], 'delete', $this->id());
        ActivityPrivacyFixture::eraseAttempts($this->container, $this->learner['personId'], $this->teacher->accountId);
        foreach (['activity_results' => 'attempt_id','achievement_unlocks' => 'student_id','achievement_events' => 'student_id'] as $table => $column) {
            self::assertSame(0, $this->rowCount($table, $column, $table === 'activity_results' ? $typing['attempt']['id'] : $this->learner['id']));
        }
    }

    private ParentFamily $family;
    private ParentReadService $parents;
    private NotificationsService $notifications;

    protected function setUp(): void
    {
        parent::setUp();
        $this->family = $this->withClock(ParentFamily::class);
        $this->parents = $this->container->get(ParentReadService::class);
        $this->notifications = $this->container->get(NotificationsService::class);
    }

    public function testAnExistingCorePersonAndPendingRelationDoNotGrantParentAccess(): void
    {
        $parent = $this->parent();
        $this->link($parent);
        $items = $this->family->list($this->teacher, $this->learner['id'])['items'];
        self::assertSame('pending', $items[0]['status']);
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
        $this->rejection([403, 409], fn() => $this->invite($parent));
        $this->rejection([403, 404], fn() => $this->parents->context($parent['identity']));
    }

    public function testTeacherConfirmationNeedsAnExplicitAdditionalPermission(): void
    {
        $parent = $this->parent();
        $this->link($parent);
        $permissions = $this->container->get(PermissionService::class);
        self::assertFalse($permissions->hasPermission($this->teacher->accountId, 'education.family.confirm'));
        $this->rejection(403, fn() => $this->family->write('confirm', $this->teacher, $this->learner['id'], $parent['personId']));
        $this->grantConfirmation($this->teacher);
        $this->family->write('confirm', $this->teacher, $this->learner['id'], $parent['personId']);
        self::assertSame('confirmed', $this->family->list($this->teacher, $this->learner['id'])['items'][0]['status']);
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
    }

    public function testInvitationIsBoundToTheExactCorePersonAndConsumedOnlyOnce(): void
    {
        $parent = $this->parent();
        $this->confirmed($parent);
        $invitation = $this->invite($parent);
        self::assertIsString($invitation['code']);
        self::assertGreaterThanOrEqual(24, strlen($invitation['code']));
        $stranger = $this->parent();
        $this->rejection([403, 404, 409], fn() => $this->family->activate($stranger['identity'], ['code' => $invitation['code']]));
        $activated = $this->family->activate($parent['identity'], ['code' => $invitation['code']]);
        self::assertTrue($activated['activated']);
        self::assertSame($this->learner['id'], $activated['studentId']);
        self::assertSame($this->teacher->organizationId, $activated['organizationId']);
        self::assertSame([$this->learner['id']], array_column($this->parents->context($parent['identity'])['children'], 'id'));
        $this->rejection([404, 409], fn() => $this->family->activate($parent['identity'], ['code' => $invitation['code']]));
        $stored = $this->db->createCommand(
            'SELECT row_to_json(i)::text FROM education.parent_invites i WHERE code_hash=:hash',
            [':hash' => hash('sha256', $invitation['code'])],
        )->queryScalar();
        self::assertIsString($stored);
        self::assertStringNotContainsString($invitation['code'], $stored, 'The bearer invitation must never be stored in plaintext.');
    }

    public function testExpiredInvitationCannotBeAccepted(): void
    {
        $parent = $this->parent();
        $this->confirmed($parent);
        $invitation = $this->invite($parent);
        $this->clock->instant = $this->clock->instant->add(new DateInterval('P31D'));
        $this->rejection([404, 409], fn() => $this->family->activate($parent['identity'], ['code' => $invitation['code']]));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
    }

    public function testExpiredParentRoleCannotConsumeAnInvitationOrRestoreAccess(): void
    {
        $parent = $this->parent();
        $this->confirmed($parent);
        $invitation = $this->invite($parent);
        $this->db->createCommand(
            "INSERT INTO core.account_roles(account_id,role_id,assigned_at,expires_at)
             SELECT CAST(:account AS uuid),id,now()-interval '2 hours',now()-interval '1 hour'
             FROM core.roles WHERE code='education.parent'",
            [':account' => $parent['accountId']],
        )->execute();
        $this->rejection(403, fn() => $this->family->activate($parent['identity'], ['code' => $invitation['code']]), 'access_denied');
        self::assertSame(0, $this->rowCount('parent_accounts', 'account_id', $parent['accountId']));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.parent_invites WHERE code_hash=:hash AND used_at IS NULL AND revoked_at IS NULL',
            [':hash' => hash('sha256', $invitation['code'])],
        )->queryScalar());
        $this->rejection(403, fn() => $this->scopeFor($parent));
    }

    public function testRevokedAndReissuedInvitationsCannotRestoreAccess(): void
    {
        $parent = $this->parent();
        $this->confirmed($parent);
        $first = $this->invite($parent);
        $second = $this->invite($parent);
        self::assertNotSame($first['code'], $second['code']);
        $this->rejection([404, 409], fn() => $this->family->activate($parent['identity'], ['code' => $first['code']]));
        $this->family->write('revoke_invite', $this->teacher, $this->learner['id'], $parent['personId']);
        $this->rejection([404, 409], fn() => $this->family->activate($parent['identity'], ['code' => $second['code']]));
    }

    public function testParentWithTwoChildrenHasSeparateScopesAndCannotReadAnUnrelatedChild(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $this->confirmed($parent, $this->peer['id']);
        $this->family->activate($parent['identity'], ['code' => $this->invite($parent, $this->peer['id'])['code']]);
        $ids = array_column($this->parents->context($parent['identity'])['children'], 'id');
        self::assertEqualsCanonicalizing([$this->learner['id'], $this->peer['id']], $ids);
        self::assertSame($this->learner['id'], $this->scopeFor($parent)->studentId);
        self::assertSame($this->peer['id'], $this->scopeFor($parent, $this->peer['id'])->studentId);
        $unrelated = $this->student('Unrelated child', $this->teacher, $this->group['id']);
        $this->rejection([403, 404], fn() => $this->scopeFor($parent, $unrelated['id']));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent, $this->id()));
    }

    public function testChildrenInDifferentOrganizationsRequireActualMembershipAndMatchingHeader(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $originalNotices = array_column($this->parents->context($parent['identity'])['notices'], 'id');
        self::assertNotEmpty($originalNotices);
        $otherTeacher = $this->outsider;
        $this->addMembership($parent['personId'], $otherTeacher->organizationId);
        $otherGroup = $this->education->write('create_group', $otherTeacher, ['name' => 'Other school']);
        $otherChild = $this->student('Child at second school', $otherTeacher, $otherGroup['id']);
        $this->confirmed($parent, $otherChild['id'], $otherTeacher);
        $invite = $this->invite($parent, $otherChild['id'], $otherTeacher);
        $this->family->activate($parent['identity'], ['code' => $invite['code']]);
        self::assertCount(2, $this->parents->context($parent['identity'])['children']);
        self::assertGreaterThan(count($originalNotices), count($this->parents->context($parent['identity'])['notices']));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent, $otherChild['id']));
        $scope = $this->scopeFor($parent, $otherChild['id'], $otherTeacher->organizationId);
        self::assertSame($otherChild['id'], $scope->studentId);
        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left',left_at=now() WHERE person_id=CAST(:person AS uuid) AND organization_id=CAST(:org AS uuid)",
            [':person' => $parent['personId'], ':org' => $otherTeacher->organizationId],
        )->execute();
        $this->rejection([403, 404], fn() => $this->parents->read('home', $scope));
        self::assertSame([$this->learner['id']], array_column($this->parents->context($parent['identity'])['children'], 'id'));
        self::assertEqualsCanonicalizing($originalNotices, array_column($this->parents->context($parent['identity'])['notices'], 'id'));
    }

    public function testRevocationInvalidatesAnAlreadyResolvedParentScopeWithoutRemovingHomeworkHistory(): void
    {
        $assignment = $this->publish();
        $this->answer($assignment['id']);
        $this->submit($assignment['id']);
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        self::assertNotEmpty($this->parents->read('homework', $scope)['items']);
        $before = $this->db->createCommand('SELECT count(*) FROM education.homework_submission_versions')->queryScalar();
        $this->family->write('revoke', $this->teacher, $this->learner['id'], $parent['personId']);
        $this->rejection([403, 404], fn() => $this->parents->read('homework', $scope));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
        self::assertSame($before, $this->db->createCommand('SELECT count(*) FROM education.homework_submission_versions')->queryScalar());
        self::assertSame('SUBMITTED', $this->detail($assignment['id'])['submission']['state']);
    }

    public function testLiveRoleChangesInvalidateCachedParentScopesAndParentCannotImpersonateAStudent(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $permissions = $this->container->get(PermissionService::class);
        foreach (['education.student.use', 'education.people.manage', 'education.schedule.manage', 'education.homework.manage', 'education.family.confirm'] as $permission) {
            self::assertFalse($permissions->hasPermission($parent['accountId'], $permission), $permission);
        }
        $this->rejection([403, 404], fn() => $this->access->studentScope($parent['identity'], $this->teacher->organizationId, 'education.student.use'));
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id=CAST(:id AS uuid)', [':id' => $parent['accountId']])->execute();
        $this->rejection([403, 404], fn() => $this->parents->read('home', $scope));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
    }

    public function testHomeworkDeadlinesAndHistoryDistinguishRecipientsFromDraftsAndArchivedWork(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $history = fn(): array => $this->parents->read('homework', $scope)['items'];
        $upcoming = fn(): array => $this->parents->read('home', $scope)['homework'];
        $assignment = $this->publish(['dueAt' => null]);
        $id = $assignment['id'];
        self::assertSame('NOT_STARTED', $history()[0]['submissionState']);
        self::assertSame('NOT_STARTED', $upcoming()[0]['submissionState']);
        self::assertSame('NOT_STARTED', $this->detail($id)['submission']['state']);
        self::assertSame('NOT_STARTED', $history()[0]['submissionState']);
        $this->answer($id, 'Homework text');
        self::assertSame('IN_PROGRESS', $upcoming()[0]['submissionState']);
        $submission = $this->submit($id)['submission'];
        self::assertSame([], $upcoming());
        self::assertSame('SUBMITTED', $history()[0]['submissionState']);
        $list = $this->homework->read('teacher_submissions', $this->teacher, [], $id)['items'];
        $expected = array_column($list, 'name', 'studentId')[$this->learner['id']];
        $review = $this->homework->read('teacher_submission_detail', $this->teacher, [], $submission['id']);
        self::assertNotEmpty($expected);
        self::assertSame($expected, $review['recipient']['name']);
        self::assertArrayNotHasKey('name', $this->detail($id)['recipient']);
        $this->rejection(404, fn() => $this->homework->read('teacher_submission_detail', $this->outsider, [], $submission['id']));
        $request = ['version' => $submission['version'], 'idempotencyKey' => $this->id(), 'decision' => 'returned', 'comment' => 'Please revise'];
        $returned = $this->homework->write('review', $this->teacher, $request, $submission['id']);
        self::assertSame($expected, $returned['recipient']['name']);
        self::assertSame($expected, $this->homework->write('review', $this->teacher, $request, $submission['id'])['recipient']['name']);
        self::assertSame('RETURNED', $upcoming()[0]['submissionState']);
        foreach ([$assignment, $this->publish(['dueAt' => null])] as $item) {
            $closed = $this->homework->write('close', $this->teacher, ['version' => $item['version']], $item['id'])['assignment'];
            self::assertNotContains($item['id'], array_column($upcoming(), 'id'));
            $this->homework->write('archive', $this->teacher, ['version' => $closed['version']], $item['id']);
        }
        self::assertSame([], $upcoming());
        self::assertSame(['ARCHIVED', 'ARCHIVED'], array_column($history(), 'status'));
        self::assertEqualsCanonicalizing(['RETURNED', 'NOT_STARTED'], array_column($history(), 'submissionState'));
    }

    public function testHomeworkProjectionIncludesOnlyPublishedAssignmentStateAndItsOwnReviewedComment(): void
    {
        $privateDraft = $this->draft(['title' => 'TEACHER_DRAFT_NOT_PUBLISHED']);
        $assignment = $this->publish();
        $this->answer($assignment['id'], 'PRIVATE_UNSUBMITTED_LEARNER_DRAFT');
        $this->answer($assignment['id'], 'PRIVATE_OTHER_CHILD_DRAFT', $this->peer['scope']);
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $beforeSubmit = json_encode($this->parents->read('homework', $scope), JSON_THROW_ON_ERROR);
        self::assertStringContainsString($assignment['title'], $beforeSubmit);
        foreach ([$privateDraft['title'], 'PRIVATE_UNSUBMITTED_LEARNER_DRAFT', 'PRIVATE_OTHER_CHILD_DRAFT', 'draft_text', 'draftText', 'storageKey'] as $secret) {
            self::assertStringNotContainsString($secret, $beforeSubmit);
        }
        $this->submit($assignment['id']);
        $mine = $this->detail($assignment['id'])['submission'];
        $this->homework->write('review', $this->teacher, ['version' => $mine['version'], 'idempotencyKey' => $this->id(),
            'decision' => 'accepted', 'resultStatus' => 'mastered', 'comment' => 'Visible family feedback'], $mine['id']);
        $this->submit($assignment['id'], $this->peer['scope']);
        $peer = $this->detail($assignment['id'], $this->peer['scope'])['submission'];
        $this->homework->write('review', $this->teacher, ['version' => $peer['version'], 'idempotencyKey' => $this->id(),
            'decision' => 'accepted', 'resultStatus' => 'needs_support', 'comment' => 'PRIVATE_OTHER_CHILD_REVIEW'], $peer['id']);
        $afterReview = json_encode($this->parents->read('homework', $scope), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Visible family feedback', $afterReview);
        self::assertStringContainsString('mastered', $afterReview);
        self::assertStringNotContainsString('PRIVATE_OTHER_CHILD_REVIEW', $afterReview);
        self::assertStringNotContainsString('PRIVATE_OTHER_CHILD_DRAFT', $afterReview);
        self::assertStringNotContainsString('PRIVATE_UNSUBMITTED_LEARNER_DRAFT', $afterReview);
    }

    public function testDiaryExcludesTeacherOnlyReportAndOtherStudentsResults(): void
    {
        $lesson = $this->education->write('create_lesson', $this->teacher, ['groupId' => $this->group['id'], 'title' => 'Family diary topic',
            'startsAt' => '2026-11-12T10:00:00Z', 'endsAt' => '2026-11-12T11:00:00Z']);
        $this->education->write('complete_lesson', $this->teacher, [], $lesson['id']);
        $this->education->write('save_lesson_report', $this->teacher, ['topic' => 'Loops', 'summary' => 'Loops lesson', 'teacherComment' => 'PRIVATE_TEACHER_REPORT'], $lesson['id']);
        $this->education->write('mark_attendance', $this->teacher, ['status' => 'present'], $lesson['id'], $this->learner['id']);
        $this->education->write('save_lesson_result', $this->teacher, ['status' => 'mastered', 'comment' => 'Family lesson feedback'], $lesson['id'], $this->learner['id']);
        $this->education->write('save_lesson_result', $this->teacher, ['status' => 'needs_support', 'comment' => 'PRIVATE_PEER_LESSON_COMMENT'], $lesson['id'], $this->peer['id']);
        $parent = $this->parent();
        $this->activate($parent);
        $diary = json_encode($this->parents->read('diary', $this->scopeFor($parent), ['from' => '2026-11-01', 'to' => '2026-11-30']), JSON_THROW_ON_ERROR);
        self::assertStringContainsString('Family lesson feedback', $diary);
        self::assertStringContainsString('present', $diary);
        self::assertStringNotContainsString('PRIVATE_TEACHER_REPORT', $diary);
        self::assertStringNotContainsString('PRIVATE_PEER_LESSON_COMMENT', $diary);
        self::assertStringNotContainsString($this->peer['id'], $diary);
        self::assertStringNotContainsString('teacherComment', $diary);
    }

    public function testParentScheduleIncludesAnOvernightLessonInTheNextLocalDay(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $midnight = new \DateTimeImmutable('2026-11-12 00:00:00', new \DateTimeZone($scope->timezone));
        $overlapping = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Overnight',
            'startsAt' => $midnight->modify('-30 minutes')->format(DATE_ATOM),
            'endsAt' => $midnight->modify('+30 minutes')->format(DATE_ATOM),
        ]);
        $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Before the selected period',
            'startsAt' => $midnight->modify('-90 minutes')->format(DATE_ATOM),
            'endsAt' => $midnight->modify('-30 minutes')->format(DATE_ATOM),
        ]);
        $dates = ['from' => '2026-11-12', 'to' => '2026-11-12'];
        self::assertSame([$overlapping['id']], array_column($this->parents->read('schedule', $scope, $dates)['items'], 'id'));
        self::assertSame([], $this->parents->read('diary', $scope, $dates)['items']);
    }

    public function testFamilyOperationsAreRestrictedToTheTeachersAuthorizedStudent(): void
    {
        $parent = $this->parent();
        $this->link($parent);
        foreach ([$this->colleague, $this->outsider] as $unauthorized) {
            $this->rejection([403, 404], fn() => $this->family->list($unauthorized, $this->learner['id']));
            $this->rejection([403, 404], fn() => $this->family->history($unauthorized, $this->learner['id']));
            foreach (['update', 'confirm', 'revoke', 'invite', 'revoke_invite'] as $operation) {
                $this->rejection([403, 404], fn() => $this->family->write($operation, $unauthorized, $this->learner['id'], $parent['personId'], ['relationship' => 'mother']));
            }
        }
        $this->rejection([409, 422], fn() => $this->link($parent));
        self::assertSame(1, $this->rowCount('student_guardians', 'student_id', $this->learner['id']));
    }

    public function testFamilyHistoryAndExportNeverExposeBearerInvitationCodes(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $invitation = $this->invite($parent);
        $this->family->write('update', $this->teacher, $this->learner['id'], $parent['personId'], ['relationship' => 'mother']);
        $history = $this->family->history($this->teacher, $this->learner['id']);
        self::assertNotEmpty($history['items']);
        $historyJson = json_encode($history, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString($invitation['code'], $historyJson);
        $context = new PersonalDataExportContext($parent['personId'], $this->id(), $parent['personId'], $parent['accountId'], null, $this->clock->now());
        $export = $this->container->get(PersonalDataContributor::class)->collect($context);
        foreach (['student_guardian', 'parent_invitation', 'family_history'] as $type) {
            self::assertContains($type, array_column($export->records, 'type'));
        }
        $exportJson = json_encode($export->toArray(), JSON_THROW_ON_ERROR);
        self::assertStringContainsString($this->learner['id'], $exportJson);
        self::assertStringNotContainsString($invitation['code'], $exportJson);
        self::assertStringNotContainsString(hash('sha256', $invitation['code']), $exportJson);
    }

    public function testErasingTheParentsWorkspacePreservesTheChildsLearningEvidence(): void
    {
        $assignment = $this->publish();
        $this->answer($assignment['id']);
        $this->submit($assignment['id']);
        $parent = $this->parent();
        $this->activate($parent);
        $this->container->get(WorkspaceErasureHandler::class)->execute($parent['personId'], $parent['personId'], 'delete', $this->id());
        self::assertSame(1, $this->rowCount('students', 'id', $this->learner['id']));
        self::assertSame('SUBMITTED', $this->detail($assignment['id'])['submission']['state']);
        self::assertSame(1, $this->rowCount('homework_submission_versions', 'submission_id', $this->detail($assignment['id'])['submission']['id']));
        $this->rejection([403, 404], fn() => $this->scopeFor($parent));
    }

    public function testNewParentUsesCoreCredentialsForTheInvitedPersonAndCannotRegisterTwice(): void
    {
        $parent = $this->parent(false);
        $this->confirmed($parent);
        $invite = $this->invite($parent);
        $client = $this->container->get(ClientContextResolver::class)->resolve(new ServerRequest());
        $password = 'Education05-Parent-QA-' . bin2hex(random_bytes(8));
        $input = ['code' => $invite['code'], 'email' => 'parent-' . bin2hex(random_bytes(8)) . '@example.test', 'password' => $password];
        self::assertTrue($this->family->register($input, $client)['activated']);
        $account = $this->db->createCommand(
            'SELECT a.id::text,a.status,c.password_hash FROM core.accounts a
            JOIN core.auth_password_credentials c ON c.account_id=a.id WHERE a.person_id=CAST(:person AS uuid)',
            [':person' => $parent['personId']],
        )->queryOne();
        self::assertIsArray($account);
        self::assertSame('active', $account['status']);
        self::assertTrue(password_verify($password, $account['password_hash']));
        $identity = new AuthenticatedIdentity($account['id'], $parent['personId'], $this->id(), [], [], 'en-US', 'UTC');
        self::assertSame([$this->learner['id']], array_column($this->parents->context($identity)['children'], 'id'));
        $this->rejection([404, 409], fn() => $this->family->register($input, $client));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM core.accounts WHERE person_id=CAST(:person AS uuid)',
            [':person' => $parent['personId']],
        )->queryScalar());
    }

    public function testAnInvitationCannotReplaceAnExistingCoreAccountsCredentials(): void
    {
        $parent = $this->parent();
        $this->confirmed($parent);
        $invite = $this->invite($parent);
        $client = $this->container->get(ClientContextResolver::class)->resolve(new ServerRequest());
        $this->rejection(409, fn() => $this->family->register(['code' => $invite['code'], 'email' => 'parent-takeover@example.test',
            'password' => 'Changed-through-invitation-123'], $client));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM core.auth_password_credentials WHERE account_id=CAST(:account AS uuid)',
            [':account' => $parent['accountId']],
        )->queryScalar());
        self::assertTrue($this->family->activate($parent['identity'], ['code' => $invite['code']])['activated']);
    }

    public function testParentNotificationsUseAnExplicitAudienceAndExcludeStudentPrivateEvents(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $pending = $this->parent();
        $this->link($pending);
        $assignment = $this->publish(['groupId' => null, 'studentIds' => [$this->learner['id']]]);
        $this->answer($assignment['id'], 'PRIVATE_ANSWER_NOT_A_NOTIFICATION');
        $this->submit($assignment['id']);
        $submitted = $this->detail($assignment['id'])['submission'];
        $this->homework->write('review', $this->teacher, ['version' => $submitted['version'], 'idempotencyKey' => $this->id(),
            'decision' => 'accepted', 'resultStatus' => 'mastered', 'comment' => 'PRIVATE_REVIEW_BODY_NOT_A_NOTIFICATION'], $submitted['id']);
        $lesson = $this->education->write('create_lesson', $this->teacher, ['groupId' => $this->group['id'], 'title' => 'Family schedule',
            'startsAt' => '2026-11-16T10:00:00Z', 'endsAt' => '2026-11-16T11:00:00Z']);
        $this->education->write('update_lesson', $this->teacher, ['groupId' => $this->group['id'], 'title' => 'Updated family schedule',
            'startsAt' => '2026-11-16T10:00:00Z', 'endsAt' => '2026-11-16T11:00:00Z', 'location' => 'QA room'], $lesson['id']);
        $notifications = $this->notifications->listNotifications($parent['identity'], $scope->organizationId, [], $scope->studentId);
        $kinds = array_column($notifications['items'], 'kind');
        self::assertContains('parent_homework_published', $kinds);
        self::assertContains('parent_homework_reviewed', $kinds);
        self::assertContains('parent_schedule_changed', $kinds);
        self::assertNotContains('homework_submitted', $kinds);
        self::assertNotContains('message', $kinds);
        $json = json_encode($notifications, JSON_THROW_ON_ERROR);
        self::assertStringNotContainsString('PRIVATE_ANSWER_NOT_A_NOTIFICATION', $json);
        self::assertStringNotContainsString('PRIVATE_REVIEW_BODY_NOT_A_NOTIFICATION', $json);
        self::assertSame(0, (int) $this->db->createCommand("SELECT count(*) FROM notifications.items WHERE person_id=CAST(:person AS uuid)
            AND kind IN ('parent_homework_published','parent_homework_reviewed','parent_schedule_changed')", [':person' => $pending['personId']])->queryScalar());
        $review = array_values(array_filter($notifications['items'], static fn(array $item): bool => $item['kind'] === 'parent_homework_reviewed'))[0];
        $search = ['q' => 'Homework reviewed', 'searchKinds' => 'parent_homework_reviewed', 'includeTotal' => true];
        $found = $this->notifications->listNotifications($parent['identity'], $scope->organizationId, $search, $scope->studentId);
        self::assertSame([$review['id']], array_column($found['items'], 'id'));
        self::assertSame(1, $found['total']);
        $this->db->createCommand(
            "UPDATE notifications.items SET title = 'Hidden search terms', body = 'Hidden search terms' WHERE id = CAST(:id AS uuid)",
            [':id' => $review['id']],
        )->execute();
        $private = $this->notifications->listNotifications($parent['identity'], $scope->organizationId, ['q' => 'hidden search terms', 'includeTotal' => true], $scope->studentId);
        self::assertSame([], $private['items']);
        self::assertSame(0, $private['total']);
        self::assertNull($review['readAt']);
        $changed = $this->notifications->markRead($parent['identity'], $scope->organizationId, $review['id'], $scope->studentId);
        self::assertTrue($changed['read']);
        self::assertSame($notifications['unreadCount'] - 1, $changed['unreadCount']);
        self::assertIsString($this->db->createCommand('SELECT read_at::text FROM notifications.items WHERE id=CAST(:id AS uuid)', [':id' => $review['id']])->queryScalar());
        $this->block($parent['personId'], 'education.homework', $assignment['id']);
        self::assertSame(0, $this->notifications->listNotifications($parent['identity'], $scope->organizationId, $search, $scope->studentId)['total']);
        self::assertNotContains('parent_homework_reviewed', array_column($this->notifications->listNotifications($parent['identity'], $scope->organizationId, [], $scope->studentId)['items'], 'kind'));
        try {
            $this->notifications->markRead($parent['identity'], $scope->organizationId, $review['id'], $scope->studentId);
            self::fail('Restricted notification was accessible.');
        } catch (HttpError $error) {
            self::assertSame(404, $error->status);
        }
        $this->family->write('revoke', $this->teacher, $this->learner['id'], $parent['personId']);
        try {
            $this->notifications->listNotifications($parent['identity'], $scope->organizationId, [], $scope->studentId);
            self::fail('Revoked guardian could still read the family inbox.');
        } catch (HttpError $error) {
            self::assertContains($error->status, [403, 404]);
        }
    }

    public function testAcceptedFamilyInvitationRestoresOnlyReadHistoryWithoutPendingDeliveries(): void
    {
        $parent = $this->parent();
        $account = $parent['accountId'];
        $org = $this->teacher->organizationId;
        $person = $parent['personId'];
        $email = 'family-' . bin2hex(random_bytes(6)) . '@example.test';
        $this->db->createCommand(
            "INSERT INTO core.auth_identifiers(account_id,identifier_type,value,normalized_value,is_primary,verified_at)
             VALUES(CAST(:account AS uuid),'email',:email,:email,true,now())",
            [':account' => $account, ':email' => $email],
        )->execute();
        $this->db->createCommand(
            "INSERT INTO notifications.preferences(account_id,organization_id,category,in_app,realtime,web_push,email,sound)
             VALUES(CAST(:account AS uuid),CAST(:org AS uuid),'family',true,true,true,true,false)",
            [':account' => $account, ':org' => $org],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO notifications.push_subscriptions(account_id,person_id,organization_id,endpoint)
             VALUES(CAST(:account AS uuid),CAST(:person AS uuid),CAST(:org AS uuid),:endpoint)',
            [':account' => $account, ':person' => $person, ':org' => $org, ':endpoint' => 'https://push.example.test/' . $account],
        )->execute();
        $base = getenv('NOTIFICATIONS_EMAIL_LINK_BASE');
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE=https://platform.test');
        try {
            $this->confirmed($parent);
            $previous = $this->invite($parent);
            $current = $this->invite($parent);
            self::assertSame([], $this->notifications->familyNotices($parent['identity']));
            $this->family->activate($parent['identity'], ['code' => $current['code']]);
        } finally {
            putenv($base === false ? 'NOTIFICATIONS_EMAIL_LINK_BASE' : 'NOTIFICATIONS_EMAIL_LINK_BASE=' . $base);
        }
        $items = $this->db->createCommand(
            "SELECT i.kind, i.event_key, i.read_at, d.outcome, d.closed_at,
                  (SELECT count(*) FROM core.outbox_events e WHERE e.aggregate_id=i.id::text) AS mail,
                  (SELECT count(*) FROM realtime.outbox_events e WHERE e.aggregate_id=i.id::text) AS broadcasts
             FROM notifications.items i
             JOIN notifications.push_deliveries d ON d.notification_id=i.id
             WHERE i.person_id=CAST(:person AS uuid) AND i.account_id=CAST(:account AS uuid) AND category='family'",
            [':person' => $person, ':account' => $account],
        )->queryAll();
        self::assertCount(2, $items);
        self::assertContains('family:invited:' . $current['id'], array_column($items, 'event_key'));
        self::assertNotContains('family:invited:' . $previous['id'], array_column($items, 'event_key'));
        foreach ($items as $item) {
            self::assertNotNull($item['read_at']);
            self::assertNotNull($item['closed_at']);
            self::assertSame('skipped', $item['outcome']);
            self::assertSame(0, (int) $item['mail']);
            self::assertSame(0, (int) $item['broadcasts']);
        }
        self::assertSame(0, $this->notifications->inboxUnreadCount($parent['identity'], $org, $this->learner['id']));
    }

    public function testExistingParentReceivesOnlyThePendingInvitationForAnotherChild(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $child = $this->peer['id'];
        $this->confirmed($parent, $child);
        $this->clock->instant = $this->container->get(ClockInterface::class)->now();
        $email = 'family-' . bin2hex(random_bytes(6)) . '@example.test';
        $this->db->createCommand(
            "INSERT INTO core.auth_identifiers(account_id,identifier_type,value,normalized_value,is_primary,verified_at)
             VALUES(CAST(:account AS uuid),'email',:email,:email,true,now())",
            [':account' => $parent['accountId'], ':email' => $email],
        )->execute();
        $delivery = function (string $invitation) use ($parent): OutboxEvent {
            $notification = $this->db->createCommand(
                'SELECT id::text FROM notifications.items WHERE account_id=CAST(:account AS uuid) AND event_key=:key',
                [':account' => $parent['accountId'], ':key' => 'family:invited:' . $invitation],
            )->queryScalar();
            self::assertIsString($notification);
            return new OutboxEvent(
                1,
                $this->id(),
                'core.notifications',
                'email.send',
                'notification',
                $notification,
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
        };
        $guard = $this->container->get(ProductNotificationEmailGuard::class);
        $previous = $delivery($this->invite($parent, $child)['id']);
        self::assertTrue($guard->allowed($previous, $email));
        $invite = $this->invite($parent, $child);
        $current = $delivery($invite['id']);
        self::assertFalse($guard->allowed($previous, $email));
        self::assertTrue($guard->allowed($current, $email));
        $this->family->activate($parent['identity'], ['code' => $invite['code']]);
        self::assertFalse($guard->allowed($current, $email));
        self::assertContains($current->aggregateId, array_column($this->notifications->familyNotices($parent['identity']), 'id'));
    }

    public function testSharedHomeworkAndScheduleKeepDistinctChildKeysAndRejectDuplicateNotifications(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $this->confirmed($parent, $this->peer['id']);
        $this->family->activate($parent['identity'], ['code' => $this->invite($parent, $this->peer['id'])['code']]);
        $assignment = $this->publish();
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Both siblings',
            'startsAt' => '2026-11-16T10:00:00Z', 'endsAt' => '2026-11-16T11:00:00Z',
        ]);
        $notices = $this->container->get(ParentNotifications::class);
        for ($repeat = 0; $repeat < 2; ++$repeat) {
            $notices->homework($this->teacher, 'published', $assignment);
            $notices->schedule($this->teacher, $lesson, [$this->learner['id'], $this->peer['id']]);
        }
        foreach ([$this->learner, $this->peer] as $child) {
            $inbox = $this->notifications->listNotifications($parent['identity'], $this->teacher->organizationId, [], $child['id']);
            $kinds = array_count_values(array_column($inbox['items'], 'kind'));
            self::assertSame(1, $kinds['parent_homework_published']);
            self::assertSame(1, $kinds['parent_schedule_changed']);
            self::assertNotContains(false, array_column($inbox['items'], 'resourceAvailable'));
            self::assertSame([$child['id']], array_values(array_unique(array_column($inbox['items'], 'parentStudentId'))));
            $student = $this->notifications->listNotifications($child['identity'], $this->teacher->organizationId, ['category' => 'schedule']);
            self::assertEqualsCanonicalizing(['schedule_created', 'schedule_changed'], array_column($student['items'], 'kind'));
        }
    }

    public function testLifecycleNoticesRetainOnlyTheRevocationAndRequireAnActiveMembership(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $identity = $parent['identity'];
        $org = $this->teacher->organizationId;
        $before = $this->parents->context($identity)['notices'];
        self::assertContains('parent_family_confirmed', array_column($before, 'kind'));
        self::assertContains('parent_family_invited', array_column($before, 'kind'));
        $this->family->write('revoke', $this->teacher, $this->learner['id'], $parent['personId']);
        $revoked = $this->parents->context($identity);
        self::assertSame([], $revoked['children']);
        self::assertSame(['parent_family_revoked'], array_column($revoked['notices'], 'kind'));
        self::assertEqualsCanonicalizing(['id', 'kind', 'createdAt', 'readAt'], array_keys($revoked['notices'][0]));
        self::assertSame([], $this->access->context($identity)['organizations']);

        $this->db->createCommand(
            "UPDATE core.organization_memberships SET status='left', left_at=now()
             WHERE organization_id=CAST(:org AS uuid) AND person_id=CAST(:person AS uuid) AND status='active'",
            [':org' => $org, ':person' => $parent['personId']],
        )->execute();
        self::assertSame([], $this->parents->context($identity)['notices']);
        self::assertSame([], $this->notifications->familyNotices($identity));
    }

    public function testStudentAndParentContextsFollowIndependentProcessingRestrictions(): void
    {
        $parent = $this->peer;
        $this->activate($parent);
        $identity = $parent['identity'];
        $org = $this->teacher->organizationId;
        $roles = $this->access->context($identity)['organizations'][0];
        self::assertTrue($roles['student']);
        self::assertTrue($roles['parent']);
        $this->block($parent['personId'], 'education.family', $this->learner['id']);
        $studentOnly = $this->access->context($identity)['organizations'][0];
        self::assertTrue($studentOnly['student']);
        self::assertFalse($studentOnly['parent']);
        self::assertSame([], $this->parents->context($identity)['notices']);
        self::assertSame([], $this->parents->context($identity)['children']);
        self::assertSame($this->peer['id'], $this->access->studentScope($identity, $org, 'education.student.use')->studentId);
        $this->block($parent['personId'], 'education.student', $this->peer['id']);
        self::assertSame([], $this->access->context($identity)['organizations']);
        $this->rejection(403, fn() => $this->access->studentScope($identity, $org, 'education.student.use'));
    }

    public function testParentWithoutNotificationGrantRetainsTheChildAndHasNoNoticesOrUnreadCount(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $identity = $parent['identity'];
        $scope = $this->scopeFor($parent);
        self::assertNotEmpty($this->parents->context($identity)['notices']);
        $role = $this->db->createCommand(
            "INSERT INTO core.roles(code,name) VALUES(:code,'Family access without inbox') RETURNING id::text",
            [':code' => 'education.qa.parent.' . bin2hex(random_bytes(6))],
        )->queryScalar();
        $this->db->createCommand(
            "INSERT INTO core.role_permissions(role_id,permission_id) SELECT CAST(:role AS uuid),id
             FROM core.permissions WHERE code IN ('education.access','education.parent.use')",
            [':role' => $role],
        )->execute();
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id=CAST(:account AS uuid)', [':account' => $parent['accountId']])->execute();
        $this->db->createCommand(
            'INSERT INTO core.account_roles(account_id,role_id) VALUES(CAST(:account AS uuid),CAST(:role AS uuid))',
            [':account' => $parent['accountId'], ':role' => $role],
        )->execute();
        $context = $this->parents->context($identity);
        self::assertSame([$scope->studentId], array_column($context['children'], 'id'));
        self::assertSame([], $context['notices']);
        self::assertSame([], $this->notifications->familyNotices($identity));
        self::assertSame(0, $this->parents->read('home', $scope)['unreadCount']);
        $assignment = $this->publish(['groupId' => null, 'studentIds' => [$scope->studentId]]);
        self::assertSame(0, (int) $this->db->createCommand(
            "SELECT count(*) FROM notifications.items WHERE person_id=CAST(:person AS uuid)
             AND resource_id=CAST(:assignment AS uuid) AND kind='parent_homework_published'",
            [':person' => $parent['personId'], ':assignment' => $assignment['id']],
        )->queryScalar());
    }

    public function testLockedOrMismatchedAccountsCannotReuseStoredEducationScopes(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $mismatch = new AuthenticatedIdentity($parent['accountId'], $this->peer['personId'], $this->id(), [], [], 'en-US', 'UTC');
        $this->rejection(403, fn() => $this->access->context($mismatch));
        $this->rejection(403, fn() => $this->parents->context($mismatch));
        $this->db->createCommand(
            "UPDATE core.accounts SET locked_until=now()+interval '1 hour' WHERE id IN (CAST(:parent AS uuid),CAST(:teacher AS uuid))",
            [':parent' => $parent['accountId'], ':teacher' => $this->teacher->accountId],
        )->execute();
        $this->rejection(403, fn() => $this->parents->read('home', $scope));
        $this->rejection(403, fn() => $this->parents->context($parent['identity']));
        $this->rejection(403, fn() => $this->family->candidates($this->teacher));
        $this->rejection(403, fn() => $this->family->history($this->teacher, $this->learner['id']));
        self::assertSame([], $this->notifications->familyNotices($parent['identity']));
    }

    public function testRestrictedScheduleAndHomeworkRecipientEventsDisappearFromAllInboxOperations(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $assignment = $this->publish(['groupId' => null, 'studentIds' => [$scope->studentId]]);
        $lesson = $this->education->write('create_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Family visibility',
            'startsAt' => '2026-11-16T10:00:00Z', 'endsAt' => '2026-11-16T11:00:00Z',
        ]);
        $this->notifications->notify(
            organizationId: $scope->organizationId,
            personId: $scope->personId,
            request: new NotificationRequest(
                category: 'homework',
                kind: 'parent_homework_recipient_added',
                title: 'Added to homework',
                resourceType: 'homework',
                resourceId: $assignment['id'],
                parentStudentId: $scope->studentId,
                accountId: $scope->accountId,
            ),
        );
        $inbox = fn() => $this->notifications->listNotifications($parent['identity'], $scope->organizationId, ['includeTotal' => true], $scope->studentId);
        $before = $inbox();
        $all = array_column($before['items'], null, 'kind');
        self::assertArrayHasKey('parent_schedule_created', $all);
        self::assertArrayHasKey('parent_homework_recipient_added', $all);
        $this->block($scope->studentPersonId, 'education.lesson', $lesson['id']);
        $this->block($scope->personId, 'education.homework', $assignment['id']);
        $after = $inbox();
        $blocked = ['parent_schedule_created', 'parent_homework_recipient_added', 'parent_homework_published'];
        self::assertSame($before['total'] - count($blocked), $after['total']);
        self::assertSame($before['unreadCount'] - count($blocked), $after['unreadCount']);
        self::assertSame($after['unreadCount'], $this->notifications->inboxUnreadCount($parent['identity'], $scope->organizationId, $scope->studentId));
        foreach ($blocked as $kind) {
            self::assertNotContains($kind, array_column($after['items'], 'kind'));
            try {
                $this->notifications->markRead($parent['identity'], $scope->organizationId, $all[$kind]['id'], $scope->studentId);
                self::fail('A restricted family event was marked read.');
            } catch (HttpError $error) {
                self::assertSame(404, $error->status);
            }
        }
        $this->education->write('update_lesson', $this->teacher, [
            'groupId' => $this->group['id'], 'title' => 'Blocked change',
            'startsAt' => '2026-11-16T10:00:00Z', 'endsAt' => '2026-11-16T11:00:00Z', 'location' => 'QA room',
        ], $lesson['id']);
        self::assertSame(0, (int) $this->db->createCommand(
            "SELECT count(*) FROM notifications.items WHERE person_id=CAST(:person AS uuid)
             AND resource_id=CAST(:lesson AS uuid) AND kind='parent_schedule_changed'",
            [':person' => $scope->personId, ':lesson' => $lesson['id']],
        )->queryScalar());
    }

    public function testGuardianProcessingRestrictionImmediatelyBlocksAPreviouslyResolvedScope(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $this->block($parent['personId']);
        $this->rejection(403, fn() => $this->parents->read('home', $scope));
        $this->rejection(403, fn() => $this->parents->context($parent['identity']));
    }

    public function testChildProcessingRestrictionHidesOnlyTheRestrictedChild(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $this->confirmed($parent, $this->peer['id']);
        $scope = $this->scopeFor($parent);
        $this->block($this->learner['personId']);
        $this->rejection([403, 404], fn() => $this->parents->read('home', $scope));
        self::assertSame([$this->peer['id']], array_column($this->parents->context($parent['identity'])['children'], 'id'));
        self::assertSame($this->peer['id'], $this->scopeFor($parent, $this->peer['id'])->studentId);
    }

    public function testLinkedMediaFollowsTheSameStudentAndParentRulesAsHomeworkDownloads(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $organization = $this->teacher->organizationId;
        $assignment = $this->publish();
        $recipient = $this->detail($assignment['id'])['recipient']['id'];
        $material = $this->id();
        $answer = $this->id();
        $this->db->createCommand(
            "INSERT INTO education.homework_files
                (organization_id, assignment_id, recipient_id, owner_person_id, purpose, name, mime, size_bytes, sha256, storage_key)
             VALUES (:org::uuid, :assignment::uuid, NULL, :teacher::uuid, 'material', 'question.png', 'image/png', 1, :hash, :material::uuid),
                    (:org::uuid, :assignment::uuid, :recipient::uuid, :student::uuid, 'submission', 'answer.png', 'image/png', 1, :hash, :answer::uuid)",
            [
                ':org' => $organization, ':assignment' => $assignment['id'], ':recipient' => $recipient,
                ':teacher' => $this->teacher->personId, ':student' => $this->learner['personId'],
                ':hash' => hash('sha256', 'x'), ':material' => $material, ':answer' => $answer,
            ],
        )->execute();

        $authorization = $this->container->get(MediaAccessAuthorizer::class);
        $materialId = $this->id();
        $answerId = $this->id();
        $student = new MediaScope($organization, $this->learner['identity']);
        $peer = new MediaScope($organization, $this->peer['identity']);
        $guardian = new MediaScope($organization, $parent['identity']);
        $files = [$materialId => $material, $answerId => $answer];
        $studentFiles = $authorization->readableAssets($student, $files);
        self::assertTrue($studentFiles[$materialId]);
        self::assertTrue($studentFiles[$answerId]);
        self::assertArrayNotHasKey($answerId, $authorization->readableAssets($peer, $files));
        $parentFiles = $authorization->readableAssets($guardian, $files);
        self::assertTrue($parentFiles[$materialId]);
        self::assertArrayNotHasKey($answerId, $parentFiles);

        $this->block($parent['personId'], 'education.homework', $assignment['id']);
        self::assertArrayNotHasKey($materialId, $authorization->readableAssets($guardian, $files));
        self::assertTrue($authorization->readableAssets($student, $files)[$materialId]);
    }

    public function testAResourceProcessingBlockRemovesHomeworkWithoutRemovingTheChild(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $assignment = $this->publish();
        $scope = $this->scopeFor($parent);
        self::assertSame([$assignment['id']], array_column($this->parents->read('homework', $scope)['items'], 'id'));
        $this->block($parent['personId'], 'education.homework', $assignment['id']);
        self::assertSame([], $this->parents->read('homework', $scope)['items']);
        self::assertSame([$this->learner['id']], array_column($this->parents->context($parent['identity'])['children'], 'id'));
    }

    public function testTrashedHomeworkIsHiddenFromFamilyViewsAndMaterialDownloadsUntilRestore(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $draft = $this->draft();
        $id = $draft['id'];
        $file = $this->db->createCommand(
            "INSERT INTO education.homework_files
                (organization_id, assignment_id, owner_person_id, purpose, name, mime, size_bytes, sha256, storage_key)
             VALUES (:org::uuid, :assignment::uuid, :teacher::uuid, 'material', 'question.png', 'image/png', 1, :hash, uuidv7())
             RETURNING id::text",
            [':org' => $scope->organizationId, ':assignment' => $id, ':teacher' => $this->teacher->personId, ':hash' => hash('sha256', 'x')],
        )->queryScalar();
        $assignment = $draft;
        foreach (['publish', 'close', 'archive'] as $operation) {
            $assignment = $this->homework->write($operation, $this->teacher, ['version' => $assignment['version']], $id)['assignment'];
        }
        self::assertSame($file, $this->parents->homeworkMaterialForDownload($scope, $file)['id']);
        $teacher = $this->teacher->identity();
        $trash = $this->container->get(WorkspaceTrashService::class);
        $removed = $trash->moveToTrash($teacher, $scope->organizationId, 'education.homework', $id);
        self::assertSame([], $this->parents->read('homework', $scope)['items']);
        $period = ['from' => gmdate('Y-m-d', time() - 86400), 'to' => gmdate('Y-m-d', time() + 86400)];
        self::assertSame(0, $this->parents->read('progress', $scope, $period)['homework']['total']);
        $this->rejection(404, fn() => $this->parents->homeworkMaterialForDownload($scope, $file));
        $trash->restore($teacher, $scope->organizationId, $removed['id']);
        self::assertSame([$id], array_column($this->parents->read('homework', $scope)['items'], 'id'));
        self::assertSame($file, $this->parents->homeworkMaterialForDownload($scope, $file)['id']);
    }

    public function testDisabledAccountAndRevokedTeacherRoleCannotReuseOldScopes(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $scope = $this->scopeFor($parent);
        $this->db->createCommand('UPDATE core.accounts SET disabled_at=now() WHERE id=CAST(:id AS uuid)', [':id' => $parent['accountId']])->execute();
        $this->rejection([403, 404], fn() => $this->parents->read('home', $scope));
        $this->db->createCommand('DELETE FROM core.account_roles WHERE account_id=CAST(:id AS uuid)', [':id' => $this->teacher->accountId])->execute();
        $this->rejection([403, 404], fn() => $this->family->history($this->teacher, $this->learner['id']));
        $this->rejection([403, 404], fn() => $this->family->write('revoke', $this->teacher, $this->learner['id'], $parent['personId']));
    }

    public function testPrivateHomeworkRowsDoNotHideTheNextPageOrDuplicateVisibleItems(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        for ($index = 0; $index < 53; $index++) {
            $this->publish(['groupId' => null, 'studentIds' => [$this->learner['id']], 'title' => 'Page ' . $index]);
        }
        $scope = $this->scopeFor($parent);
        $unrestricted = $this->parents->read('homework', $scope);
        $this->block($parent['personId'], 'education.homework', $unrestricted['items'][0]['id']);
        $this->block($parent['personId'], 'education.homework', $unrestricted['items'][1]['id']);
        $first = $this->parents->read('homework', $scope);
        self::assertCount(48, $first['items']);
        self::assertSame(50, $first['nextOffset']);
        $second = $this->parents->read('homework', $scope, ['offset' => (string) $first['nextOffset']]);
        self::assertCount(3, $second['items']);
        self::assertNull($second['nextOffset']);
        self::assertSame([], array_values(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id'))));
    }

    public function testPrivateDiaryRowsPreserveTheRawPageBoundary(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $start = new \DateTimeImmutable('2026-11-01T10:00:00Z');
        for ($index = 0; $index < 53; $index++) {
            $instant = $start->modify('+' . $index . ' hours');
            $this->education->write('create_lesson', $this->teacher, [
                'groupId' => $this->group['id'], 'title' => 'Diary page ' . $index,
                'startsAt' => $instant->format(DATE_ATOM), 'endsAt' => $instant->modify('+30 minutes')->format(DATE_ATOM),
            ]);
        }
        $scope = $this->scopeFor($parent);
        $period = ['from' => '2026-11-01', 'to' => '2026-11-30'];
        $unrestricted = $this->parents->read('diary', $scope, $period);
        $this->block($parent['personId'], 'education.lesson', $unrestricted['items'][0]['id']);
        $this->block($parent['personId'], 'education.lesson', $unrestricted['items'][1]['id']);
        $first = $this->parents->read('diary', $scope, $period);
        self::assertCount(48, $first['items']);
        self::assertSame(50, $first['nextOffset']);
        $second = $this->parents->read('diary', $scope, [...$period, 'offset' => (string) $first['nextOffset']]);
        self::assertCount(3, $second['items']);
        self::assertNull($second['nextOffset']);
        self::assertSame([], array_values(array_intersect(array_column($first['items'], 'id'), array_column($second['items'], 'id'))));
    }

    private function block(string $person, ?string $resourceType = null, ?string $resourceId = null): void
    {
        $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks
            (subject_person_id,scope_type,resource_type,resource_id,reason_code,created_by_account_id,started_at)
            VALUES(CAST(:person AS uuid),:scope,:type,CAST(:resource AS uuid),'subject_request',CAST(:actor AS uuid),now()-interval '1 minute')",
            [':person' => $person, ':scope' => $resourceType === null ? 'subject' : 'resource', ':type' => $resourceType,
                ':resource' => $resourceId, ':actor' => $this->teacher->accountId],
        )->execute();
    }

    private function parent(bool $withAccount = true): array
    {
        $person = (string) $this->db->createCommand("INSERT INTO core.persons(given_name,family_name) VALUES('Fictional parent','QA') RETURNING id::text")->queryScalar();
        $this->addMembership($person, $this->teacher->organizationId);
        if (!$withAccount) {
            return ['personId' => $person, 'accountId' => null, 'identity' => null];
        }
        $account = (string) $this->db->createCommand("INSERT INTO core.accounts(person_id,account_type,status,label) VALUES(CAST(:person AS uuid),'human','active','Parent QA') RETURNING id::text", [':person' => $person])->queryScalar();
        return ['personId' => $person, 'accountId' => $account, 'identity' => new AuthenticatedIdentity($account, $person, $this->id(), [], [], 'en-US', 'UTC')];
    }

    private function addMembership(string $person, string $organization): void
    {
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships(organization_id,person_id) VALUES(CAST(:org AS uuid),CAST(:person AS uuid)) ON CONFLICT DO NOTHING',
            [':org' => $organization, ':person' => $person],
        )->execute();
    }

    private function link(array $parent, ?string $student = null, ?Scope $teacher = null): array
    {
        return $this->family->write(
            'add',
            $teacher ?? $this->teacher,
            $student ?? $this->learner['id'],
            null,
            ['personId' => $parent['personId'], 'relationship' => 'guardian'],
        );
    }

    private function grantConfirmation(Scope $teacher): void
    {
        $role = (string) $this->db->createCommand(
            "INSERT INTO core.roles(code,name) VALUES(:code,'QA family verifier') RETURNING id::text",
            [':code' => 'education.qa.family.' . bin2hex(random_bytes(8))],
        )->queryScalar();
        self::assertSame(1, $this->db->createCommand(
            'INSERT INTO core.role_permissions(role_id,permission_id) SELECT CAST(:role AS uuid),id FROM core.permissions WHERE code=:permission',
            [':role' => $role, ':permission' => 'education.family.confirm'],
        )->execute());
        $this->db->createCommand(
            'INSERT INTO core.account_roles(account_id,role_id) VALUES(CAST(:account AS uuid),CAST(:role AS uuid))',
            [':account' => $teacher->accountId, ':role' => $role],
        )->execute();
    }

    public function testTwoChildContactsReopenOnlyTheirOwnTeacherConversation(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $student = $this->learner['id'];
        $sibling = $this->peer['id'];
        $this->confirmed($parent, $sibling);
        $identity = $parent['identity'];
        $this->family->activate($identity, ['code' => $this->invite($parent, $sibling)['code']]);
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $chat = $this->container->get(ChatService::class);
        $firstPage = $chat->contacts($identity, $org, null, ['limit' => 1]);
        $secondPage = $chat->contacts($identity, $org, null, ['limit' => 1, 'offset' => 1]);
        self::assertTrue($firstPage['hasMore']);
        self::assertFalse($secondPage['hasMore']);
        $contacts = [...$firstPage['items'], ...$secondPage['items']];
        self::assertSame([$teacher->personId, $teacher->personId], array_column($contacts, 'personId'));
        self::assertEqualsCanonicalizing([$student, $sibling], array_column($contacts, 'contextId'));
        self::assertSame(['student', 'student'], array_column($contacts, 'contextType'));
        self::assertSame([$sibling], array_column($chat->contacts($identity, $org, 'Peer')['items'], 'contextId'));
        $reverse = array_filter($chat->contacts($teacher, $org)['items'], static fn(array $item): bool => $item['personId'] === $parent['personId']);
        self::assertEqualsCanonicalizing([$student, $sibling], array_column($reverse, 'contextId'));

        $select = fn(string $id, ?string $key = null): array => $chat->createRoom($identity, $org, [
            'roomType' => 'context', 'contextType' => 'student', 'contextId' => $id,
            'recipientPersonId' => $teacher->personId, 'clientKey' => $key ?? $this->id(),
        ]);
        $key = $this->id();
        $first = $select($student, $key);
        self::assertSame($first['id'], $select($student, $key)['id']);
        $this->accessDenied(fn() => $select($sibling, $key));
        $second = $select($sibling);
        self::assertNotSame($first['id'], $second['id']);
        self::assertSame($first['id'], $select($student)['id']);
        self::assertSame($second['id'], $chat->createRoom($teacher, $org, [
            'roomType' => 'context', 'contextType' => 'student', 'contextId' => $sibling, 'recipientPersonId' => $parent['personId'],
        ])['id']);
        $this->accessDenied(fn() => $chat->getRoom($identity, $org, $first['id'], ['contextType' => 'student', 'contextId' => $sibling]));
        $this->accessDenied(fn() => $chat->createRoom($identity, $org, ['recipientPersonId' => $teacher->personId]));
        $this->block($parent['personId'], 'education.family', $student);
        self::assertSame([$sibling], array_column($chat->contacts($identity, $org)['items'], 'contextId'));
        self::assertSame([$second['id']], array_column($chat->listRooms($identity, $org)['items'], 'id'));
        self::assertSame($second['id'], $chat->getRoom($identity, $org, $second['id'])['id']);
        $this->accessDenied(fn() => $select($student));
        $this->accessDenied(fn() => $chat->listMessages($identity, $org, $first['id']));
    }

    public function testChatAndNotificationSwitchesAreIndependentAndPreserveSavedHistoryWithoutEducation(): void
    {
        $modules = $this->container->get(ModuleRepository::class);
        $modules->setEnabled('education', false);
        $chat = $this->container->get(ChatService::class);
        $realtime = $this->container->get(RealtimeService::class);
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $peer = $this->peer['identity'];
        $person = $this->peer['personId'];
        $room = $chat->createRoom($teacher, $org, ['roomType' => 'direct', 'recipientPersonId' => $person])['id'];
        $start = $realtime->latestSeq($org);
        $message = $chat->sendMessage($teacher, $org, $room, ['body' => 'Original message']);
        $chat->saveDraft($peer, $org, $room, ['draftText' => 'Private reply']);
        $other = $this->notifications->notify($org, $person, new NotificationRequest('system', 'fixture', 'Other notice'));
        self::assertIsArray($other);
        $inbox = fn() => $this->notifications->listNotifications($peer, $org, ['includeTotal' => true]);
        $history = fn() => $realtime->sinceSeq($peer->accountId, $person, $org, 'user:' . $person, $start);
        $before = $inbox();
        self::assertSame(2, $before['unreadCount']);
        $notices = array_column($before['items'], 'id', 'category');
        self::assertArrayHasKey('message', $notices);
        self::assertContains('chat.draft.updated', array_column($history(), 'eventType'));

        $modules->setEnabled('chat', false);
        $this->accessDenied(fn() => $chat->myOrganizations($peer));
        $this->accessDenied(fn() => $chat->listMessages($peer, $org, $room));
        $this->accessDenied(fn() => $chat->sendMessage($teacher, $org, $room, ['body' => 'Unavailable']));
        $this->accessDenied(fn() => $realtime->sinceSeq($peer->accountId, $person, $org, 'room:' . $room, 0));
        $this->accessDenied(fn() => $this->notifications->markRead($peer, $org, $notices['message']));
        self::assertSame([$other['id']], array_column($inbox()['items'], 'id'));
        self::assertSame(1, $this->notifications->inboxUnreadCount($peer, $org));
        $visible = $history();
        self::assertSame(['notification.created'], array_column($visible, 'eventType'));
        self::assertSame('system', $visible[0]['payload']['category']);

        $modules->setEnabled('chat', true);
        $modules->setEnabled('notifications', false);
        $this->accessDenied($inbox);
        $this->accessDenied(fn() => $this->notifications->preferences($peer, $org));
        $this->accessDenied(fn() => $this->notifications->markRead($peer, $org, $other['id']));
        self::assertNull($this->notifications->notify($org, $person, new NotificationRequest('system', 'fixture', 'Unavailable')));
        self::assertSame(0, $this->notifications->unreadCount($org, $person, $peer->accountId));
        self::assertSame($message['id'], $chat->listMessages($peer, $org, $room)['items'][0]['id']);
        $next = $chat->sendMessage($teacher, $org, $room, ['body' => 'Independent chat']);
        self::assertTrue($chat->markRead($peer, $org, $room, $next['id'])['read']);
        $types = array_column($history(), 'eventType');
        self::assertContains('chat.draft.updated', $types);
        self::assertNotContains('notification.created', $types);
        self::assertNotContains('notifications.updated', $types);

        $modules->setEnabled('notifications', true);
        $restored = $inbox();
        self::assertEqualsCanonicalizing(array_values($notices), array_column($restored['items'], 'id'));
        self::assertSame(2, $restored['unreadCount']);
        self::assertSame(2, count(array_keys(array_column($history(), 'eventType'), 'notification.created', true)));
    }

    public function testEducationAndActivityModuleSwitchesPreserveOnlyAvailableAssignmentScopes(): void
    {
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $student = $this->learner['identity'];
        $engine = $this->container->get(ActivityEngineService::class);
        $authorizer = $this->container->get(RealtimeChannelAuthorizerInterface::class);
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Independent assignments', 'visibility' => 'private', 'publish' => true,
        ]);
        $group = ['targetType' => 'group', 'targetId' => $this->group['id']];
        $groupAssignment = $engine->assignActivity($teacher, $org, $activity['id'], $group);
        $personal = $engine->assignActivity($teacher, $org, $activity['id'], [
            'targetType' => 'person', 'targetId' => $this->learner['personId'],
        ]);
        $assignments = fn() => array_column($engine->listAssignments($student, $org, ['activityId' => $activity['id']])['items'], 'id');
        $notices = fn() => array_column($this->notifications->listNotifications($student, $org, ['category' => 'activity'])['items'], 'resourceId');
        $subscribed = fn() => $authorizer->canSubscribe($student->accountId, $this->learner['personId'], $org, 'activity:' . $activity['id']);
        $both = [$groupAssignment['id'], $personal['id']];
        self::assertEqualsCanonicalizing($both, $assignments());
        self::assertEqualsCanonicalizing($both, $notices());
        self::assertTrue($subscribed());

        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='education'")->execute();
        self::assertSame([$personal['id']], $assignments());
        self::assertSame([$personal['id']], $notices());
        self::assertTrue($subscribed());
        $this->accessDenied(fn() => $engine->assignActivity($teacher, $org, $activity['id'], $group));

        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='activity'")->execute();
        $this->accessDenied($assignments);
        self::assertSame([], $notices());
        self::assertFalse($subscribed());
        $this->db->createCommand(
            "UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code IN ('education','activity')",
        )->execute();
        self::assertEqualsCanonicalizing($both, $assignments());
        self::assertEqualsCanonicalizing($both, $notices());
    }

    public function testActivityGroupAssignmentsUseActiveStudentAccountsAndFilterBeforeThePageLimit(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $engine = $this->container->get(ActivityEngineService::class);
        $policy = $this->container->get(ActivityDomainPolicyInterface::class);
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Group practice', 'visibility' => 'private', 'publish' => true,
        ]);
        $group = $this->group['id'];
        $assigned = $engine->assignActivity($teacher, $org, $activity['id'], ['targetType' => 'group', 'targetId' => $group]);
        $recipients = fn() => $policy->resolveAssignmentRecipients($org, 'group', $group, $this->teacher->personId);
        $assignments = fn(array $actor) => array_column($engine->listAssignments(
            $actor['identity'],
            $org,
            ['activityId' => $activity['id']],
        )['items'], 'id');
        $notices = fn(array $actor) => array_column($this->notifications->listNotifications(
            $actor['identity'],
            $org,
            ['category' => 'activity'],
        )['items'], 'resourceId');
        self::assertEqualsCanonicalizing([$this->learner['personId'], $this->peer['personId']], $recipients());
        self::assertSame([$assigned['id']], $notices($this->learner));
        self::assertSame([$assigned['id']], $notices($this->peer));
        self::assertSame([], $notices($parent));
        self::assertSame([$assigned['id']], $assignments($parent));
        self::assertFalse($policy->isAssignmentRecipient($parent['identity'], $org, $assigned));

        $this->db->createCommand(
            "INSERT INTO activity.assignments(organization_id,activity_id,version_id,assigned_by_person_id,target_type,target_id,status,created_at)
             SELECT organization_id,activity_id,version_id,assigned_by_person_id,'person',CAST(:peer AS uuid),'ACTIVE',
                    created_at + n * interval '1 second'
             FROM activity.assignments CROSS JOIN generate_series(1,301) n WHERE id=CAST(:id AS uuid)",
            [':peer' => $this->peer['personId'], ':id' => $assigned['id']],
        )->execute();
        self::assertSame([$assigned['id']], $assignments($this->learner));
        self::assertSame([$assigned['id']], $assignments($parent));
        self::assertCount(100, $assignments($this->peer));

        $this->block($this->learner['personId'], 'education.group', $group);
        self::assertSame([], $assignments($this->learner));
        self::assertSame([], $assignments($parent));
        self::assertSame([], $notices($this->learner));
        self::assertSame([$assigned['id']], $notices($this->peer));
        self::assertSame([$this->peer['personId']], $recipients());
        self::assertFalse($policy->isAssignmentRecipient($this->learner['identity'], $org, $assigned));
        self::assertTrue($policy->isAssignmentRecipient($this->peer['identity'], $org, $assigned));

        self::assertSame(1, $this->db->createCommand(
            'DELETE FROM education.student_accounts WHERE student_id=CAST(:student AS uuid) AND organization_id=CAST(:org AS uuid)',
            [':student' => $this->peer['id'], ':org' => $org],
        )->execute());
        self::assertSame([], $recipients());
        self::assertSame([], $notices($this->peer));
        self::assertFalse($policy->isAssignmentRecipient($this->peer['identity'], $org, $assigned));
        self::assertCount(100, $assignments($this->peer));
    }

    public function testParentActivityAnalyticsAndAttemptsRespectEachSideOfTheFamilyRestriction(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $org = $this->teacher->organizationId;
        $engine = $this->container->get(ActivityEngineService::class);
        $attempts = [];
        for ($i = 0; $i < 2; ++$i) {
            $typing = $this->education->write(
                'student_start_attempt',
                $this->learner['scope'],
                ['language' => 'en', 'timeLimitSeconds' => 15],
                'platform-typing',
            );
            $attempts[] = $typing['attempt']['id'];
            $this->education->write('student_finish_attempt', $this->learner['scope'], [
                'typed' => substr($typing['exercise']['text'], 0, 25), 'elapsedSeconds' => 15,
            ], $typing['attempt']['id']);
        }
        $analytics = fn() => $engine->analytics($parent['identity'], $org, [
            'personId' => $this->learner['personId'], 'pluginCode' => 'platform-typing',
        ]);
        $attempt = fn(string $id) => $engine->getAttempt($parent['identity'], $org, $id);
        self::assertSame(2, $analytics()['summary']['totalAttempts']);
        $released = fn() => array_values(array_filter(
            $this->notifications->listNotifications($parent['identity'], $org, [], $this->learner['id'])['items'],
            static fn(array $row): bool => $row['kind'] === 'parent_activity_finished',
        ));
        self::assertEqualsCanonicalizing($attempts, array_column($released(), 'resourceId'));
        self::assertSame([true, true], array_column($released(), 'resourceAvailable'));
        self::assertSame($attempts[0], $attempt($attempts[0])['id']);
        $this->block($parent['personId'], 'education.attempt', $attempts[0]);
        $this->accessDenied(fn() => $attempt($attempts[0]));
        self::assertSame([$attempts[1]], array_column($released(), 'resourceId'));
        $filtered = $analytics();
        self::assertSame(1, $filtered['summary']['totalAttempts']);
        self::assertSame([$attempts[1]], array_column($filtered['recentAttempts'], 'id'));
        self::assertSame($attempts[1], $attempt($attempts[1])['id']);
        self::assertSame(2, $engine->analytics($this->learner['identity'], $org, [
            'pluginCode' => 'platform-typing',
        ])['summary']['totalAttempts']);
        $this->block($this->learner['personId'], 'education.attempt', $attempts[1]);
        $this->accessDenied(fn() => $attempt($attempts[1]));
        self::assertSame([], $released());
        self::assertSame(0, $analytics()['summary']['totalAttempts']);
        self::assertSame([], $analytics()['recentAttempts']);
        $this->block($parent['personId'], 'education.family', $this->learner['id']);
        $this->accessDenied($analytics);
    }

    public function testRoomActivityNoticesAndReplayFollowCurrentFamilyAccess(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $identity = $parent['identity'];
        $person = $parent['personId'];
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $chat = $this->container->get(ChatService::class);
        $room = $chat->createRoom($identity, $org, [
            'roomType' => 'context', 'contextType' => 'student', 'contextId' => $this->learner['id'],
            'recipientPersonId' => $teacher->personId,
        ])['id'];
        $engine = $this->container->get(ActivityEngineService::class);
        $activity = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Private family activity', 'visibility' => 'private', 'publish' => true,
        ]);
        $assigned = $engine->assignActivity($teacher, $org, $activity['id'], ['targetType' => 'room', 'targetId' => $room]);
        $inbox = fn() => $this->notifications->listNotifications($identity, $org, ['category' => 'activity', 'includeTotal' => true]);
        $before = $inbox();
        self::assertSame(1, $before['total']);
        self::assertSame(1, $before['unreadCount']);
        $notice = $before['items'][0];
        self::assertSame('activity_assigned', $notice['kind']);
        self::assertSame($assigned['id'], $notice['resourceId']);
        self::assertTrue($notice['resourceAvailable']);
        self::assertNull($notice['roomId']);
        self::assertSame('/activities/' . $activity['id'] . '/run?assignmentId=' . $assigned['id'], $notice['resourcePath']);

        $address = 'assignment-' . bin2hex(random_bytes(6)) . '@example.test';
        $this->db->createCommand(
            "INSERT INTO core.auth_identifiers(account_id,identifier_type,value,normalized_value,is_primary,verified_at)
             VALUES(CAST(:account AS uuid),'email',:address,:address,true,now())",
            [':account' => $identity->accountId, ':address' => $address],
        )->execute();
        $email = new OutboxEvent(
            1,
            $this->id(),
            'core.notifications',
            'email.send',
            'notification',
            $notice['id'],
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
        $guard = $this->container->get(ProductNotificationEmailGuard::class);
        self::assertTrue($guard->allowed($email, $address));
        self::assertFalse($guard->allowed($email, 'other@example.test'));
        $modules = $this->container->get(ModuleRepository::class);
        $modules->setEnabled('notifications', false);
        self::assertFalse($guard->allowed($email, $address));
        $modules->setEnabled('notifications', true);
        self::assertTrue($guard->allowed($email, $address));

        $realtime = $this->container->get(RealtimeService::class);
        $channel = 'user:' . $person;
        $history = fn(int $since, int $limit) => $realtime->sinceSeq($identity->accountId, $person, $org, $channel, $since, $limit);
        $events = array_values(array_filter($history(0, 100), static fn(array $e): bool => $e['eventType'] === 'activity.assigned'));
        self::assertCount(1, $events);
        self::assertSame($assigned['id'], $events[0]['payload']['assignmentId']);
        $cursor = $events[0]['seq'] - 1;
        $other = $this->notifications->notify($org, $person, new NotificationRequest('activity', 'achievement_unlocked', 'Unrelated achievement'));
        self::assertNotNull($other);
        self::assertSame(['activity.assigned'], array_column($history($cursor, 1), 'eventType'));

        $this->block($person, 'education.family', $this->learner['id']);
        self::assertFalse($guard->allowed($email, $address));
        $after = $inbox();
        self::assertSame(1, $after['total']);
        self::assertSame(1, $after['unreadCount']);
        self::assertSame([$other['id']], array_column($after['items'], 'id'));
        self::assertSame(1, $this->notifications->inboxUnreadCount($identity, $org));
        $this->accessDenied(fn() => $this->notifications->markRead($identity, $org, $notice['id']));
        self::assertSame([$other['id']], array_column($history($cursor, 1), 'aggregateId'));
        self::assertStringNotContainsString($assigned['id'], json_encode($history(0, 100), JSON_THROW_ON_ERROR));
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM notifications.items n JOIN activity.assignments a ON n.resource_id = a.id
             WHERE n.id = CAST(:notice AS uuid) AND a.id = CAST(:assignment AS uuid) AND n.read_at IS NULL',
            [':notice' => $notice['id'], ':assignment' => $assigned['id']],
        )->queryScalar());
    }

    public function testParentRoleRevocationStopsHistorySearchMediaNotificationsAndLiveUpdatesWhileChatRemainsEnabled(): void
    {
        $this->db->createCommand(
            "UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL WHERE code IN ('workspace','chat','notifications')",
        )->execute();
        $parent = $this->parent();
        $this->activate($parent);
        $identity = $parent['identity'];
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $chat = $this->container->get(ChatService::class);
        $search = $this->container->get(WorkspaceSearchService::class);
        $dashboard = $this->container->get(WorkspaceDashboardService::class);
        $authorizer = $this->container->get(RealtimeChannelAuthorizerInterface::class);
        $realtime = $this->container->get(RealtimeService::class);
        $media = $this->container->get(MediaAccessAuthorizer::class);
        $mediaScope = new MediaScope($org, $identity);
        $participant = $identity->personId;
        self::assertIsString($participant);
        $context = ['contextType' => 'student', 'contextId' => $this->learner['id']];
        $room = $chat->createRoom($identity, $org, [
            ...$context, 'roomType' => 'context', 'recipientPersonId' => $teacher->personId, 'title' => 'OrchidFamilyTitle',
        ])['id'];
        $policies = [
            $this->container->get(ActivityDomainPolicyInterface::class),
            $this->container->get(DefaultActivityDomainPolicy::class),
        ];
        $assignment = ['targetType' => 'room', 'targetId' => $room];
        foreach ($policies as $policy) {
            self::assertTrue($policy->canAssignTarget($teacher, $org, 'room', $room, creating: true));
            self::assertTrue($policy->isAssignmentRecipient($identity, $org, $assignment));
            self::assertSame([$participant], $policy->resolveAssignmentRecipients($org, 'room', $room, $this->teacher->personId));
        }
        $message = $chat->sendMessage($teacher, $org, $room, ['body' => 'OrchidFamilyMessage']);
        $asset = $this->id();
        $this->db->createCommand(
            'UPDATE chat.messages SET media_asset_id=CAST(:asset AS uuid) WHERE id=CAST(:id AS uuid)',
            [':asset' => $asset, ':id' => $message['id']],
        )->execute();
        $files = [$asset => 'test/chat/' . $asset];
        self::assertTrue($media->readableAssets($mediaScope, $files)[$asset]);
        self::assertTrue($authorizer->canSubscribe($identity->accountId, $participant, $org, 'room:' . $room));
        self::assertContains($identity->accountId, $authorizer->roomEventRecipients($org, $room, $message['id'])[$participant]);
        self::assertContains('chat.room.updated', array_column($realtime->sinceSeq($identity->accountId, $participant, $org, 'user:' . $participant, 0), 'eventType'));
        self::assertSame(1, $search->search($identity, $org, ['q' => 'OrchidFamilyMessage'])['facets']['messages']);
        self::assertSame(1, $dashboard->getDashboard($identity, $org)['summary']['chatRooms']);
        $notices = $this->notifications->listNotifications($identity, $org, ['category' => 'message'])['items'];
        self::assertSame([$room], array_column($notices, 'roomId'));
        self::assertSame(1, $this->notifications->inboxUnreadCount($identity, $org));

        $this->db->createCommand(
            "UPDATE core.account_roles SET role_id=(SELECT id FROM core.roles WHERE code='core.member')
             WHERE account_id=CAST(:account AS uuid) AND role_id=(SELECT id FROM core.roles WHERE code='education.parent')",
            [':account' => $identity->accountId],
        )->execute();
        $this->db->createCommand(
            "WITH extra AS (
                INSERT INTO core.roles(code,name) VALUES(:code, 'Activity only') RETURNING id
             ), grants AS (
                INSERT INTO core.role_permissions(role_id,permission_id) SELECT extra.id,p.id FROM extra CROSS JOIN core.permissions p
                WHERE p.code='activity.use'
             )
             INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:account AS uuid),id FROM extra",
            [':code' => 'test.activity.' . bin2hex(random_bytes(6)), ':account' => $identity->accountId],
        )->execute();
        self::assertTrue($this->container->get(PermissionService::class)->hasPermission($identity->accountId, 'chat.use'));
        self::assertTrue($this->container->get(PermissionService::class)->hasPermission($identity->accountId, 'activity.use'));
        foreach ($policies as $policy) {
            self::assertFalse($policy->canAssignTarget($identity, $org, 'room', $room, creating: true));
            self::assertFalse($policy->isAssignmentRecipient($identity, $org, $assignment));
            self::assertFalse($policy->canViewAssignment($identity, $org, $assignment));
            self::assertSame([], $policy->resolveAssignmentRecipients($org, 'room', $room, $this->teacher->personId));
            self::assertSame([], $policy->resolveAssignmentRecipients($org, 'room', $room, $participant));
        }
        self::assertSame([], $chat->contacts($identity, $org)['items']);
        self::assertSame([], $chat->contacts($teacher, $org, null, $context)['items']);
        self::assertSame([], $chat->listRooms($identity, $org)['items']);
        self::assertSame([], $chat->searchMessages($identity, $org, 'OrchidFamilyMessage')['items']);
        self::assertSame(0, $search->search($identity, $org, ['q' => 'OrchidFamilyTitle'])['facets']['chats']);
        self::assertSame(0, $search->search($identity, $org, ['q' => 'OrchidFamilyMessage'])['facets']['messages']);
        self::assertSame(0, $dashboard->getDashboard($identity, $org)['summary']['chatRooms']);
        self::assertSame([], $media->readableAssets($mediaScope, $files));
        self::assertFalse($authorizer->canSubscribe($identity->accountId, $participant, $org, 'room:' . $room));
        self::assertArrayNotHasKey($participant, $authorizer->roomEventRecipients($org, $room, $message['id']));
        self::assertNotContains('chat.room.updated', array_column($realtime->sinceSeq($identity->accountId, $participant, $org, 'user:' . $participant, 0), 'eventType'));
        self::assertSame([], $this->notifications->listNotifications($identity, $org, ['category' => 'message'])['items']);
        self::assertSame(0, $this->notifications->inboxUnreadCount($identity, $org));
        $this->accessDenied(fn() => $chat->getRoom($identity, $org, $room));
        $this->accessDenied(fn() => $chat->listMessages($identity, $org, $room));
        $this->accessDenied(fn() => $chat->sendMessage($identity, $org, $room, ['body' => 'Blocked']));
        $this->accessDenied(fn() => $chat->markRead($identity, $org, $room, $message['id']));
        $this->accessDenied(fn() => $this->notifications->markRead($identity, $org, $notices[0]['id']));
        $this->accessDenied(fn() => $realtime->sinceSeq($identity->accountId, $participant, $org, 'room:' . $room, 0));
        self::assertSame('OrchidFamilyMessage', $chat->listMessages($teacher, $org, $room)['items'][0]['body']);
    }

    private function accessDenied(callable $action): void
    {
        try {
            $action();
            self::fail('The requested resource must be inaccessible.');
        } catch (HttpError $error) {
            self::assertContains($error->status, [403, 404]);
        }
    }

    public function testCoreChatRejectsInactiveAndMismatchedAccountsWhenEducationIsDisabled(): void
    {
        $this->db->createCommand("UPDATE core.modules SET enabled=false, disabled_at=now() WHERE code='education'")->execute();
        $chat = $this->container->get(ChatService::class);
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $peer = $this->peer['identity'];
        $this->db->createCommand(
            "INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:teacher AS uuid),id FROM core.roles WHERE code='education.family_verifier'",
            [':teacher' => $teacher->accountId],
        )->execute();
        $roles = array_column($chat->contacts($peer, $org)['items'], 'role', 'personId');
        self::assertSame('education.teacher', $roles[$teacher->personId]);
        $mismatch = new AuthenticatedIdentity($teacher->accountId, $this->peer['personId'], $this->id(), [], [], null, null);
        $direct = ['roomType' => 'direct', 'recipientPersonId' => $this->peer['personId']];
        $room = $chat->createRoom($teacher, $org, $direct)['id'];
        self::assertSame($room, $chat->createRoom($teacher, $org, $direct)['id']);
        self::assertContains($this->peer['personId'], array_column($chat->contacts($teacher, $org)['items'], 'personId'));
        self::assertSame([], $chat->contacts($teacher, $org, null, ['contextType' => 'student', 'contextId' => $this->peer['id']])['items']);
        $activities = $this->container->get(ActivityEngineService::class);
        $this->accessDenied(fn() => $this->notifications->listNotifications($mismatch, $org));
        $this->accessDenied(fn() => $activities->listAssignments($mismatch, $org));
        $this->accessDenied(fn() => $chat->listRooms($mismatch, $org));
        $this->accessDenied(fn() => $chat->getRoom($mismatch, $org, $room));
        $this->db->createCommand(
            "UPDATE core.accounts SET locked_until=now()+interval '1 hour' WHERE id=CAST(:peer AS uuid)",
            [':peer' => $peer->accountId],
        )->execute();
        self::assertNotContains($this->peer['personId'], array_column($chat->contacts($teacher, $org)['items'], 'personId'));
        self::assertSame([], $chat->listRooms($teacher, $org, ['q' => 'Peer'])['items']);
        $summary = $chat->listRooms($teacher, $org)['items'][0];
        self::assertSame(1, (int) $summary['memberCount']);
        self::assertNull($summary['peerPersonId']);
        self::assertSame([$teacher->personId], array_column($chat->getRoom($teacher, $org, $room)['members'], 'personId'));
        $this->accessDenied(fn() => $this->notifications->listNotifications($peer, $org));
        $this->accessDenied(fn() => $activities->listAssignments($peer, $org));
        $this->accessDenied(fn() => $chat->getRoom($peer, $org, $room));
        $this->accessDenied(fn() => $chat->createRoom($teacher, $org, $direct));
        $this->db->createCommand('UPDATE core.accounts SET locked_until=NULL WHERE id=CAST(:peer AS uuid)', [':peer' => $peer->accountId])->execute();
        $this->db->createCommand(
            "UPDATE core.account_roles SET assigned_at=now()-interval '2 hours', expires_at=now()-interval '1 hour'
             WHERE account_id=CAST(:peer AS uuid)",
            [':peer' => $peer->accountId],
        )->execute();
        self::assertNotContains($this->peer['personId'], array_column($chat->contacts($teacher, $org)['items'], 'personId'));
        $this->accessDenied(fn() => $chat->createRoom($teacher, $org, $direct));
        $this->accessDenied(fn() => $chat->getRoom($peer, $org, $room));
        $this->db->createCommand(
            "INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:peer AS uuid),id FROM core.roles WHERE code='core.member'",
            [':peer' => $peer->accountId],
        )->execute();
        $restored = $chat->contacts($teacher, $org, 'Peer')['items'];
        self::assertSame(['core.member'], array_column($restored, 'role'));
        self::assertSame($room, $chat->getRoom($peer, $org, $room)['id']);
    }

    public function testParentMessagingWithTeacherAndImmediateRevocation(): void
    {
        $parent = $this->parent();
        $this->activate($parent);
        $identity = $parent['identity'];
        $org = $this->teacher->organizationId;
        $teacher = new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), [], [], null, null);
        $chat = $this->container->get(ChatService::class);
        $context = ['contextType' => 'student', 'contextId' => $this->learner['id']];
        self::assertContains($teacher->personId, array_column($chat->contacts($identity, $org, null, $context)['items'], 'personId'));

        $thread = $chat->createRoom($identity, $org, [
            ...$context, 'roomType' => 'context',
            'recipientPersonId' => $teacher->personId,
            'title' => 'Parent question',
            'body' => 'How is my child doing?',
        ]);
        $room = $thread['id'];
        self::assertSame('How is my child doing?', $chat->listMessages($teacher, $org, $room)['items'][0]['body']);
        $reply = $chat->sendMessage($teacher, $org, $room, ['body' => 'Doing great!']);
        $payload = ['body' => 'Follow up question', 'clientKey' => 'idem-key-12345678', 'replyToId' => $reply['id']];
        $sent = $chat->sendMessage($identity, $org, $room, $payload);
        self::assertSame($sent['id'], $chat->sendMessage($identity, $org, $room, $payload)['id']);
        $chat->markRead($identity, $org, $room, $reply['id']);

        $emoji = "\u{1f44d}";
        self::assertTrue($chat->toggleReaction($identity, $org, $room, $reply['id'], $emoji)['reacted']);
        self::assertSame(2, $chat->toggleReaction($teacher, $org, $room, $reply['id'], $emoji)['reactions'][0]['count']);
        $items = $chat->listMessages($identity, $org, $room)['items'];
        self::assertCount(3, $items);
        self::assertSame($reply['id'], $items[0]['replyTo']['id']);
        self::assertSame(2, $items[1]['reactions'][0]['count']);

        $this->confirmed($parent, $this->peer['id']);
        $this->family->activate($identity, ['code' => $this->invite($parent, $this->peer['id'])['code']]);
        $otherContext = ['contextType' => 'student', 'contextId' => $this->peer['id']];
        self::assertNotContains($room, array_column($chat->listRooms($identity, $org, $otherContext)['items'], 'id'));
        self::assertSame([], $chat->searchMessages($identity, $org, 'Follow up', null, $otherContext)['items']);

        $this->family->write('revoke', $this->teacher, $this->learner['id'], $parent['personId']);
        self::assertNotContains($room, array_column($chat->listRooms($identity, $org, $context)['items'], 'id'));
        foreach ([
            fn() => $chat->listMessages($identity, $org, $room),
            fn() => $chat->sendMessage($identity, $org, $room, ['body' => 'Blocked']),
            fn() => $chat->createRoom($identity, $org, [...$context, 'roomType' => 'context', 'recipientPersonId' => $teacher->personId]),
        ] as $operation) {
            try {
                $operation();
                self::fail('Revoked child chat remained accessible.');
            } catch (HttpError $error) {
                self::assertContains($error->status, [403, 404]);
            }
        }
        self::assertSame($this->peer['id'], $this->scopeFor($parent, $this->peer['id'])->studentId);
    }

    private function confirmed(array $parent, ?string $student = null, ?Scope $teacher = null): void
    {
        $teacher ??= $this->teacher;
        $student ??= $this->learner['id'];
        $this->link($parent, $student, $teacher);
        $this->grantConfirmation($teacher);
        $this->family->write('confirm', $teacher, $student, $parent['personId']);
    }

    private function invite(array $parent, ?string $student = null, ?Scope $teacher = null): array
    {
        return $this->family->write('invite', $teacher ?? $this->teacher, $student ?? $this->learner['id'], $parent['personId']);
    }

    private function activate(array $parent): void
    {
        $this->confirmed($parent);
        $this->family->activate($parent['identity'], ['code' => $this->invite($parent)['code']]);
    }

    private function scopeFor(array $parent, ?string $student = null, ?string $organization = null): ParentScope
    {
        return $this->access->parentScope($parent['identity'], $organization ?? $this->teacher->organizationId, $student ?? $this->learner['id']);
    }
}
