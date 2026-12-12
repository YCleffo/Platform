-- Read-only preflight. A matching attempt UUID alone does not establish ownership.
DO $preflight$
BEGIN
    IF EXISTS (
        SELECT 1 FROM (
            -- Assessment Studio used one UUID in both source tables. 002 imported the
            -- assessment first. Accept its companion only for the same exercise and participant.
            SELECT a.id, a.organization_id, a.student_id,
                   CASE WHEN paired.id IS NULL THEN 'education_activity_attempt'
                        ELSE 'education_assessment_attempt' END AS source,
                   replace(d.code, 'kiberone-', 'platform-') AS plugin, paired.version_id
            FROM education.activity_attempts a
            JOIN education.activity_definitions d ON d.id = a.activity_id
            LEFT JOIN education.assessment_attempts paired
                ON d.code = 'platform-assessment' AND paired.id = a.id
               AND paired.organization_id = a.organization_id AND paired.student_id = a.student_id
               AND paired.assignment_id IS NOT DISTINCT FROM a.assignment_id
               AND paired.started_at = a.started_at AND paired.submitted_at IS NOT DISTINCT FROM a.finished_at
            UNION ALL
            SELECT id, organization_id, student_id, 'education_assessment_attempt', 'platform-assessment', version_id
            FROM education.assessment_attempts
        ) legacy
        WHERE NOT EXISTS (
            SELECT 1 FROM activity.attempts a
            JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
            JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = i.id
            JOIN education.students s ON s.organization_id = a.organization_id AND s.person_id = a.participant_person_id
            WHERE a.id = legacy.id AND a.organization_id = legacy.organization_id AND s.id = legacy.student_id
              AND a.source_legacy_id = legacy.id AND a.source_legacy_type = legacy.source
              AND i.plugin_code = legacy.plugin AND (legacy.version_id IS NULL OR legacy.version_id = a.version_id)
        )
    ) THEN
        RAISE EXCEPTION 'Education privacy: reconcile Activity imports, participants and versions before upgrade';
    END IF;
    IF EXISTS (
        SELECT 1 FROM (
            SELECT attempt_id, organization_id, student_id, 'platform-typing' AS plugin FROM education.typing_results
            UNION ALL
            SELECT attempt_id, organization_id, student_id, 'platform-logic' FROM education.logic_results
            UNION ALL
            SELECT attempt_id, organization_id, student_id, 'platform-' || type FROM education.activity_results
        ) result
        WHERE NOT EXISTS (
            SELECT 1 FROM education.activity_attempts a
            JOIN education.activity_definitions d ON d.id = a.activity_id
            WHERE a.id = result.attempt_id AND a.organization_id = result.organization_id
              AND a.student_id = result.student_id AND replace(d.code, 'kiberone-', 'platform-') = result.plugin
        )
    ) THEN
        RAISE EXCEPTION 'Education privacy: reconcile Activity result ownership before upgrade';
    END IF;
END $preflight$;

-- 002 sometimes copied the teacher's account, 004 could use a person UUID.
-- Preserve the verified participant. Never guess a replacement account.
UPDATE activity.attempts a SET participant_account_id = NULL
WHERE a.source_legacy_type IN ('education_activity_attempt', 'education_assessment_attempt')
  AND a.source_legacy_id = a.id AND a.participant_account_id IS NOT NULL
  AND (EXISTS (SELECT 1 FROM education.activity_attempts old WHERE old.id = a.id)
    OR EXISTS (SELECT 1 FROM education.assessment_attempts old WHERE old.id = a.id))
  AND NOT EXISTS (
      SELECT 1 FROM core.accounts c
      WHERE c.id = a.participant_account_id AND c.person_id = a.participant_person_id
  );

-- Keep the source snapshots intact. Restore only absent, confirmed fields.
-- Never import exercise_payload, result_payload, answer keys or reviewer notes into metrics.
WITH evidence AS (
    SELECT a.id,
           CASE WHEN t.attempt_id IS NOT NULL THEN jsonb_build_object(
                    'wpm', t.wpm, 'accuracy', t.accuracy, 'errors', t.errors,
                    'keystrokes', t.keystrokes, 'correctChars', t.correct_chars,
                    'durationSeconds', t.duration_seconds, 'language', t.language)
                WHEN l.attempt_id IS NOT NULL THEN jsonb_build_object(
                    'score', l.score, 'accuracy', l.accuracy,
                    'correctAnswers', l.correct_answers, 'totalRounds', l.total_rounds)
                ELSE '{}'::jsonb END || COALESCE(r.metrics, '{}'::jsonb) AS metrics,
           COALESCE(r.passed, t.keystrokes > 0) AS passed,
           COALESCE(t.wpm, l.correct_answers) AS raw_score,
           COALESCE(t.wpm, l.total_rounds) AS max_score,
           COALESCE(t.accuracy, l.accuracy) AS percentage
    FROM education.activity_attempts a
    LEFT JOIN education.activity_results r ON r.attempt_id = a.id
    LEFT JOIN education.typing_results t ON t.attempt_id = a.id
    LEFT JOIN education.logic_results l ON l.attempt_id = a.id
    WHERE a.status = 'finished' AND (r.attempt_id IS NOT NULL OR t.attempt_id IS NOT NULL)
)
UPDATE activity.attempts a SET
    evaluation = jsonb_set(a.evaluation, '{metrics}', e.metrics || COALESCE(a.evaluation->'metrics', '{}'::jsonb)),
    passed = COALESCE(a.passed, e.passed), raw_score = COALESCE(a.raw_score, e.raw_score),
    max_score = COALESCE(a.max_score, e.max_score), percentage = COALESCE(a.percentage, e.percentage)
FROM evidence e
WHERE a.id = e.id AND a.source_legacy_type = 'education_activity_attempt' AND a.source_legacy_id = a.id
  AND a.state IN ('EVALUATED', 'COMPLETED', 'INVALIDATED', 'CANCELLED')
  AND (a.evaluation->'metrics' IS NULL OR jsonb_typeof(a.evaluation->'metrics') = 'object')
  AND (a.evaluation->'metrics' IS NULL OR (e.metrics || (a.evaluation->'metrics')) IS DISTINCT FROM (a.evaluation->'metrics')
       OR (a.passed IS NULL AND e.passed IS NOT NULL) OR (a.raw_score IS NULL AND e.raw_score IS NOT NULL)
       OR (a.max_score IS NULL AND e.max_score IS NOT NULL) OR (a.percentage IS NULL AND e.percentage IS NOT NULL));

-- Old imports used the finish time even when the participant's result was revoked later.
UPDATE activity.attempts a SET updated_at = legacy.revoked_at
FROM education.activity_attempts legacy
WHERE a.id = legacy.id AND a.source_legacy_type = 'education_activity_attempt' AND a.source_legacy_id = a.id
  AND a.state IN ('INVALIDATED', 'CANCELLED') AND a.updated_at = COALESCE(legacy.finished_at, legacy.started_at)
  AND legacy.revoked_at > a.updated_at;
