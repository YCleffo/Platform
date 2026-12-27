<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityPrivacyService;
use App\Core\Privacy\Application\ErasurePreflight;
use App\Core\Privacy\Application\ReleasesErasureReferences;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Education\Application\FileStore;
use App\Education\Application\Input;
use App\Notifications\Application\NotificationPrivacy;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Deletes one subject-owned Education workspace, including external file bytes.
 * The receipt is written last so a retry can prove completion by item ID.
 */
final readonly class WorkspaceErasureHandler implements ReleasesErasureReferences, ErasurePreflight
{
    public function __construct(
        private ConnectionInterface $db,
        private SubjectLifecycle $lifecycle,
        private FileStore $files,
        private ActivityPrivacy $activities,
        private FamilyPrivacy $family,
        private HomeworkPrivacy $homework,
        private \App\Core\Privacy\Application\LegalHoldService $holds,
        private RetentionCandidateContributor $retention,
        private \App\Core\Privacy\Application\RetentionEvaluator $evaluator,
        private NotificationPrivacy $notifications,
        private ?\App\DeviceManagement\Application\DeviceSessionPrivacy $devices,
    ) {}

    public function code(): string
    {
        return 'education.workspace_erasure';
    }

    public function resourceType(): string
    {
        return 'education.workspace';
    }

    public function referencedResourceTypes(): array
    {
        return [ActivityPrivacyService::RESOURCE];
    }

    public function supportsAction(string $action): bool
    {
        return $action === 'delete';
    }

    public function owns(string $subjectPersonId, string $resourceId): bool
    {
        return $resourceId === $subjectPersonId
            && $this->lifecycle->personExists($subjectPersonId);
    }

    public function reconcile(string $itemId): ?string
    {
        $result = $this->db->createCommand(
            'SELECT result FROM education.privacy_receipts WHERE item_id = CAST(:item AS uuid)',
            [':item' => $itemId],
        )->queryScalar();
        return is_string($result) ? $result : null;
    }

    public function erasureBlockers(string $subjectPersonId): array
    {
        if ($this->devices === null || !$this->db->createCommand(
            "SELECT to_regclass('education.students') IS NOT NULL",
        )->queryScalar()) {
            return [];
        }
        // The computer and the roster may belong to different teachers.
        $scope = new WorkspaceErasureScope($subjectPersonId);
        /** @var list<string> $students */
        $students = $this->db->createCommand(
            'SELECT id::text FROM education.students WHERE ' . $scope->otherLearners,
            $scope->params,
        )->queryColumn();
        return $this->devices->studentBlockers($students, teacherRoster: true);
    }

    private function assertLearnerHistoryCanBeRemoved(WorkspaceErasureScope $scope): void
    {
        // A teacher owns the roster, but each learner has independent purposes and legal holds.
        $learners = $this->db->createCommand(
            'SELECT person_id::text FROM education.students WHERE ' . $scope->otherLearners . ' ORDER BY person_id FOR UPDATE',
            $scope->params,
        )->queryColumn();
        foreach (array_unique($learners) as $person) {
            $learner = (string) $person;
            if ($this->holds->findForResource($learner, $this->resourceType(), $learner) !== null) {
                throw new DomainException('Learner history is on hold.');
            }
            foreach ($this->retention->candidates(PHP_INT_MAX, $learner) as $candidate) {
                if ($this->evaluator->evaluate($candidate)->code !== 'eligible_delete') {
                    throw new DomainException('Learner history requires separate retention review.');
                }
            }
        }
    }

    public function execute(string $subjectPersonId, string $resourceId, string $action, string $itemId): string
    {
        $subject = Input::uuid($subjectPersonId);
        $item = Input::uuid($itemId);
        if ($action !== 'delete' || $resourceId !== $subjectPersonId) {
            throw new DomainException('Unsupported Education erasure item.');
        }
        if ($this->db->getTransaction() === null) {
            throw new DomainException('Education erasure requires an authorized transaction.');
        }
        $this->db->createCommand(
            'SELECT pg_advisory_xact_lock(hashtextextended(:item, 0))',
            [':item' => 'education.erasure.' . $item],
        )->queryScalar();
        $receipt = $this->reconcile($item);
        if ($receipt !== null) {
            return $receipt;
        }
        $scope = new WorkspaceErasureScope($subject);
        $this->assertLearnerHistoryCanBeRemoved($scope);
        if ($this->devices !== null) {
            /** @var list<string> $studentIds */
            $studentIds = $this->db->createCommand(
                $scope->students . ' ORDER BY id FOR UPDATE',
                $scope->params,
            )->queryColumn();
            $this->devices->assertStudentsCanBeRemoved($studentIds);
        }
        $transfers = $this->db->createCommand(<<<SQL
            SELECT id::text, staging_key, final_key::text FROM education.file_transfers
            WHERE person_id = CAST(:subject AS uuid) OR account_id IN ({$scope->accounts})
                OR student_id IN ({$scope->students})
                OR resource_id IN ({$scope->assignments})
                OR lesson_id IN (SELECT id FROM education.lessons WHERE owner_person_id = CAST(:subject AS uuid))
            SQL, $scope->params)->queryAll();
        foreach ($transfers as $transfer) {
            $this->db->createCommand(
                'INSERT INTO education.object_cleanup(object_key) VALUES(:key) ON CONFLICT(object_key) DO NOTHING',
                [':key' => PostgresValue::text($transfer['staging_key'])],
            )->execute();
            $this->files->remove(PostgresValue::text($transfer['final_key']));
            $this->db->createCommand('DELETE FROM education.file_transfers WHERE id=CAST(:id AS uuid)', [':id' => $transfer['id']])->execute();
        }
        $this->family->erase($scope);
        $homework = $this->homework->erase($scope);
        $this->activities->erase($scope, $homework['activityAssignments']);
        foreach ([
            "DELETE FROM education.student_invites WHERE student_id IN ({$scope->students})",
            "DELETE FROM education.student_accounts WHERE student_id IN ({$scope->students})",
            "DELETE FROM education.student_guardians WHERE guardian_person_id = CAST(:subject AS uuid)
                OR student_id IN ({$scope->students})",
        ] as $sql) {
            $this->db->createCommand($sql, $scope->params)->execute();
        }
        $keys = $this->db->createCommand(<<<SQL
            SELECT storage_key::text FROM education.files WHERE {$scope->owned}
            UNION
            SELECT f.storage_key::text FROM education.files f
            JOIN education.profiles p ON p.avatar_file_id = f.id
            WHERE p.person_id = CAST(:subject AS uuid)
            SQL, $scope->params)->queryAll();

        $this->eraseLearningRecords($scope);

        foreach ([...$keys, ...$homework['files']] as $key) {
            $this->files->remove((string) $key['storage_key']);
        }

        $this->db->createCommand(<<<'SQL'
            INSERT INTO education.privacy_receipts (item_id, result)
            VALUES (CAST(:item AS uuid), 'deleted')
            ON CONFLICT (item_id) DO NOTHING
            SQL, [':item' => $item])->execute();
        return 'deleted';
    }

    private function eraseLearningRecords(WorkspaceErasureScope $scope): void
    {
        $identity = "person_id = CAST(:subject AS uuid) OR account_id IN ({$scope->accounts})";
        $participation = "student_id IN ({$scope->students}) OR lesson_id IN ({$scope->lessons})";
        foreach ([
            "DELETE FROM education.profiles WHERE {$identity}",
            "DELETE FROM education.attendance WHERE {$participation}",
            "DELETE FROM education.group_students WHERE student_id IN ({$scope->students}) OR group_id IN ({$scope->groups})",
        ] as $sql) {
            $this->db->createCommand($sql, $scope->params)->execute();
        }
        $this->notifications->eraseItems($scope->personId, RetentionCandidateContributor::NOTIFICATION_CATEGORIES);

        // Keep peer files and release dependent records before removing their lessons, groups and students.
        foreach ([
            "DELETE FROM education.files WHERE {$scope->owned}",
            "UPDATE education.files SET lesson_id = NULL WHERE lesson_id IN ({$scope->lessons})
                AND owner_person_id <> CAST(:subject AS uuid) AND owner_account_id NOT IN ({$scope->accounts})",
            "DELETE FROM education.result_revisions WHERE result_id IN (
                SELECT id FROM education.lesson_results WHERE {$participation}
            )",
            "DELETE FROM education.lesson_results WHERE {$participation}",
            "DELETE FROM education.lesson_reports WHERE {$scope->owned} OR lesson_id IN ({$scope->lessons})",
            "DELETE FROM education.lessons WHERE {$scope->owned}",
            "DELETE FROM education.group_programs WHERE group_id IN ({$scope->groups})",
            "DELETE FROM education.group_teachers WHERE group_id IN ({$scope->groups}) OR account_id IN ({$scope->accounts})",
            "DELETE FROM education.groups WHERE {$scope->owned}",
            "DELETE FROM education.events WHERE {$scope->owned}",
            "DELETE FROM education.students WHERE person_id = CAST(:subject AS uuid) OR owner_account_id IN ({$scope->accounts})",
            "DELETE FROM education.teachers WHERE {$identity}",
        ] as $sql) {
            $this->db->createCommand($sql, $scope->params)->execute();
        }
    }
}
