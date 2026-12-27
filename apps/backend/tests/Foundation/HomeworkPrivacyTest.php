<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Education\Application\HomeworkActivityService;
use App\Education\Infrastructure\WorkspaceErasureHandler;

require_once __DIR__ . '/ActivityPrivacyFixture.php';
require_once __DIR__ . '/HomeworkFixture.php';

final class HomeworkPrivacyTest extends HomeworkFixture
{
    public function testTeacherWorkspaceErasureRemovesHomeworkBeforeOwnedGroups(): void
    {
        $assignment = $this->publish();
        $this->homework->write('save_draft', $this->learner['scope'], ['version' => 0, 'text' => 'Private answer'], $assignment['id']);
        $this->submit($assignment['id']);
        $person = $this->teacher->personId;
        $this->container->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $this->id());
        self::assertSame(0, $this->rowCount('homework_assignments', 'id', $assignment['id']));
        self::assertSame(0, $this->rowCount('groups', 'id', $this->group['id']));
    }

    public function testErasingAnAssignmentAuthorRetainsTheLearnersOwnActivity(): void
    {
        $assignment = $this->publish(['type' => 'typing', 'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'en']]);
        $activities = $this->container->get(HomeworkActivityService::class);
        $started = $activities->start($this->learner['scope'], $assignment['id']);
        $id = $started['attempt']['id'];
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => 'sample', 'elapsedSeconds' => 15], $id);
        $this->submit($assignment['id']);
        $read = fn() => $this->db->createCommand(
            'SELECT assignment_id, participant_person_id, answers, evaluation FROM activity.attempts WHERE id = CAST(:id AS uuid)',
            [':id' => $id],
        )->queryOne();
        $before = $read();
        self::assertSame($this->learner['personId'], $before['participant_person_id']);
        self::assertNotNull($before['assignment_id']);
        $person = $this->teacher->personId;
        $this->container->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $this->id());
        self::assertSame([...$before, 'assignment_id' => null], $read());
    }

    public function testAuthorizedErasureRemovesOwnEvidenceAndPreservesPeerHomework(): void
    {
        $assignment = $this->publish(['type' => 'typing', 'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'en']]);
        $activities = $this->container->get(HomeworkActivityService::class);
        $attempt = $activities->start($this->learner['scope'], $assignment['id']);
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => 'sample', 'elapsedSeconds' => 15], $attempt['attempt']['id']);
        $this->submit($assignment['id']);
        $person = $this->learner['scope']->personId;
        $this->container->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $this->id());
        ActivityPrivacyFixture::eraseAttempts($this->container, $person, $this->teacher->accountId);
        self::assertSame(0, $this->rowCount('homework_recipients', 'student_id', $this->learner['id']));
        self::assertSame(1, $this->rowCount('homework_recipients', 'student_id', $this->peer['id']));
        self::assertSame(0, $this->rowCount('activity_attempts', 'id', $attempt['attempt']['id']));
        self::assertSame(0, (int) $this->db->createCommand(
            'SELECT count(*) FROM activity.attempts WHERE id = CAST(:id AS uuid)',
            [':id' => $attempt['attempt']['id']],
        )->queryScalar());
        self::assertSame($assignment['id'], $this->detail($assignment['id'], $this->peer['scope'])['assignment']['id']);
    }
}
