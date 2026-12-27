<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityReadProjection;
use App\Activity\Application\ActivityPluginRegistry;
use App\Activity\Application\ActivityPluginAvailability;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class HomeworkAttemptLinker
{
    public function __construct(
        private ConnectionInterface $db,
        private HomeworkService $homework,
        private ActivityPluginRegistry $activityPlugins,
        private ActivityResultView $activityResults,
        private EducationAccess $access,
        private ActivityPluginAvailability $availability,
    ) {}

    public function finished(Scope $scope, string $attemptId): void
    {
        $timeline = ActivityReadProjection::attemptTimeline($scope->organizationId);
        $row = $this->db->createCommand(
            'SELECT r.assignment_id::text
             FROM (' . $timeline->sql . ') a
             JOIN education.homework_recipients r ON r.activity_assignment_id = a.assignment_id
             JOIN education.homework_assignments h ON h.id = r.assignment_id AND h.organization_id = r.organization_id
             WHERE a.id = CAST(:id AS uuid)
               AND a.organization_id = CAST(:org AS uuid)
               AND a.participant_person_id = CAST(:person AS uuid)
               AND r.organization_id = a.organization_id
               AND r.student_id = CAST(:student AS uuid)
               AND r.person_id = a.participant_person_id AND h.status = \'PUBLISHED\'',
            [...$timeline->params, ':id' => $attemptId, ':org' => $scope->organizationId, ':person' => $scope->personId, ':student' => $scope->studentId],
        )->queryOne();

        if (is_array($row)) {
            $this->link($scope, (string) $row['assignment_id'], $attemptId, automatic: true);
        }
    }

    public function attach(Scope $scope, string $assignmentId, string $attemptId): array
    {
        return $this->db->transaction(function () use ($scope, $assignmentId, $attemptId): array {
            $this->homework->read('student_detail', $scope, [], $assignmentId);
            $this->link($scope, $assignmentId, $attemptId, automatic: false);
            return $this->homework->read('student_detail', $scope, [], $assignmentId);
        });
    }

    /**
     * An automatic link records a result the server already accepted, so the learner's current membership
     * and role do not matter. Attaching by request is authorized by the caller.
     */
    private function link(Scope $scope, string $assignmentId, string $attemptId, bool $automatic): void
    {
        $this->db->transaction(function () use ($scope, $assignmentId, $attemptId, $automatic): void {
            // Starting a homework attempt takes the homework locks first. The
            // result path already holds the Activity lock: fail and roll back
            // instead of waiting in the opposite order.
            $lock = $automatic ? ' FOR UPDATE NOWAIT' : ' FOR UPDATE';
            $assignment = $this->db->createCommand(
                'SELECT status FROM education.homework_assignments WHERE id=CAST(:id AS uuid)
                 AND organization_id=CAST(:org AS uuid)' . $lock,
                [':id' => $assignmentId, ':org' => $scope->organizationId],
            )->queryScalar();
            if ($automatic && $assignment !== 'PUBLISHED') {
                return; // No longer applicable, for example after an archive.
            }
            ['recipient' => $recipient, 'submission' => $submission] = $this->homework->recipientWork($scope, $assignmentId);
            $editable = $assignment === 'PUBLISHED' && in_array($submission['state'] ?? null, ['NOT_STARTED', 'IN_PROGRESS', 'RETURNED'], true);
            if ($automatic && !$editable) {
                return;
            }
            $recipientId = (string) $recipient['id'];

            // The same lock serializes attach, submit and attempt-start limits.
            $this->db->createCommand(
                'SELECT id FROM education.homework_recipients WHERE id=CAST(:id AS uuid)' . $lock,
                [':id' => $recipientId],
            )->queryOne();

            $cleanAttemptId = Input::uuid($attemptId);
            $published = ActivityReadProjection::publishedWork($scope->organizationId);
            $row = $this->db->createCommand(
                "SELECT a.id::text, a.activity_id::text AS \"activityId\", a.state,
                        a.runtime_config, h.activity_config, a.plugin_code AS activity_code
                 FROM ({$published->sql}) a
                 JOIN education.homework_recipients r ON r.activity_assignment_id = a.assignment_id
                 JOIN education.homework_assignments h ON h.id = r.assignment_id
                 WHERE a.id = CAST(:attempt AS uuid)
                   AND r.id = CAST(:recipient AS uuid)
                   AND a.organization_id = CAST(:org AS uuid)
                   AND a.participant_person_id = CAST(:person AS uuid)
                   AND r.organization_id = a.organization_id AND r.person_id = a.participant_person_id",
                [
                    ...$published->params, ':attempt' => $cleanAttemptId,
                    ':recipient' => $recipientId,
                    ':org' => $scope->organizationId,
                    ':person' => $scope->personId,
                ],
            )->queryOne();

            if (!is_array($row)) {
                throw new EducationError(404, 'activity_result_not_found');
            }
            foreach (['homework' => $assignmentId, 'attempt' => $cleanAttemptId] as $type => $resource) {
                if (!$this->access->resourceAllowed($scope->personId, $type, $resource)) {
                    if ($automatic && $row['state'] === 'EXPIRED') {
                        return; // The deadline still closes the attempt, restricted homework stays as it was.
                    }
                    throw new EducationError(403, 'processing_restricted');
                }
            }

            $attemptConfig = Input::json($row['runtime_config']);
            $this->availability->lockEnabled($scope->organizationId, (string) $row['activity_code']);
            $assignedConfig = Input::json($row['activity_config']);
            if (
                !ActivityCode::matchesHomeworkConfig(
                    $this->activityPlugins,
                    (string) $row['activity_code'],
                    (string) $row['activityId'],
                    $attemptConfig,
                    $assignedConfig,
                )
                || $this->activityResults->forAttempt($scope->organizationId, $cleanAttemptId, publishedOnly: true) === null
            ) {
                if ($automatic) {
                    return; // The result does not prove this homework and must not block finishing the attempt.
                }
                throw new EducationError(404, 'activity_result_not_found');
            }

            $used = $this->db->createCommand(
                'SELECT 1 FROM education.homework_submission_versions WHERE activity_attempt_id=CAST(:id AS uuid)',
                [':id' => $cleanAttemptId],
            )->queryScalar();
            if ($used !== false) {
                $linked = $this->db->createCommand(
                    'SELECT 1 FROM education.homework_attempt_links WHERE attempt_id=CAST(:attempt AS uuid)
                     AND recipient_id=CAST(:recipient AS uuid)',
                    [':attempt' => $cleanAttemptId, ':recipient' => $recipientId],
                )->queryScalar();
                if ($linked !== false) {
                    return;
                }
                throw new EducationError(409, 'activity_result_used');
            }

            if (!$editable) {
                throw new EducationError(409, 'submission_not_editable');
            }
            $timeline = ActivityReadProjection::attemptTimeline($scope->organizationId);
            if (($submission['state'] ?? null) === 'RETURNED' && $this->db->createCommand(
                "SELECT 1 FROM education.homework_reviews r
                 JOIN ({$timeline->sql}) a ON a.id = CAST(:attempt AS uuid) AND a.organization_id = r.organization_id
                 WHERE r.submission_id = CAST(:submission AS uuid) AND r.decision = 'returned' AND a.started_at <= r.created_at
                 LIMIT 1",
                [...$timeline->params, ':attempt' => $cleanAttemptId, ':submission' => $submission['id'] ?? null],
            )->queryScalar() !== false) {
                if ($automatic) {
                    return; // A delayed publication is not new work after a return.
                }
                throw new EducationError(409, 'activity_result_used');
            }
            if (($submission['id'] ?? null) === null) {
                $this->homework->openSubmission($scope, $recipient, $submission);
            }

            $this->db->createCommand(
                'INSERT INTO education.homework_attempt_links(attempt_id,organization_id,recipient_id,answer_sequence)
                 VALUES(CAST(:attempt AS uuid),CAST(:org AS uuid),CAST(:recipient AS uuid),
                     (SELECT count(*)+1 FROM education.homework_submission_versions v JOIN education.homework_submissions s ON s.id=v.submission_id
                      WHERE s.recipient_id=CAST(:recipient AS uuid)))
                 ON CONFLICT(attempt_id) DO NOTHING',
                [':attempt' => $cleanAttemptId, ':org' => $scope->organizationId, ':recipient' => $recipientId],
            )->execute();

            $this->db->createCommand(
                'UPDATE education.homework_submissions s SET selected_activity_attempt_id=CAST(:attempt AS uuid)
                 WHERE s.recipient_id=CAST(:recipient AS uuid)
                   AND EXISTS (
                     SELECT 1 FROM education.homework_attempt_links l
                     WHERE l.attempt_id=CAST(:attempt AS uuid) AND l.recipient_id=s.recipient_id
                     AND l.answer_sequence=(SELECT count(*)+1 FROM education.homework_submission_versions v WHERE v.submission_id=s.id)
                   )
                   AND (NOT :automatic OR NOT EXISTS (
                     SELECT 1 FROM (' . $timeline->sql . ') newer JOIN (' . $timeline->sql . ') delivered ON delivered.id=CAST(:attempt AS uuid)
                     WHERE newer.id=s.selected_activity_attempt_id
                       AND (newer.started_at, newer.id) > (delivered.started_at, delivered.id)
                   ))',
                [...$timeline->params, ':attempt' => $cleanAttemptId, ':recipient' => $recipientId, ':automatic' => $automatic],
            )->execute();
        });
    }

    public function retract(string $organizationId, string $attemptId): void
    {
        $this->db->createCommand(
            'UPDATE education.homework_submissions SET selected_activity_attempt_id = NULL
             WHERE id IN (
                SELECT id FROM education.homework_submissions
                WHERE organization_id = CAST(:org AS uuid) AND selected_activity_attempt_id = CAST(:attempt AS uuid)
                FOR UPDATE NOWAIT
             )',
            [':org' => $organizationId, ':attempt' => $attemptId],
        )->execute();
    }
}
