-- Complete the Education side when shared schemas were installed before Education.
ALTER TABLE education.homework_assignments ADD COLUMN IF NOT EXISTS deleted_at timestamptz;
ALTER TABLE education.question_bank DROP CONSTRAINT IF EXISTS question_bank_question_type_check;
ALTER TABLE education.question_bank ADD CONSTRAINT question_bank_question_type_check
    CHECK (question_type IN ('single_choice', 'multi_choice', 'true_false', 'short_text', 'numeric', 'matching', 'ordering', 'long_text'));

CREATE INDEX IF NOT EXISTS education_groups_name_trgm_idx ON education.groups USING gin (name gin_trgm_ops);
CREATE INDEX IF NOT EXISTS education_lessons_title_trgm_idx ON education.lessons USING gin (title gin_trgm_ops, location gin_trgm_ops);
CREATE INDEX IF NOT EXISTS education_homework_search_trgm_idx ON education.homework_assignments USING gin (title gin_trgm_ops, description gin_trgm_ops);
CREATE INDEX IF NOT EXISTS education_homework_fts_ru_idx ON education.homework_assignments USING gin (
    to_tsvector('russian', COALESCE(title, '') || ' ' || COALESCE(description, ''))
);
CREATE INDEX IF NOT EXISTS education_activity_defs_trgm_idx ON education.activity_definitions USING gin (name gin_trgm_ops, code gin_trgm_ops);
CREATE INDEX IF NOT EXISTS device_management_devices_trgm_idx ON device_management.devices USING gin (name gin_trgm_ops, number gin_trgm_ops);

UPDATE storage.spaces space
SET subject_person_id = student.person_id
FROM education.students student
WHERE space.subject_person_id IS NULL
  AND space.student_id = student.id
  AND space.organization_id = student.organization_id;

-- 024 could be recorded before Activity existed, leaving the homework relations unconstrained.
DO $migration$
DECLARE
    link record;
BEGIN
    FOR link IN SELECT * FROM (VALUES
        ('homework_recipients', 'activity_assignment_id', 'assignments'),
        ('homework_submissions', 'selected_activity_attempt_id', 'attempts'),
        ('homework_submission_versions', 'activity_attempt_id', 'attempts'),
        ('homework_attempt_links', 'attempt_id', 'attempts')
    ) AS links(table_name, column_name, target_name)
    LOOP
        IF NOT EXISTS (
            SELECT 1 FROM pg_constraint
            WHERE conrelid = format('education.%I', link.table_name)::regclass
              AND confrelid = format('activity.%I', link.target_name)::regclass
              AND conname = format('%s_%s_fkey', link.table_name, link.column_name)
        ) THEN
            EXECUTE format('ALTER TABLE education.%I DROP CONSTRAINT IF EXISTS %I',
                link.table_name, format('%s_%s_fkey', link.table_name, link.column_name));
            EXECUTE format('ALTER TABLE education.%I ADD CONSTRAINT %I FOREIGN KEY (%I) REFERENCES activity.%I(id)',
                link.table_name, format('%s_%s_fkey', link.table_name, link.column_name), link.column_name, link.target_name);
        END IF;
    END LOOP;
END
$migration$;

-- Only canonical rows can be evidence. Fix NULL comparisons when an attempt is absent.
CREATE OR REPLACE FUNCTION education.check_homework_integration()
RETURNS trigger
LANGUAGE plpgsql
AS $function$
DECLARE
    recipient education.homework_recipients;
    assignment_org uuid;
    attempt_org uuid;
    attempt_person uuid;
    attempt_assignment uuid;
    attempt_state text;
BEGIN
    IF TG_TABLE_NAME = 'homework_files' THEN
        SELECT organization_id INTO assignment_org FROM education.homework_assignments WHERE id = NEW.assignment_id;
        IF assignment_org IS DISTINCT FROM NEW.organization_id THEN
            RAISE EXCEPTION 'Homework file tenant mismatch' USING ERRCODE = '23514';
        END IF;
        IF NEW.recipient_id IS NOT NULL THEN
            SELECT * INTO recipient FROM education.homework_recipients WHERE id = NEW.recipient_id;
            IF recipient.organization_id IS DISTINCT FROM NEW.organization_id
                OR recipient.assignment_id IS DISTINCT FROM NEW.assignment_id
                OR recipient.person_id IS DISTINCT FROM NEW.owner_person_id THEN
                RAISE EXCEPTION 'Homework file recipient mismatch' USING ERRCODE = '23514';
            END IF;
        END IF;
    ELSE
        SELECT * INTO recipient FROM education.homework_recipients WHERE id = NEW.recipient_id;
        SELECT a.organization_id, a.participant_person_id, a.assignment_id, a.state
            INTO attempt_org, attempt_person, attempt_assignment, attempt_state
            FROM activity.attempts a WHERE a.id = NEW.attempt_id;

        IF recipient.organization_id IS DISTINCT FROM NEW.organization_id
            OR attempt_org IS DISTINCT FROM NEW.organization_id
            OR attempt_person IS DISTINCT FROM recipient.person_id
            OR attempt_assignment IS DISTINCT FROM recipient.activity_assignment_id
            OR attempt_state IS NULL OR attempt_state NOT IN ('EVALUATED', 'COMPLETED', 'EXPIRED') THEN
            RAISE EXCEPTION 'Homework activity evidence mismatch' USING ERRCODE = '23514';
        END IF;
    END IF;
    RETURN NEW;
END
$function$;

INSERT INTO core.role_permissions(role_id, permission_id)
SELECT r.id, p.id
FROM core.roles r
JOIN core.permissions p ON p.code IN (
    'workspace.use', 'activity.use', 'chat.use', 'chat.rooms.direct', 'chat.rooms.group',
    'realtime.connect', 'notifications.use'
)
WHERE r.code IN ('education.teacher', 'education.student', 'education.parent')
ON CONFLICT DO NOTHING;

INSERT INTO core.role_permissions(role_id, permission_id)
SELECT r.id, p.id
FROM core.roles r
JOIN core.permissions p ON p.code IN ('chat.rooms.organization', 'chat.manage')
WHERE r.code = 'education.teacher'
ON CONFLICT DO NOTHING;
