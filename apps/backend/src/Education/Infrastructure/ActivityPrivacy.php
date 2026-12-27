<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityPrivacyService;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Runs in the authorized workspace transaction after releasing homework references. */
final readonly class ActivityPrivacy
{
    public function __construct(private ConnectionInterface $db, private ActivityPrivacyService $activities) {}

    /** @param list<string> $homeworkAssignments */
    public function erase(string $subject, array $homeworkAssignments): void
    {
        $params = [':subject' => $subject];
        /** @var list<string> $students */
        $students = $this->db->createCommand(<<<'SQL'
            SELECT id::text FROM education.students WHERE person_id = CAST(:subject AS uuid)
                OR owner_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
            SQL, $params)->queryColumn();
        $this->activities->releaseWorkspaceAssignments($subject, $students, $homeworkAssignments);

        // The frozen source still contains the original participant data. Remove every dependent
        // record before its attempt, including assessments and typing results predating generic results.
        $byStudent = 'student_id = ANY(CAST(:students AS uuid[]))';
        $studentParams = [':students' => '{' . implode(',', $students) . '}'];
        $attempts = 'SELECT id FROM education.activity_attempts WHERE ' . $byStudent;
        foreach ([
            'DELETE FROM education.achievement_unlocks WHERE ' . $byStudent,
            'DELETE FROM education.achievement_events WHERE ' . $byStudent,
            'DELETE FROM education.activity_journal_sync WHERE ' . $byStudent,
            'DELETE FROM education.logic_results WHERE attempt_id IN (' . $attempts . ')',
            'DELETE FROM education.typing_results WHERE attempt_id IN (' . $attempts . ')',
            'DELETE FROM education.activity_results WHERE attempt_id IN (' . $attempts . ')',
            'DELETE FROM education.activity_attempts WHERE ' . $byStudent,
            'DELETE FROM education.assessment_attempts WHERE ' . $byStudent,
        ] as $sql) {
            $this->db->createCommand($sql, $studentParams)->execute();
        }

        $assignments = 'SELECT id FROM education.activity_assignments WHERE ' . $byStudent . '
            OR owner_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
            OR group_id IN (SELECT id FROM education.groups WHERE owner_person_id = CAST(:subject AS uuid))
            OR id = ANY(CAST(:assignments AS uuid[]))';
        $params += $studentParams + [':assignments' => '{' . implode(',', $homeworkAssignments) . '}'];
        // Mirror Activity's ON DELETE SET NULL for surviving participants in the frozen source.
        $this->db->createCommand(
            'UPDATE education.activity_attempts SET assignment_id = NULL WHERE assignment_id IN (' . $assignments . ')',
            $params,
        )->execute();
        $this->db->createCommand('DELETE FROM education.activity_assignments WHERE id IN (' . $assignments . ')', $params)->execute();
    }
}
