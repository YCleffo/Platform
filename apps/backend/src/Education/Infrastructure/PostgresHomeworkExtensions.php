<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityAuthoringService;
use App\Activity\Application\ActivityPluginCatalogService;
use App\Activity\Application\ActivityPluginRegistry;
use App\Activity\Application\ActivityPluginAvailability;
use App\Activity\Application\ActivityPayload;
use App\Core\Account\Application\AccountRepository;
use App\Education\Application\{AchievementService, ActivityCode, ActivityResultView, EducationAccess, EducationError, EducationStore, HomeworkExtensions, Input, Scope};
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Bridges Homework to canonical Activity Engine, file store and notification center. */
final readonly class PostgresHomeworkExtensions implements HomeworkExtensions
{
    public function __construct(
        private ConnectionInterface $db,
        private EducationStore $education,
        private EducationAccess $access,
        private ActivityPluginRegistry $activityPlugins,
        private ActivityResultView $activityResults,
        private AchievementService $achievements,
        private ActivityAwardNotifications $awards,
        private ParentNotifications $parents,
        private NotificationsService $notifications,
        private AccountRepository $accounts,
        private ActivityPluginAvailability $availability,
        private ActivityPluginCatalogService $catalog,
        private ActivityAuthoringService $authoring,
    ) {}

    public function validateSubmission(Scope $scope, array $assignment, array $submission): ?string
    {
        $recipient = (string) $submission['recipientId'];
        if (in_array($assignment['type'], ['typing', 'activity'], true)) {
            $this->availability->lockEnabled($scope->organizationId, (string) $assignment['activityCode']);
            $order = match ($assignment['attemptPolicy'] ?? 'latest') {
                'first' => 'COALESCE(a.evaluated_at, a.submitted_at, a.created_at), a.id',
                'best' => 'a.raw_score DESC NULLS LAST, a.percentage DESC NULLS LAST, COALESCE(a.evaluated_at, a.submitted_at, a.created_at) DESC, a.id',
                default => 'COALESCE(a.evaluated_at, a.submitted_at, a.created_at) DESC, a.id DESC',
            };
            $row = $this->db->createCommand(
                "SELECT a.id::text, a.activity_id::text AS \"activityId\", a.runtime_config, i.plugin_code AS code
                 FROM education.homework_attempt_links l
                 JOIN education.homework_recipients r ON r.id = l.recipient_id
                 JOIN activity.attempts a ON a.id = l.attempt_id
                 JOIN activity.items i ON i.id = a.activity_id
                 WHERE r.id = CAST(:recipient AS uuid)
                   AND r.organization_id = CAST(:org AS uuid)
                   AND r.person_id = a.participant_person_id
                   AND r.student_id = CAST(:student AS uuid)
                   AND a.assignment_id = r.activity_assignment_id
                   AND a.state IN ('EVALUATED', 'COMPLETED', 'EXPIRED')
                   AND a.results_published_at IS NOT NULL
                   AND COALESCE(a.passed, false) = true
                   AND l.answer_sequence = (
                       SELECT count(*) + 1
                       FROM education.homework_submission_versions vv
                       JOIN education.homework_submissions ss ON ss.id = vv.submission_id
                       WHERE ss.recipient_id = r.id
                   )
                   AND NOT EXISTS (
                       SELECT 1 FROM education.homework_submission_versions v WHERE v.activity_attempt_id = a.id
                   )
                 ORDER BY {$order}
                 LIMIT 1",
                [':recipient' => $recipient, ':org' => $scope->organizationId, ':student' => $scope->studentId],
            )->queryOne();

            if (!is_array($row)) {
                throw new EducationError(422, 'activity_result_required');
            }
            $this->access->assertResource($scope, 'attempt', (string) $row['id']);
            $attemptConfig = Input::json($row['runtime_config']);
            $proof = $this->activityResults->forAttempt($scope->organizationId, (string) $row['id'], publishedOnly: true);
            if (
                $proof === null
                || !ActivityCode::matchesHomeworkConfig(
                    $this->activityPlugins,
                    (string) $row['code'],
                    (string) $row['activityId'],
                    $attemptConfig,
                    ActivityPayload::assoc($assignment['activityConfig'] ?? null),
                )
            ) {
                throw new EducationError(422, 'activity_result_required');
            }
            if (($proof['passed'] ?? true) === false) {
                throw new EducationError(422, 'activity_target_not_reached');
            }

            return (string) $row['id'];
        }

        $count = (int) $this->db->createCommand(
            'SELECT count(*) FROM education.homework_draft_files WHERE recipient_id=CAST(:id AS uuid)',
            [':id' => $recipient],
        )->queryScalar();
        if ($assignment['type'] === 'files' && $count === 0) {
            throw new EducationError(422, 'attachment_required');
        }
        if ($assignment['type'] === 'text' && trim((string) ($submission['text'] ?? '')) === '' && $count === 0) {
            throw new EducationError(422, 'answer_required');
        }

        return null;
    }

    public function assignmentView(Scope $scope, array $assignment): array
    {
        $assignment['studentIds'] = $this->db->createCommand(
            'SELECT student_id::text FROM education.homework_recipients
             WHERE assignment_id=CAST(:id AS uuid) AND organization_id=CAST(:org AS uuid) ORDER BY assigned_at,id',
            [':id' => $assignment['id'], ':org' => $scope->organizationId],
        )->queryColumn();
        $assignment['files'] = $this->files(
            "f.assignment_id=CAST(:id AS uuid) AND f.purpose='material'",
            [':id' => $assignment['id'], ':org' => $scope->organizationId],
        );

        return $assignment;
    }

    public function submissionView(Scope $scope, array $assignment, array $submission): array
    {
        $reviews = [];
        $teacherNames = [];
        foreach ($submission['reviews'] ?? [] as $entry) {
            $review = ActivityPayload::assoc($entry);
            $teacher = PostgresValue::text($review['teacherAccountId']);
            if (!array_key_exists($teacher, $teacherNames)) {
                $person = $this->accounts->findById($teacher)?->personId;
                $teacherNames[$teacher] = $person === null ? null : $this->access->personName($person);
            }
            $review['teacherName'] = $teacherNames[$teacher];
            $reviews[] = $review;
        }
        $submission['reviews'] = $reviews;
        $submission['files'] = $this->files(
            'f.recipient_id=CAST(:id AS uuid)',
            [':id' => $submission['recipientId'], ':org' => $scope->organizationId],
        );
        $versions = [];
        foreach ($submission['versions'] ?? [] as $entry) {
            $version = ActivityPayload::assoc($entry);
            $version['files'] = $this->files(
                'f.id IN (SELECT file_id FROM education.homework_version_files WHERE version_id=CAST(:id AS uuid))',
                [':id' => $version['id'], ':org' => $scope->organizationId],
            );
            $version['activityResult'] = $this->result($version['activityAttemptId'] ?? null, $scope);
            $versions[] = $version;
        }
        $submission['versions'] = $versions;
        $submission['currentVersion'] = $versions === [] ? null : $versions[array_key_last($versions)];
        $submission['selectedActivityResult'] = $this->result($submission['selectedActivityAttemptId'] ?? null, $scope);

        return $submission;
    }

    public function changed(Scope $scope, string $event, array $assignment, ?array $submission = null, ?array $addedStudentIds = null): void
    {
        $id = (string) $assignment['id'];
        if (in_array($event, ['published', 'recipient_added'], true)) {
            $exercise = in_array($assignment['type'], ['typing', 'activity'], true);
            if ($exercise) {
                $this->availability->lockEnabled($scope->organizationId, (string) $assignment['activityCode']);
            }
            $filterStudents = $event === 'recipient_added'
                ? array_values(array_filter($addedStudentIds ?? [], static fn(mixed $value): bool => is_string($value) && $value !== ''))
                : [];
            if ($event === 'recipient_added' && $filterStudents === []) {
                return;
            }
            $params = [':id' => $id, ':org' => $scope->organizationId];
            $filter = '';
            if ($filterStudents !== []) {
                $filter = ' AND r.student_id = ANY(CAST(:students AS uuid[]))';
                $params[':students'] = '{' . implode(',', $filterStudents) . '}';
            }
            $recipients = $this->db->createCommand(
                'SELECT r.id::text,r.student_id::text,r.person_id::text,r.activity_assignment_id
                 FROM education.homework_recipients r
                 WHERE r.assignment_id=CAST(:id AS uuid) AND r.organization_id=CAST(:org AS uuid)' . $filter
                    . ($exercise ? ' ORDER BY r.id FOR UPDATE' : ''),
                $params,
            )->queryAll();
            if ($exercise) {
                $students = [];
                foreach ($recipients as $row) {
                    if ($row['activity_assignment_id'] === null) {
                        $students[] = (string) $row['student_id'];
                    }
                }
                if ($students !== []) {
                    $this->assignRecipients($scope, $assignment, $students);
                }
            }
            foreach ($recipients as $recipient) {
                $this->notify(
                    $scope,
                    (string) $recipient['person_id'],
                    'assigned',
                    $assignment,
                    '/student/homework/' . $id,
                    'published:' . $id . ':' . PostgresValue::text($recipient['id']),
                );
            }
        }
        $this->parents->homework($scope, $event, $assignment, $submission, $addedStudentIds);
        if ($event === 'deadline_changed') {
            $recipients = $this->db->createCommand(
                'SELECT person_id::text, activity_assignment_id::text, student_id::text
                 FROM education.homework_recipients WHERE assignment_id=CAST(:id AS uuid)
                 AND organization_id=CAST(:org AS uuid)',
                [':id' => $id, ':org' => $scope->organizationId],
            )->queryAll();
            $targets = [];
            foreach ($recipients as $r) {
                if (is_string($r['activity_assignment_id'])) {
                    $targets[$r['activity_assignment_id']] = (string) $r['student_id'];
                }
            }
            if ($targets !== []) {
                $dueAt = $assignment['dueAt'];
                $this->authoring->rescheduleHomeworkAssignments(
                    $scope->identity(),
                    $scope->organizationId,
                    $id,
                    $targets,
                    $dueAt === null ? null : PostgresValue::text($dueAt),
                );
            }
            foreach ($recipients as $r) {
                $this->notify(
                    $scope,
                    (string) $r['person_id'],
                    $event,
                    $assignment,
                    '/student/homework/' . $id,
                    $event . ':' . $id . ':' . (string) $assignment['version'],
                );
            }
        }
        if ($submission === null) {
            return;
        }
        if ($event === 'submitted') {
            $version = PostgresValue::row($submission['currentVersion']);
            $versionId = PostgresValue::text($version['id']);
            $this->db->createCommand(
                'INSERT INTO education.homework_version_files(version_id,file_id)
                 SELECT CAST(:version AS uuid),file_id FROM education.homework_draft_files WHERE recipient_id=CAST(:recipient AS uuid)
                 ON CONFLICT DO NOTHING',
                [':version' => $versionId, ':recipient' => $submission['recipientId']],
            )->execute();
            $this->notify(
                $scope,
                (string) $assignment['authorPersonId'],
                $event,
                $assignment,
                '/homework/' . $id,
                'submitted:' . $versionId,
            );
        }
        if (in_array($event, ['returned', 'reviewed'], true)) {
            if ($event === 'returned') {
                $this->db->createCommand(
                    'UPDATE education.homework_submissions SET selected_activity_attempt_id=NULL
                     WHERE id=CAST(:id AS uuid)',
                    [':id' => $submission['id']],
                )->execute();
            }
            $person = $this->db->createCommand(
                'SELECT person_id::text FROM education.homework_recipients WHERE id=CAST(:id AS uuid)',
                [':id' => $submission['recipientId']],
            )->queryScalar();
            $this->notify(
                $scope,
                (string) $person,
                $event,
                $assignment,
                '/student/homework/' . $id,
                $event . ':' . PostgresValue::text($submission['id']) . ':' . (string) $submission['version'],
            );
        }
        if ($event === 'reviewed') {
            $this->achievements->recordHomework($scope, (string) $submission['id']);
            $this->awards->notify($scope, (string) $submission['studentId']);
        }
    }

    /** @return array{id:string,config:array<string,mixed>} */
    private function resolveActivity(Scope $scope, array $assignment): array
    {
        $code = (string) $assignment['activityCode'];
        if (!$this->activityPlugins->has($code)) {
            throw new EducationError(422, 'activity_unavailable');
        }
        $rawConfig = ActivityPayload::assoc($assignment['activityConfig'] ?? null);
        $canonicalConfig = ActivityCode::toCanonicalConfig($this->activityPlugins, $code, $rawConfig, false);
        $identity = $scope->identity();
        $org = $scope->organizationId;
        $target = $canonicalConfig['assessmentId'] ?? null;
        if (!is_string($target)) {
            $target = (string) $this->catalog->bootstrapPluginActivity($identity, $org, $code)['id'];
        }
        unset($canonicalConfig['assessmentId'], $canonicalConfig['maxAttempts']);
        if (in_array($code, ['platform-typing', 'platform-logic'], true)) {
            $canonicalConfig['minAccuracy'] ??= 0;
        }

        return ['id' => $target, 'config' => $canonicalConfig];
    }

    /** @param list<string> $students */
    private function assignRecipients(Scope $scope, array $assignment, array $students): void
    {
        $activity = $this->resolveActivity($scope, $assignment);
        $assigned = $this->authoring->assignHomeworkRecipients(
            $scope->identity(),
            $scope->organizationId,
            $activity['id'],
            $students,
            is_string($assignment['dueAt']) ? $assignment['dueAt'] : null,
            $activity['config'],
            (string) $assignment['activityCode'],
        );
        $linked = $this->db->createCommand(
            'UPDATE education.homework_recipients r SET activity_assignment_id=t.value::uuid
             FROM jsonb_each_text(CAST(:assigned AS jsonb)) t
             WHERE r.assignment_id=CAST(:id AS uuid) AND r.organization_id=CAST(:org AS uuid)
               AND r.student_id=t.key::uuid AND r.activity_assignment_id IS NULL',
            [':assigned' => json_encode($assigned, JSON_THROW_ON_ERROR), ':id' => $assignment['id'], ':org' => $scope->organizationId],
        )->execute();
        if ($linked !== count($students)) {
            throw new EducationError(409, 'assignment_unavailable');
        }
    }

    private function files(string $where, array $params): array
    {
        return $this->db->createCommand(
            'SELECT f.id::text,f.name,f.mime,f.size_bytes AS "sizeBytes",f.created_at::text AS "createdAt"
             FROM education.homework_files f WHERE f.organization_id=CAST(:org AS uuid) AND ' . $where . ' ORDER BY f.created_at,f.id',
            $params,
        )->queryAll();
    }

    private function result(mixed $attempt, Scope $scope): ?array
    {
        return is_string($attempt)
            ? $this->activityResults->forAttempt($scope->organizationId, $attempt, publishedOnly: $scope->studentId !== null)
            : null;
    }

    private function notify(Scope $scope, string $person, string $event, array $assignment, string $path, string $key): void
    {
        $kind = match ($event) {
            'assigned' => 'homework_published',
            'deadline_changed' => 'homework_deadline_changed',
            'submitted' => 'homework_submitted',
            'returned' => 'homework_returned',
            default => 'homework_reviewed',
        };
        $title = (string) $assignment['title'];
        $this->notifications->notify(
            organizationId: $scope->organizationId,
            personId: $person,
            request: new NotificationRequest(
                category: 'homework',
                kind: $kind,
                title: $title,
                body: '',
                resourceType: 'homework',
                resourceId: (string) $assignment['id'],
                resourcePath: $path,
                eventKey: 'homework:' . $key,
            ),
        );
    }
}
