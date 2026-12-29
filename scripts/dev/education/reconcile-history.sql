-- Compare frozen Education records with their canonical projections. Return counts only.
-- Canonical edits made since import can legitimately appear as differences.
WITH comparisons(entity, present, differs) AS (
    SELECT 'assessment', t.id IS NOT NULL,
           ROW(t.organization_id, t.author_person_id, t.plugin_code, t.source_legacy_id)
               IS DISTINCT FROM ROW(s.organization_id, s.author_person_id, 'platform-assessment'::varchar, s.id)
    FROM education.assessments s LEFT JOIN activity.items t ON t.id = s.id
    UNION ALL
    SELECT 'assessment_version', t.id IS NOT NULL,
           ROW(t.activity_id, t.version_number, t.content->'questions', t.reveal_answers_policy)
               IS DISTINCT FROM ROW(s.assessment_id, s.version_number, s.questions_snapshot, s.reveal_answers_policy)
    FROM education.assessment_versions s LEFT JOIN activity.versions t ON t.id = s.id
    UNION ALL
    SELECT 'assessment_attempt', t.id IS NOT NULL,
           ROW(t.organization_id, t.version_id, t.participant_person_id, t.source_legacy_id,
               t.source_legacy_type, t.answers, t.raw_score, t.max_score, t.percentage, t.passed)
               IS DISTINCT FROM ROW(s.organization_id, s.version_id, st.person_id, s.id,
               'education_assessment_attempt'::varchar, COALESCE(s.answers, '{}'::jsonb), s.score, s.max_score,
               s.percentage, s.passed)
    FROM education.assessment_attempts s
    JOIN education.students st ON st.id = s.student_id AND st.organization_id = s.organization_id
    LEFT JOIN activity.attempts t ON t.id = s.id
    UNION ALL
    SELECT 'activity_assignment', t.id IS NOT NULL,
           ROW(t.organization_id, t.target_type, t.target_id, t.opens_at, t.due_at, t.source_legacy_type, t.source_legacy_id)
               IS DISTINCT FROM ROW(s.organization_id, CASE WHEN s.group_id IS NULL THEN 'student' ELSE 'group' END,
                   COALESCE(s.group_id, s.student_id), s.opens_at, s.due_at, 'education_activity_assignment'::varchar, s.id)
    FROM education.activity_assignments s LEFT JOIN activity.assignments t ON t.id = s.id
    UNION ALL
    SELECT 'activity_attempt', t.id IS NOT NULL,
           ROW(t.organization_id, t.participant_person_id, t.assignment_id, t.source_legacy_type, t.source_legacy_id)
               IS DISTINCT FROM ROW(s.organization_id, st.person_id, s.assignment_id,
                   CASE WHEN paired.id IS NULL THEN 'education_activity_attempt' ELSE 'education_assessment_attempt' END, s.id)
           OR (paired.id IS NOT NULL AND paired.version_id IS DISTINCT FROM t.version_id)
           OR (s.status = 'finished' AND r.attempt_id IS NOT NULL AND EXISTS (
               SELECT 1 FROM jsonb_each(r.metrics) metric
               WHERE (t.evaluation->'metrics'->metric.key) IS DISTINCT FROM metric.value
           ))
           OR (s.status = 'finished' AND typing.attempt_id IS NOT NULL AND
               ROW(t.raw_score, t.percentage) IS DISTINCT FROM ROW(typing.wpm, typing.accuracy))
    FROM education.activity_attempts s
    JOIN education.students st ON st.id = s.student_id AND st.organization_id = s.organization_id
    JOIN education.activity_definitions d ON d.id = s.activity_id
    LEFT JOIN education.assessment_attempts paired ON d.code = 'platform-assessment' AND paired.id = s.id
        AND paired.organization_id = s.organization_id AND paired.student_id = s.student_id
        AND paired.assignment_id IS NOT DISTINCT FROM s.assignment_id AND paired.started_at = s.started_at
        AND paired.submitted_at IS NOT DISTINCT FROM s.finished_at
    LEFT JOIN education.activity_results r ON r.attempt_id = s.id
    LEFT JOIN education.typing_results typing ON typing.attempt_id = s.id
    LEFT JOIN activity.attempts t ON t.id = s.id
    UNION ALL
    SELECT 'question_bank', t.id IS NOT NULL,
           ROW(t.organization_id, t.author_person_id, t.question_type, t.content, t.answer_key)
               IS DISTINCT FROM ROW(s.organization_id, s.author_person_id, s.question_type, s.content, s.answer_key)
    FROM education.question_bank s LEFT JOIN activity.question_bank t ON t.id = s.id
), entities(entity) AS (
    VALUES ('assessment'), ('assessment_version'), ('assessment_attempt'), ('activity_assignment'),
           ('activity_attempt'), ('question_bank')
)
SELECT entities.entity, count(comparisons.entity) AS source_count,
       count(*) FILTER (WHERE present) AS matched_count,
       count(*) FILTER (WHERE NOT present) AS missing_count,
       count(*) FILTER (WHERE present AND differs) AS difference_count
FROM entities LEFT JOIN comparisons USING (entity)
GROUP BY entities.entity
ORDER BY entities.entity;
