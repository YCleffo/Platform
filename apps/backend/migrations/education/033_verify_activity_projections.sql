-- Application reads now use only Activity. Never switch an incomplete import
-- silently, or associate a UUID collision with another tenant or student.
DO $$
BEGIN
    IF EXISTS (
        SELECT 1 FROM education.activity_assignments legacy
        WHERE NOT EXISTS (
            SELECT 1 FROM activity.assignments target
            WHERE target.id = legacy.id AND target.organization_id = legacy.organization_id
        )
    ) OR EXISTS (
        SELECT 1 FROM education.assessments legacy
        WHERE NOT EXISTS (
            SELECT 1 FROM activity.items target
            WHERE target.id = legacy.id AND target.organization_id = legacy.organization_id
              AND target.plugin_code = 'platform-assessment'
        )
    ) THEN
        RAISE EXCEPTION 'Incomplete Activity import: reconcile Education assignments and assessments before upgrade';
    END IF;

    IF EXISTS (
        SELECT 1 FROM (
            SELECT id, organization_id, student_id FROM education.activity_attempts
            UNION ALL
            SELECT id, organization_id, student_id FROM education.assessment_attempts
        ) legacy
        WHERE NOT EXISTS (
            SELECT 1 FROM activity.attempts target
            JOIN education.students s ON s.organization_id = target.organization_id
                AND s.person_id = target.participant_person_id
            WHERE target.id = legacy.id AND target.organization_id = legacy.organization_id
              AND s.id = legacy.student_id
        )
    ) THEN
        RAISE EXCEPTION 'Incomplete Activity import: reconcile Education attempts and participants before upgrade';
    END IF;
END $$;
