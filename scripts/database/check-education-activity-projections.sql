-- Use on a restored copy. Requires psql -v organization=<organization UUID>.
-- Candidate list only: a current attachment or valid public grade may be inapplicable.
\set ON_ERROR_STOP on
BEGIN READ ONLY;
SET LOCAL statement_timeout = '30s';

WITH eligible AS (
    SELECT a.id, a.organization_id, a.revision, a.state, a.started_at,
           student.id AS student_id, link.account_id AS student_account_id, hr.id AS recipient_id
    FROM activity.attempts a
    LEFT JOIN education.homework_recipients hr
        ON hr.activity_assignment_id = a.assignment_id AND hr.organization_id = a.organization_id
        AND hr.person_id = a.participant_person_id
    LEFT JOIN activity.assignments aa
        ON aa.id = a.assignment_id AND aa.organization_id = a.organization_id AND aa.target_type = 'lesson'
    LEFT JOIN education.lessons l ON l.id = aa.target_id AND l.organization_id = a.organization_id
    JOIN education.students student
        ON student.organization_id = a.organization_id AND student.person_id = a.participant_person_id
    LEFT JOIN education.student_accounts link
        ON link.student_id = student.id AND link.organization_id = a.organization_id
        AND link.person_id = a.participant_person_id AND link.revoked_at IS NULL
    WHERE a.organization_id = CAST(:'organization' AS uuid)
      AND a.state IN ('EVALUATED', 'COMPLETED', 'EXPIRED') AND a.results_published_at IS NOT NULL
      AND CASE WHEN hr.id IS NOT NULL THEN student.id = hr.student_id
               WHEN l.id IS NOT NULL THEN student.owner_account_id = l.owner_account_id
               ELSE link.account_id = a.participant_account_id END
), candidate AS (
    SELECT a.id, a.revision,
        js.delivery_key IS DISTINCT FROM (a.id::text || ':' || a.revision::text) AS stale_journal_marker,
        a.student_account_id IS NOT NULL AND a.state <> 'EXPIRED' AND NOT EXISTS (
            SELECT 1 FROM education.achievement_events e
            WHERE e.organization_id = a.organization_id AND e.student_id = a.student_id
            AND e.source_type = 'attempt' AND e.source_id = a.id AND e.revoked_at IS NULL
        ) AS missing_achievement_source,
        a.student_account_id IS NOT NULL AND EXISTS (
            SELECT 1 FROM education.homework_recipients r
            JOIN education.homework_assignments h ON h.id = r.assignment_id AND h.organization_id = a.organization_id
            LEFT JOIN education.homework_submissions s ON s.recipient_id = r.id
            WHERE r.id = a.recipient_id AND h.status = 'PUBLISHED'
            AND (s.id IS NULL OR s.state IN ('IN_PROGRESS', 'RETURNED'))
            AND NOT EXISTS (
                SELECT 1 FROM education.homework_reviews rv
                WHERE rv.submission_id = s.id AND rv.decision = 'returned' AND rv.created_at >= a.started_at
            )
            AND NOT EXISTS (
                SELECT 1 FROM education.homework_attempt_links al WHERE al.attempt_id = a.id AND al.recipient_id = r.id
            )
        ) AS missing_homework_link
    FROM eligible a
    LEFT JOIN education.activity_journal_sync js ON js.organization_id = a.organization_id AND js.attempt_id = a.id
)
SELECT id, revision, stale_journal_marker, missing_achievement_source, missing_homework_link
FROM candidate
WHERE stale_journal_marker OR missing_achievement_source OR missing_homework_link
ORDER BY id;

ROLLBACK;
