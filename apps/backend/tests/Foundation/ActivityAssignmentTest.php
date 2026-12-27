<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Notifications\Application\NotificationsService;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityAssignmentTest extends ActivityEngineFixture
{
    public function testAssignmentPagesSkipInvisibleRowsBeforeCountingAndReturnTheLastPage(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $teacher = $this->teacherIdentity();
        $learner = $this->learner['identity'];
        $activity = $engine->bootstrapTypingActivity($teacher, $org);
        $records = $this->db->createCommand(<<<'SQL'
            INSERT INTO activity.assignments(organization_id,activity_id,version_id,assigned_by_person_id,target_type,target_id,created_at)
            SELECT i.organization_id,i.id,i.active_version_id,:teacher,'person',
                   CASE WHEN n%2=1 THEN CAST(:learner AS uuid) ELSE CAST(:peer AS uuid) END,
                   now()+n*interval '1 second'
            FROM activity.items i CROSS JOIN generate_series(1,202) n
            WHERE i.id=:activity ORDER BY n DESC
            RETURNING id::text,target_id::text
            SQL, [':teacher' => $teacher->personId, ':learner' => $learner->personId, ':peer' => $this->peer['personId'],
            ':activity' => $activity['id']])->queryAll();
        $expected = array_column(array_filter($records, static fn(array $row): bool => $row['target_id'] === $learner->personId), 'id');
        $first = $engine->listAssignments($learner, $org);
        self::assertSame(array_slice($expected, 0, 100), array_column($first['items'], 'id'));
        self::assertSame(100, $first['nextOffset'] ?? null);
        $last = $engine->listAssignments($learner, $org, ['offset' => '100', 'limit' => '2', 'activityId' => $activity['id']]);
        self::assertSame([100, 2, null], [$last['offset'], $last['limit'], $last['nextOffset']]);
        self::assertSame(array_slice($expected, 100), array_column($last['items'], 'id'));
        self::assertFalse($last['items'][0]['canRevoke']);
        self::assertSame([], $engine->listAssignments($learner, $org, ['targetId' => $this->peer['personId']])['items']);
        $this->assertActivityError(422, 'invalid_pagination', fn() => $engine->listAssignments($learner, $org, ['limit' => 101]));
        $this->assertActivityError(422, 'invalid_pagination', fn() => $engine->listAssignments($learner, $org, ['offset' => -1]));
    }

    public function testRevocationCancelsOnlyOpenAttemptsAndKeepsProgressAndNoticesOnce(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $teacher = $this->teacherIdentity();
        $learner = $this->learner['identity'];
        $peer = $this->peer['identity'];
        $activity = $engine->bootstrapTypingActivity($teacher, $org);
        $assignment = $engine->assignActivity($teacher, $org, $activity['id'], [
            'targetType' => 'group', 'targetId' => $this->group['id'],
        ]);
        $id = $assignment['id'];
        $params = ['assignmentId' => $id];
        $open = $engine->startAttempt($learner, $org, $activity['id'], $params);
        $answer = ['typedText' => 'abc', 'elapsedSeconds' => 12];
        $saved = $engine->saveDraft($learner, $org, $open['id'], ['answers' => $answer, 'revision' => $open['revision']]);
        $completed = $engine->startAttempt($peer, $org, $activity['id'], $params);
        $engine->submitAttempt($peer, $org, $completed['id'], ['submission' => $answer, 'revision' => $completed['revision']]);
        $before = $this->savedAttempt($completed['id']);
        self::assertTrue($engine->listAssignments($teacher, $org)['items'][0]['canRevoke']);
        $list = fn() => $this->education->read('activity_assignments', $this->teacher, ['groupId' => $this->group['id']]);
        self::assertTrue($list()['items'][0]['canRevoke']);
        self::assertFalse($engine->listAssignments($learner, $org)['items'][0]['canRevoke']);
        $this->assertActivityError(403, 'assignment_forbidden', fn() => $engine->revokeAssignment($learner, $org, $id));
        $this->assertActivityError(403, 'assignment_forbidden', fn() => $engine->revokeAssignment($this->teacherIdentity($this->colleague), $org, $id));
        $this->assertActivityError(404, 'assignment_not_found', fn() => $engine->revokeAssignment(
            $this->teacherIdentity($this->outsider),
            $this->outsider->organizationId,
            $id,
        ));
        $revoked = $engine->revokeAssignment($teacher, $org, $id);
        self::assertSame('CANCELLED', $revoked['status']);
        self::assertNotEmpty($revoked['revokedAt']);
        self::assertSame($revoked, $engine->revokeAssignment($teacher, $org, $id));
        self::assertSame([], $engine->listAssignments($learner, $org)['items']);
        self::assertSame([], $list()['items']);
        self::assertSame($before, $this->savedAttempt($completed['id']));
        $cancelled = $engine->getAttempt($learner, $org, $open['id']);
        self::assertSame('CANCELLED', $cancelled['state']);
        self::assertSame($saved['revision'] + 1, $cancelled['revision']);
        self::assertEquals($answer, $cancelled['answers']);
        $history = $this->education->read('student_attempt_history', $this->learner['scope'], []);
        self::assertSame([$open['id']], array_column($history['items'], 'id'));
        self::assertSame('revoked', $history['items'][0]['status']);
        self::assertNotNull($history['items'][0]['revokedAt']);
        self::assertArrayNotHasKey('answers', $history['items'][0]);
        self::assertSame(1, (int) $this->db->createCommand(
            "SELECT count(*) FROM activity.attempt_events WHERE attempt_id = CAST(:id AS uuid) AND reason='assignment_revoked'",
            [':id' => $open['id']],
        )->queryScalar());
        $this->assertActivityError(409, 'assignment_unavailable', fn() => $engine->startAttempt($learner, $org, $activity['id'], $params));
        $this->assertActivityError(409, 'attempt_not_editable', fn() => $engine->saveDraft($learner, $org, $open['id'], ['revision' => $saved['revision']]));
        $this->assertActivityError(409, 'attempt_already_finalized', fn() => $engine->submitAttempt($learner, $org, $open['id'], ['revision' => $saved['revision']]));
        foreach ([$learner, $peer] as $recipient) {
            $notices = $this->container->get(NotificationsService::class)->listNotifications($recipient, $org);
            $kinds = array_column($notices['items'], 'kind');
            self::assertSame(1, count(array_keys($kinds, 'activity_assignment_revoked', true)));
            self::assertNotContains('activity_assigned', $kinds);
        }
    }

    public function testAnAssignmentCreatedByHomeworkIsNotRevokedSeparately(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $teacher = $this->teacherIdentity();
        $homework = $this->publish([
            'type' => 'typing', 'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'en'], 'maxAttempts' => 3, 'dueAt' => null,
        ]);
        $recipient = $this->detail($homework['id'])['recipient'];
        $id = $recipient['activityAssignmentId'];
        $own = $engine->assignActivity($teacher, $org, $recipient['activityId'], ['targetType' => 'group', 'targetId' => $this->group['id']]);

        $flags = array_column($engine->listAssignments($teacher, $org)['items'], 'canRevoke', 'id');
        self::assertFalse($flags[$id]);
        self::assertTrue($flags[$own['id']]);
        $education = $this->education->read('activity_assignments', $this->teacher, ['groupId' => $this->group['id']]);
        self::assertSame($flags, array_replace($flags, array_column($education['items'], 'canRevoke', 'id')));

        $this->assertActivityError(403, 'assignment_forbidden', fn() => $engine->revokeAssignment($this->teacherIdentity($this->colleague), $org, $id));
        $this->assertActivityError(409, 'assignment_managed_by_homework', fn() => $engine->revokeAssignment($teacher, $org, $id));
        $started = $engine->startAttempt($this->learner['identity'], $org, $recipient['activityId'], ['assignmentId' => $id]);
        self::assertSame('IN_PROGRESS', $started['state']);
        self::assertSame('CANCELLED', $engine->revokeAssignment($teacher, $org, $own['id'])['status']);
    }

    public static function reviewers(): iterable
    {
        yield 'administrator' => [true];
        yield 'responsible teacher' => [false];
    }

    #[DataProvider('reviewers')]
    public function testAdministratorAndResponsibleTeacherMayRevokeAnotherUsersAssignment(bool $adminRevokes): void
    {
        $this->db->createCommand(
            "INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:id AS uuid),id FROM core.roles WHERE code='core.admin'",
            [':id' => $this->colleague->accountId],
        )->execute();
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $admin = $this->teacherIdentity($this->colleague);
        $teacher = $this->teacherIdentity();
        $assigner = $adminRevokes ? $teacher : $admin;
        $actor = $adminRevokes ? $admin : $teacher;
        $activity = $engine->bootstrapTypingActivity($teacher, $org);
        $assignment = $engine->assignActivity($assigner, $org, $activity['id'], [
            'targetType' => 'group', 'targetId' => $this->group['id'],
        ]);
        self::assertTrue($engine->listAssignments($actor, $org)['items'][0]['canRevoke']);
        self::assertSame('CANCELLED', $engine->revokeAssignment($actor, $org, $assignment['id'])['status']);
    }
}
