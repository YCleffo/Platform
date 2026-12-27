<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Education\Application\HomeworkActivityService;
use App\Education\Infrastructure\WorkspaceErasureHandler;
use App\Environment;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

require_once __DIR__ . '/ActivityPrivacyFixture.php';
require_once __DIR__ . '/HomeworkFixture.php';

final class HomeworkPrivacyTest extends HomeworkFixture
{
    public function testReplayingAnErasureItemKeepsTheNewWorkspaceAndAssignment(): void
    {
        $assignment = $this->publish();
        $person = $this->teacher->personId;
        $handler = $this->container->get(WorkspaceErasureHandler::class);
        $item = $this->id();
        self::assertSame('deleted', $handler->execute($person, $person, 'delete', $item));
        self::assertSame(0, $this->rowCount('homework_assignments', 'id', $assignment['id']));
        self::assertSame('deleted', $handler->reconcile($item));

        $this->educationStore->grantTeacher($this->teacher->organizationId, $this->teacher->accountId, $person);
        $this->group = $this->education->write('create_group', $this->teacher, ['name' => 'New group']);
        $draft = $this->draft();
        self::assertSame(1, $this->rowCount('homework_assignments', 'id', $draft['id']));
        self::assertSame('deleted', $handler->execute($person, $person, 'delete', $item));
        self::assertSame(1, $this->rowCount('groups', 'id', $this->group['id']));
        self::assertSame(1, $this->rowCount('homework_assignments', 'id', $draft['id']));
    }

    public function testEducationReceiptIsSerializedAndCannotBeWrittenOutsideTheItemTransaction(): void
    {
        $item = $this->id();
        $person = $this->colleague->personId;
        $other = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $other->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        self::assertNull($db->getTransaction());
        try {
            $other->get(WorkspaceErasureHandler::class)->execute($person, $person, 'delete', $item);
            self::fail('Unscoped education erasure must stop before the first mutation.');
        } catch (DomainException $error) {
            self::assertSame('Education erasure requires an authorized transaction.', $error->getMessage());
        }

        $probe = static fn(string $id): int => (int) $db->createCommand(
            'SELECT pg_try_advisory_xact_lock(hashtextextended(:key, 0))::int',
            [':key' => 'education.erasure.' . $id],
        )->queryScalar();
        self::assertSame(1, $probe($item));
        $handler = $this->container->get(WorkspaceErasureHandler::class);
        self::assertSame('deleted', $handler->execute($person, $person, 'delete', strtoupper($item)));
        self::assertSame(0, $probe($item));
        self::assertSame(1, $probe($this->id()));
    }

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
