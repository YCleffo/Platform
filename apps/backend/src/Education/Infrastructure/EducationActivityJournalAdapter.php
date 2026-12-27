<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityReadProjection;
use App\Activity\Application\ActivityResultListenerInterface;
use App\Education\Application\AchievementService;
use App\Education\Application\HomeworkAttemptLinker;
use App\Education\Application\Scope;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Education domain adapter that projects Universal Activity Engine evaluation & publication
 * into the Education electronic journal (education.activity_journal_sync & education.lesson_results).
 * Strictly separates activity points, completion percentage, and educational grade.
 * Idempotent on repeated event delivery.
 */
final readonly class EducationActivityJournalAdapter implements ActivityResultListenerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private HomeworkAttemptLinker $homeworkLinker,
        private ParentNotifications $parentNotifications,
        private AchievementService $achievements,
        private ActivityAwardNotifications $awards,
    ) {}

    public function onResultChanged(string $organizationId, string $attemptId, array $attemptData): void
    {
        $participantPersonId = (string) $attemptData['participantPersonId'];
        $activityId = (string) $attemptData['activityId'];
        $assignmentId = $attemptData['assignmentId'] === null ? null : (string) $attemptData['assignmentId'];
        $revision = (int) $attemptData['revision'];

        // The port is called with the Activity row already locked. One committed revision
        // covers all effects; stale or repeated delivery must not retract a later result.
        $previous = $this->db->createCommand(
            'SELECT delivery_key, student_id::text AS "studentId" FROM education.activity_journal_sync
             WHERE organization_id = CAST(:org AS uuid) AND attempt_id = CAST(:attempt AS uuid)',
            [':org' => $organizationId, ':attempt' => $attemptId],
        )->queryOne();
        $lastDelivery = is_array($previous) ? (string) $previous['delivery_key'] : null;
        $previousStudent = is_array($previous) ? (string) $previous['studentId'] : null;
        if (is_string($lastDelivery) && str_starts_with($lastDelivery, $attemptId . ':')
            && (int) substr($lastDelivery, strlen($attemptId) + 1) >= $revision) {
            return;
        }

        $lessonId = $this->resolveLessonId($organizationId, $assignmentId);
        $student = $this->db->createCommand(
            'SELECT s.id::text AS id, sa.account_id::text AS "studentAccountId"
             FROM education.students s
             LEFT JOIN education.student_accounts sa
                ON sa.student_id = s.id AND sa.organization_id = s.organization_id
                AND sa.person_id = s.person_id AND sa.revoked_at IS NULL
             LEFT JOIN education.homework_recipients r
                ON r.activity_assignment_id = CAST(:assignment AS uuid)
                AND r.organization_id = s.organization_id AND r.person_id = s.person_id
             LEFT JOIN education.lessons l
                ON l.id = CAST(:lesson AS uuid) AND l.organization_id = s.organization_id
             WHERE s.organization_id = CAST(:org AS uuid) AND s.person_id = CAST(:person AS uuid)
               AND CASE WHEN r.id IS NOT NULL THEN s.id = r.student_id
                        WHEN l.id IS NOT NULL THEN s.owner_account_id = l.owner_account_id
                        WHEN CAST(:previousStudent AS uuid) IS NOT NULL THEN s.id = CAST(:previousStudent AS uuid)
                        ELSE sa.account_id = CAST(:participantAccount AS uuid) END
             ORDER BY s.id
             LIMIT 2',
            [
                ':org' => $organizationId, ':person' => $participantPersonId, ':assignment' => $assignmentId,
                ':lesson' => $lessonId, ':participantAccount' => $attemptData['participantAccountId'],
                ':previousStudent' => $previousStudent,
            ],
        )->queryAll();
        if ($student === []) {
            return; // The Activity is not bound to an Education student.
        }
        if (count($student) !== 1) {
            throw new \LogicException('Activity result has an ambiguous Education student binding.');
        }
        $studentId = (string) $student[0]['id'];
        $studentAccountId = $student[0]['studentAccountId'];
        $scope = is_string($studentAccountId) ? new Scope(
            $organizationId,
            $studentAccountId,
            $participantPersonId,
            'ru-RU',
            'UTC',
            $studentId,
        ) : null;

        $state = (string) $attemptData['state'];
        $isEvaluated = (bool) $attemptData['isEvaluated'];
        $isResult = in_array($state, ['EVALUATED', 'COMPLETED'], true) || ($state === 'EXPIRED' && $isEvaluated);
        $published = $isResult && (bool) $attemptData['resultsPublished'];
        $rawScore = $published && is_numeric($attemptData['rawScore']) ? round((float) $attemptData['rawScore'], 2) : null;
        $maxScore = $published && is_numeric($attemptData['maxScore']) ? round((float) $attemptData['maxScore'], 2) : null;
        $percentage = $published && is_numeric($attemptData['percentage']) ? round((float) $attemptData['percentage'], 2) : null;
        $grade = self::mapEducationalGrade($state, $percentage, (bool) $attemptData['passed']);
        $lessonResultId = null;

        if ($scope !== null && $published && $assignmentId !== null) {
            $this->homeworkLinker->finished($scope, $attemptId);
        }
        if (!$published) {
            if ($assignmentId !== null) {
                $this->homeworkLinker->retract($organizationId, $attemptId);
            }
            $this->restoreLessonResult($organizationId, $attemptId);
        } elseif ($lessonId !== null && $grade !== 'pending') {
            $lessonResultId = $this->syncToLessonResult(
                $organizationId,
                $lessonId,
                $studentId,
                $attemptId,
                $grade,
                (string) $attemptData['activityTitle'],
                $rawScore,
                $maxScore,
                $percentage,
            );
        }

        if ($scope !== null && $published && $state !== 'EXPIRED') {
            $this->achievements->recordAttempt($scope, $attemptId);
            $this->parentNotifications->activity($scope, $studentId, $attemptId);
            $this->awards->notify($scope, $studentId);
        } elseif (is_string($lastDelivery) || $state === 'INVALIDATED') {
            $this->achievements->reconcileForStudent($organizationId, $studentId);
        }

        // Persist the completion marker last. On any required failure the marker,
        // projections, notifications and result transition roll back together.
        $this->db->createCommand(
            'INSERT INTO education.activity_journal_sync (
                organization_id, attempt_id, activity_id, student_id, lesson_id, lesson_result_id,
                activity_raw_score, activity_max_score, completion_percentage, educational_grade, delivery_key, synced_at, updated_at
             ) VALUES (
                CAST(:org AS uuid), CAST(:att AS uuid), CAST(:act AS uuid), CAST(:stu AS uuid),
                CAST(:les AS uuid), CAST(:lres AS uuid), :raw, :max, :pct, :grade, :dkey, now(), now()
             )
             ON CONFLICT (organization_id, attempt_id) DO UPDATE SET
                lesson_id = COALESCE(EXCLUDED.lesson_id, education.activity_journal_sync.lesson_id),
                lesson_result_id = COALESCE(EXCLUDED.lesson_result_id, education.activity_journal_sync.lesson_result_id),
                activity_raw_score = EXCLUDED.activity_raw_score,
                activity_max_score = EXCLUDED.activity_max_score,
                completion_percentage = EXCLUDED.completion_percentage,
                educational_grade = EXCLUDED.educational_grade,
                delivery_key = EXCLUDED.delivery_key,
                updated_at = now()',
            [
                ':org' => $organizationId, ':att' => $attemptId, ':act' => $activityId, ':stu' => $studentId,
                ':les' => $lessonId, ':lres' => $lessonResultId, ':raw' => $rawScore, ':max' => $maxScore,
                ':pct' => $percentage, ':grade' => $grade, ':dkey' => $attemptId . ':' . $revision,
            ],
        )->execute();
    }

    public static function mapEducationalGrade(string $state, ?float $percentage, bool $passed): string
    {
        if (!in_array($state, ['EVALUATED', 'COMPLETED', 'EXPIRED'], true) || $percentage === null) {
            return 'pending';
        }
        if ($passed && $percentage >= 80.0) {
            return 'mastered';
        }
        if ($passed || $percentage >= 50.0) {
            return 'developing';
        }
        return 'needs_support';
    }

    private function resolveLessonId(string $organizationId, ?string $assignmentId): ?string
    {
        if ($assignmentId === null) {
            return null;
        }
        $targets = ActivityReadProjection::assignmentTargets($organizationId);
        $row = $this->db->createCommand(
            "SELECT target_type AS \"targetType\", target_id::text AS \"targetId\"
             FROM ({$targets->sql}) targets
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)",
            [...$targets->params, ':id' => $assignmentId, ':org' => $organizationId],
        )->queryOne();

        if (is_array($row) && (string) ($row['targetType'] ?? '') === 'lesson') {
            return (string) $row['targetId'];
        }

        $hwLesson = $this->db->createCommand(
            'SELECT ha.lesson_id::text
             FROM education.homework_recipients hr
             JOIN education.homework_assignments ha ON ha.id = hr.assignment_id AND ha.organization_id = hr.organization_id
             WHERE hr.organization_id = CAST(:org AS uuid)
               AND (hr.activity_assignment_id = CAST(:aid AS uuid) OR hr.assignment_id = CAST(:aid AS uuid))
               AND ha.lesson_id IS NOT NULL
             LIMIT 1',
            [':org' => $organizationId, ':aid' => $assignmentId],
        )->queryScalar();

        return is_string($hwLesson) && $hwLesson !== '' ? $hwLesson : null;
    }

    private function syncToLessonResult(
        string $organizationId,
        string $lessonId,
        string $studentId,
        string $attemptId,
        string $status,
        string $title,
        ?float $rawScore,
        ?float $maxScore,
        ?float $percentage,
    ): ?string {
        return $this->db->transaction(function () use ($organizationId, $lessonId, $studentId, $attemptId, $status, $title, $rawScore, $maxScore, $percentage): ?string {
            $lesson = $this->db->createCommand(
                "SELECT l.id::text, l.owner_account_id::text AS \"ownerAccountId\", l.status
                 FROM education.lessons l
                 WHERE l.id = CAST(:lid AS uuid) AND l.organization_id = CAST(:org AS uuid) AND l.status = 'completed'
                 FOR UPDATE OF l",
                [':lid' => $lessonId, ':org' => $organizationId],
            )->queryOne();
            if (!is_array($lesson)) {
                return null;
            }

            $ownerAccountId = (string) $lesson['ownerAccountId'];
            $studentExists = $this->db->createCommand(
                'SELECT 1 FROM education.students WHERE id = CAST(:sid AS uuid) AND organization_id = CAST(:org AS uuid) AND owner_account_id = CAST(:owner AS uuid)',
                [':sid' => $studentId, ':org' => $organizationId, ':owner' => $ownerAccountId],
            )->queryScalar();
            if ($studentExists === false) {
                return null;
            }

            // Regrading or late publication of an earlier attempt must not replace
            // a newer already visible result for the same student and lesson.
            $timeline = ActivityReadProjection::attemptTimeline($organizationId);
            $newer = $this->db->createCommand(
                "SELECT 1 FROM education.activity_journal_sync s
                 JOIN ({$timeline->sql}) a ON a.id = s.attempt_id AND a.organization_id = s.organization_id
                 JOIN ({$timeline->sql}) delivered ON delivered.id = CAST(:att AS uuid) AND delivered.organization_id = a.organization_id
                 WHERE s.organization_id = CAST(:org AS uuid) AND s.lesson_id = CAST(:les AS uuid)
                   AND s.student_id = CAST(:stu AS uuid) AND s.lesson_result_id IS NOT NULL
                   AND a.published
                   AND (a.started_at, a.id) > (delivered.started_at, delivered.id)
                 LIMIT 1",
                [...$timeline->params, ':org' => $organizationId, ':les' => $lessonId, ':stu' => $studentId, ':att' => $attemptId],
            )->queryScalar();
            if ($newer !== false) {
                return null;
            }

            $scorePart = ($rawScore !== null && $maxScore !== null && $percentage !== null)
                ? "{$rawScore}/{$maxScore} ({$percentage}%)"
                : ($percentage !== null ? "{$percentage}%" : '');
            $comment = mb_substr(trim("{$title}: {$scorePart}"), 0, 1000);

            $existing = $this->db->createCommand(
                'SELECT id::text, status, comment FROM education.lesson_results
                 WHERE lesson_id = CAST(:lid AS uuid) AND student_id = CAST(:sid AS uuid)
                 FOR UPDATE',
                [':lid' => $lessonId, ':sid' => $studentId],
            )->queryOne();

            if (is_array($existing) && (string) $existing['status'] === $status && (string) ($existing['comment'] ?? '') === $comment) {
                // Idempotent replay: nothing changed, do not append duplicate revision
                return (string) $existing['id'];
            }

            // The teacher has already corrected the mark this attempt gave. Only the teacher changes it from now on.
            if (is_array($existing) && $this->db->createCommand(
                'SELECT latest.source_activity_attempt_id IS NULL AND EXISTS (
                     SELECT 1 FROM education.result_revisions own
                     WHERE own.organization_id = latest.organization_id AND own.result_id = latest.result_id
                       AND own.source_activity_attempt_id = CAST(:att AS uuid))
                 FROM education.result_revisions latest
                 WHERE latest.organization_id = CAST(:org AS uuid) AND latest.result_id = CAST(:result AS uuid)
                 ORDER BY latest.revised_at DESC, latest.id DESC LIMIT 1',
                [':att' => $attemptId, ':org' => $organizationId, ':result' => (string) $existing['id']],
            )->queryScalar() === true) {
                return (string) $existing['id'];
            }

            $resultId = (string) $this->db->createCommand(
                'INSERT INTO education.lesson_results (organization_id, owner_account_id, lesson_id, student_id, status, comment)
                 VALUES (CAST(:org AS uuid), CAST(:owner AS uuid), CAST(:lid AS uuid), CAST(:sid AS uuid), :status, :comment)
                 ON CONFLICT (lesson_id, student_id) DO UPDATE SET status = EXCLUDED.status, comment = EXCLUDED.comment, updated_at = now()
                 RETURNING id::text',
                [
                    ':org' => $organizationId,
                    ':owner' => $ownerAccountId,
                    ':lid' => $lessonId,
                    ':sid' => $studentId,
                    ':status' => $status,
                    ':comment' => $comment,
                ],
            )->queryScalar();

            $this->db->createCommand(
                'INSERT INTO education.result_revisions (organization_id, owner_account_id, result_id, status, comment, revised_by_account_id, source_activity_attempt_id)
                 VALUES (CAST(:org AS uuid), CAST(:owner AS uuid), CAST(:rid AS uuid), :status, :comment, CAST(:owner AS uuid), CAST(:attempt AS uuid))',
                [
                    ':org' => $organizationId,
                    ':owner' => $ownerAccountId,
                    ':rid' => $resultId,
                    ':status' => $status,
                    ':comment' => $comment,
                    ':attempt' => $attemptId,
                ],
            )->execute();

            return $resultId;
        });
    }

    private function restoreLessonResult(string $organizationId, string $attemptId): void
    {
        $this->db->transaction(function () use ($organizationId, $attemptId): void {
            $source = [':org' => $organizationId, ':attempt' => $attemptId];
            // Use the same lesson-then-result lock order as publication and manual grading.
            $lesson = $this->db->createCommand(
                'SELECT l.id FROM education.activity_journal_sync s
                 JOIN education.lessons l ON l.id = s.lesson_id AND l.organization_id = s.organization_id
                 WHERE s.organization_id = CAST(:org AS uuid) AND s.attempt_id = CAST(:attempt AS uuid)
                 FOR UPDATE OF l',
                $source,
            )->queryScalar();
            if ($lesson === false) {
                return;
            }
            $result = $this->db->createCommand(
                'SELECT r.id::text, r.status, r.comment, r.owner_account_id::text AS owner
                 FROM education.activity_journal_sync s
                 JOIN education.lesson_results r ON r.id = s.lesson_result_id AND r.organization_id = s.organization_id
                 WHERE s.organization_id = CAST(:org AS uuid) AND s.attempt_id = CAST(:attempt AS uuid)
                 FOR UPDATE OF r',
                $source,
            )->queryOne();
            if (!is_array($result)) {
                return;
            }
            $params = [':org' => $organizationId, ':result' => (string) $result['id']];
            $latest = $this->db->createCommand(
                'SELECT status, comment, source_activity_attempt_id::text AS source
                 FROM education.result_revisions
                 WHERE organization_id = CAST(:org AS uuid) AND result_id = CAST(:result AS uuid)
                 ORDER BY revised_at DESC, id DESC LIMIT 1',
                $params,
            )->queryOne();
            if (!is_array($latest) || $latest['source'] !== $attemptId
                || $latest['status'] !== $result['status'] || $latest['comment'] !== $result['comment']) {
                return;
            }

            $timeline = ActivityReadProjection::attemptTimeline($organizationId);
            $visible = $this->db->createCommand(
                "SELECT v.status, v.comment, v.source_activity_attempt_id::text AS source
                 FROM education.result_revisions v
                 LEFT JOIN ({$timeline->sql}) a ON a.id = v.source_activity_attempt_id AND a.organization_id = v.organization_id
                 WHERE v.organization_id = CAST(:org AS uuid) AND v.result_id = CAST(:result AS uuid)
                   AND (v.source_activity_attempt_id IS NULL OR a.published)
                 ORDER BY v.revised_at DESC, v.id DESC LIMIT 1",
                [...$timeline->params, ...$params],
            )->queryOne();
            $values = [
                ':status' => is_array($visible) ? (string) $visible['status'] : 'pending',
                ':comment' => is_array($visible) ? $visible['comment'] : null,
            ];
            $this->db->createCommand(
                'UPDATE education.lesson_results SET status = :status, comment = :comment, updated_at = now()
                 WHERE organization_id = CAST(:org AS uuid) AND id = CAST(:result AS uuid)',
                [...$params, ...$values],
            )->execute();
            $this->db->createCommand(
                'INSERT INTO education.result_revisions (organization_id, owner_account_id, result_id, status, comment, revised_by_account_id, source_activity_attempt_id)
                 VALUES (CAST(:org AS uuid), CAST(:owner AS uuid), CAST(:result AS uuid), :status, :comment, CAST(:owner AS uuid), CAST(:source AS uuid))',
                [...$params, ...$values, ':owner' => (string) $result['owner'], ':source' => is_array($visible) ? $visible['source'] : null],
            )->execute();
        });
    }
}
