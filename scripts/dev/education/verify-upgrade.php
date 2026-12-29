<?php

declare(strict_types=1);

// Additive migration compatibility, on a newly named database in the dedicated
// local PostgreSQL only. Existing databases and files are never reset/dropped.
require __DIR__ . '/guard.php';
require '/app/src/Shared/Database/MigrationTimeline.php';
$server = educationFixtureDatabase();
$database = 'education_upgrade_' . gmdate('Ymd_His') . '_' . bin2hex(random_bytes(3));
$server->exec('CREATE DATABASE "' . $database . '"');
$db = new PDO('pgsql:host=postgres-test;port=5432;dbname=' . $database, 'education_fixture',
    (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
if ($db->query('SELECT current_database()')->fetchColumn() !== $database) throw new RuntimeException('Unexpected database.');
$timeline = new App\Shared\Database\MigrationTimeline($db, '/app/migrations');
// Reproduce a partial run of the original standalone launcher, then a Core-only
// adoption. An installation that adopted the ledger earlier has both tables.
$initial = '001_core_schema_and_types.sql';
$initialSql = (string) file_get_contents('/app/migrations/sql/' . $initial);
$checksum = hash('sha256', $initialSql);
$db->exec($initialSql);
$db->exec('CREATE TABLE public.education_local_migrations
    (name text PRIMARY KEY, sha256 char(64) NOT NULL, applied_at timestamptz NOT NULL DEFAULT now())');
$db->prepare("INSERT INTO public.education_local_migrations VALUES (?, ?, '2001-01-01T10:00:00.123456Z')")
    ->execute([$initial, $checksum]);
$timeline->apply(adoptEducationFixtureHistory: true);
$foundation = $db->query("SELECT to_regclass('education.students') IS NULL AND to_regclass('workspace.preferences') IS NOT NULL")->fetchColumn();
if ($foundation !== true) throw new RuntimeException('Unexpected Core-only schema.');
$db->beginTransaction();
try {
    $db->exec('CREATE SCHEMA education');
    $db->exec('CREATE TABLE education.module_migrations (name text PRIMARY KEY, sha256 char(64) NOT NULL, applied_at timestamptz NOT NULL DEFAULT now())');
    $education = glob('/app/migrations/education/*.sql') ?: [];
    sort($education, SORT_STRING);
    // Set up the old standalone Education state using its exact migration sources.
    $applyLegacy = static function (PDO $db, string $file): void {
        $sql = (string) file_get_contents($file);
        $schema = basename(dirname($file));
        if (!in_array($schema, ['education', 'device_management'], true)) throw new RuntimeException('Unexpected fixture schema.');
        $db->exec($sql);
        $db->prepare("INSERT INTO $schema.module_migrations(name, sha256) VALUES(?, ?)")
            ->execute([basename($file), hash('sha256', $sql)]);
    };
    foreach ($education as $file) if (basename($file) < '008_') $applyLegacy($db, $file);
    $org = $db->query("INSERT INTO core.organizations(code,name) VALUES('upgrade.fixture','Legacy organization') RETURNING id::text")->fetchColumn();
    $teacher = $db->query("INSERT INTO core.persons(given_name,family_name) VALUES('Legacy','Teacher') RETURNING id::text")->fetchColumn();
    $studentPerson = $db->query("INSERT INTO core.persons(given_name,family_name) VALUES('Legacy','Student') RETURNING id::text")->fetchColumn();
    $account = $db->query("INSERT INTO core.accounts(person_id,account_type,status) VALUES('$teacher','human','active') RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.teachers(organization_id,account_id,person_id) VALUES('$org','$account','$teacher')");
    $group = $db->query("INSERT INTO education.groups(organization_id,owner_account_id,owner_person_id,name) VALUES('$org','$account','$teacher','Legacy group') RETURNING id::text")->fetchColumn();
    $student = $db->query("INSERT INTO education.students(organization_id,owner_account_id,person_id) VALUES('$org','$account','$studentPerson') RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.group_students(group_id,student_id,organization_id,owner_account_id) VALUES('$group','$student','$org','$account')");
    $lesson = $db->query("INSERT INTO education.lessons(organization_id,owner_account_id,owner_person_id,group_id,title,starts_at,ends_at,status,completed_at)
        VALUES('$org','$account','$teacher','$group','Legacy lesson','2001-01-01T10:00:00Z','2001-01-01T11:00:00Z','completed',now()) RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.attendance(lesson_id,student_id,organization_id,owner_account_id,status) VALUES('$lesson','$student','$org','$account','present')");
    $db->exec("INSERT INTO education.lesson_results(organization_id,owner_account_id,lesson_id,student_id,status) VALUES('$org','$account','$lesson','$student','mastered')");
    $snapshot = static function (PDO $db): array {
        $data = [];
        foreach (['core.persons', 'core.accounts', 'core.organizations', 'education.groups', 'education.students',
            'education.group_students', 'education.attendance', 'education.lesson_results'] as $table) {
            $data[$table] = $db->query("SELECT to_jsonb(t)::text FROM $table t ORDER BY to_jsonb(t)::text")->fetchAll(PDO::FETCH_COLUMN);
        }
        $data['lessons'] = $db->query('SELECT id,group_id,title,starts_at,ends_at,status,completed_at FROM education.lessons ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
        return $data;
    };
    $before = $snapshot($db);
    foreach ($education as $file) if (basename($file) >= '008_' && basename($file) < '023a_') $applyLegacy($db, $file);
    if ($before !== $snapshot($db)) throw new RuntimeException('A legacy record changed during migration.');
    if ((int) $db->query("SELECT count(*) FROM education.group_teachers WHERE group_id='$group' AND account_id='$account'")->fetchColumn() !== 1) {
        throw new RuntimeException('Legacy teacher assignment was not preserved.');
    }

    $definition = $db->query("SELECT id FROM education.activity_definitions WHERE code='platform-typing'")->fetchColumn();
    $activityAssignment = $db->query("INSERT INTO education.activity_assignments(organization_id,owner_account_id,activity_id,student_id)
        VALUES('$org','$account','$definition','$student') RETURNING id::text")->fetchColumn();
    $attempt = $db->query("INSERT INTO education.activity_attempts(organization_id,student_id,account_id,activity_id,assignment_id,status,finished_at)
        VALUES('$org','$student','$account','$definition','$activityAssignment','finished',now()) RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.typing_results(attempt_id,organization_id,student_id,duration_seconds,language,keystrokes,correct_chars,errors,wpm,accuracy)
        VALUES('$attempt','$org','$student',15,'en',20,18,2,42,90)");
    $homework = $db->query("INSERT INTO education.homework_assignments(organization_id,author_account_id,author_person_id,title,type,activity_code)
        VALUES('$org','$account','$teacher','Legacy homework','typing','platform-typing') RETURNING id::text")->fetchColumn();
    $recipient = $db->query("INSERT INTO education.homework_recipients(assignment_id,organization_id,student_id,person_id,activity_assignment_id)
        VALUES('$homework','$org','$student','$studentPerson','$activityAssignment') RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.homework_attempt_links(attempt_id,organization_id,recipient_id,answer_sequence) VALUES('$attempt','$org','$recipient',1)");
    $assessment = $db->query("INSERT INTO education.assessments(organization_id,author_person_id,title,status)
        VALUES('$org','$teacher','Legacy assessment','PUBLISHED') RETURNING id::text")->fetchColumn();
    $version = $db->query("INSERT INTO education.assessment_versions(assessment_id,version_number,title)
        VALUES('$assessment',1,'Legacy version') RETURNING id::text")->fetchColumn();
    $db->exec("UPDATE education.assessments SET latest_version_id='$version' WHERE id='$assessment'");
    $assessmentAttempt = $db->query("INSERT INTO education.assessment_attempts(version_id,student_id,organization_id,state,score,max_score,percentage,passed,submitted_at)
        VALUES('$version','$student','$org','EVALUATED',7,10,70,true,now()) RETURNING id::text")->fetchColumn();
    $question = $db->query("INSERT INTO education.question_bank(organization_id,author_person_id,question_type,content,answer_key)
        VALUES('$org','$teacher','true_false','{}','true') RETURNING id::text")->fetchColumn();
    $room = $db->query("INSERT INTO education.threads(organization_id,subject) VALUES('$org','Legacy room') RETURNING id::text")->fetchColumn();
    $message = $db->query("INSERT INTO education.messages(thread_id,organization_id,sender_person_id,body)
        VALUES('$room','$org','$teacher','Historical message') RETURNING id::text")->fetchColumn();
    $db->exec("INSERT INTO education.thread_members(thread_id,organization_id,person_id,last_read_at,last_read_message_id)
        VALUES('$room','$org','$studentPerson',now(),'$message')");
    $db->exec("INSERT INTO education.message_reactions(message_id,organization_id,person_id,emoji)
        VALUES('$message','$org','$studentPerson','\u{1f44d}')");
    $notification = $db->query("INSERT INTO education.notifications(organization_id,person_id,thread_id,message_id)
        VALUES('$org','$studentPerson','$room','$message') RETURNING id::text")->fetchColumn();
    $asset = $db->query("INSERT INTO media.assets(organization_id,owner_person_id,owner_account_id,kind,
        original_name,original_mime,size_bytes,sha256,storage_key,status)
        VALUES('$org','$teacher','$account','document','historical.pdf','application/pdf',23,repeat('a',64),uuidv7(),'READY')
        RETURNING id::text")->fetchColumn();
    $attachment = $db->query("INSERT INTO education.messages(thread_id,organization_id,sender_person_id,
        kind,media_asset_id,reply_to_id,client_key,metadata)
        VALUES('$room','$org','$teacher','file','$asset','$message','historic-key','[1,2]')
        RETURNING id::text")->fetchColumn();
    $removedOrganization = $db->query('SELECT uuidv7()::text')->fetchColumn();
    $orphanNotice = static function (PDO $db, string $event, string $readAt) use (
        $removedOrganization,
        $studentPerson,
        $homework,
    ): string {
        return (string) $db->query("INSERT INTO education.notifications (
            organization_id,person_id,kind,subject,body,resource_id,resource_path,event_key,created_at,read_at
        ) VALUES (
            '$removedOrganization','$studentPerson','homework_published','Synthetic homework','Historical notice',
            '$homework','/homework/fixture','$event','2001-01-01T10:00:00Z','$readAt'
        ) RETURNING id::text")->fetchColumn();
    };
    $alreadyImportedNotice = $orphanNotice($db, 'fixture.orphan.equivalent', '2001-01-01T10:30:00Z');
    $readStateConflict = $orphanNotice($db, 'fixture.orphan.read-state', '2001-01-01T10:15:00Z');
    // Core-only setup has already recorded the original notification backfill, as could an
    // existing installation before the tenant was deleted.
    $db->exec("INSERT INTO notifications.items (
        id,organization_id,person_id,category,kind,title,body,resource_type,resource_id,
        resource_path,event_key,created_at,read_at
    ) SELECT id,organization_id,person_id,'homework',kind,subject,body,'homework',resource_id,
        resource_path,event_key,created_at,'2001-01-01T10:20:00Z'
      FROM education.notifications WHERE id IN ('$alreadyImportedNotice','$readStateConflict')");
    foreach (['threads', 'thread_members', 'messages', 'message_reactions', 'notifications'] as $table) {
        $db->exec("CREATE TEMP TABLE history_$table AS SELECT * FROM education.$table");
    }
    $db->commit();

    $auditSql = file_get_contents(__DIR__ . '/reconcile-history.sql');
    if ($auditSql === false) throw new RuntimeException('Missing reconciliation SQL.');
    $auditSql = preg_replace('/education\.(threads|thread_members|messages|message_reactions|notifications)\b/',
        'pg_temp.history_$1', $auditSql);
    if ($auditSql === null) throw new RuntimeException('Invalid reconciliation SQL.');
    $audit = static fn (): array => $db->query($auditSql)->fetchAll(PDO::FETCH_UNIQUE | PDO::FETCH_ASSOC);

    $db->exec("INSERT INTO chat.rooms(id,organization_id,title,created_at,last_activity_at,updated_at)
        SELECT id,organization_id,'Conflicting title',created_at + interval '250 milliseconds',
            last_activity_at,last_activity_at FROM education.threads WHERE id='$room'");
    $rejected = false;
    try {
        $timeline->apply(true);
    } catch (RuntimeException $error) {
        $rejected = str_contains($error->getPrevious()?->getMessage() ?? '', 'Chat history reconciliation failed');
    }
    $sourceIntact = (int) $db->query("SELECT count(*) FROM education.messages WHERE thread_id='$room'")->fetchColumn() === 2;

    $db->exec("UPDATE chat.rooms target SET title=source.subject FROM education.threads source
        WHERE source.id='$room' AND target.id=source.id");
    $canonicalOrphanNotices = static fn () => $db->query("SELECT to_jsonb(n)::text
        FROM notifications.items n WHERE n.id IN ('$alreadyImportedNotice','$readStateConflict')
        ORDER BY n.id")->fetchAll(PDO::FETCH_COLUMN);
    $beforeRejection = $canonicalOrphanNotices();
    $notificationRejected = false;
    try {
        $timeline->apply(true);
    } catch (RuntimeException $error) {
        $notificationRejected = str_contains(
            $error->getPrevious()?->getMessage() ?? '',
            'Notification reconciliation rejected mismatched history',
        );
    }
    $notificationRollback = $beforeRejection === $canonicalOrphanNotices()
        && (int) $db->query("SELECT count(*) FROM education.notifications
            WHERE id IN ('$alreadyImportedNotice','$readStateConflict')")->fetchColumn() === 2
        && $db->query("SELECT target.created_at = source.created_at + interval '250 milliseconds'
            FROM chat.rooms target JOIN education.threads source USING (id) WHERE target.id='$room'")->fetchColumn() === true;

    $db->exec("UPDATE notifications.items SET read_at='2001-01-01T10:05:00Z' WHERE id='$readStateConflict'");
    $canonicalNotices = $canonicalOrphanNotices();

    $db->exec('CREATE SCHEMA device_management');
    $db->exec('CREATE TABLE device_management.module_migrations (LIKE education.module_migrations INCLUDING ALL)');
    $applyLegacy($db, '/app/migrations/device_management/001_devices.sql');
    $applyLegacy($db, '/app/migrations/device_management/002_privacy_receipts.sql');
    $receipt = $db->query("INSERT INTO device_management.privacy_receipts VALUES (uuidv7(), 'fixture') RETURNING item_id")->fetchColumn();
    $blocked = static function (string $reason, bool $adopt = false) use ($timeline): bool {
        try {
            $timeline->apply(true, adoptEducationFixtureHistory: $adopt);
            return false;
        } catch (RuntimeException $error) {
            if (!str_contains(($error->getPrevious() ?? $error)->getMessage(), $reason)) throw $error;
            return true;
        }
    };
    $receiptProtected = $blocked('Device privacy receipts require retention review')
        && $db->query("SELECT result FROM device_management.privacy_receipts WHERE item_id='$receipt'")->fetchColumn() === 'fixture';
    $db->exec("DELETE FROM device_management.privacy_receipts WHERE item_id='$receipt'");
    $db->exec('CREATE TEMP TABLE original_exercises AS SELECT * FROM education.activity_exercise_sets');
    $db->exec("UPDATE education.activity_exercise_sets SET content='[\"custom\"]' WHERE code='typing-v2-en-words-1'");
    $exerciseProtected = $blocked('Custom Education exercise sets require review')
        && $db->query("SELECT content->>0 FROM education.activity_exercise_sets WHERE code='typing-v2-en-words-1'")->fetchColumn() === 'custom'
        && $db->query("SELECT to_regclass('device_management.privacy_receipts') IS NOT NULL")->fetchColumn()
        && $db->query("SELECT NOT EXISTS (SELECT FROM device_management.module_migrations WHERE name LIKE '005_%')")->fetchColumn();
    $db->exec('UPDATE education.activity_exercise_sets s SET content=o.content FROM original_exercises o
        WHERE (s.code,s.version)=(o.code,o.version)');

    $ledgerGuard = $blocked('Unverified Education local Core migration history');
    $db->exec("UPDATE public.education_local_migrations SET sha256 = repeat('0', 64)");
    $hashGuard = $blocked('Education local Core migration history does not match the artifact', true)
        && $db->query("SELECT sha256 = repeat('0', 64) FROM public.education_local_migrations")->fetchColumn();
    $db->prepare("UPDATE public.education_local_migrations SET sha256 = ?, applied_at = applied_at + interval '1 microsecond'")
        ->execute([$checksum]);
    $timeGuard = $blocked('Unverified Education local Core migration history', true)
        && $db->query("SELECT applied_at = '2001-01-01T10:00:00.123457Z' FROM public.education_local_migrations")->fetchColumn();
    $db->exec("UPDATE public.education_local_migrations SET applied_at = applied_at - interval '1 microsecond'");
    $timeline->apply(true, adoptEducationFixtureHistory: true);
    $firstAudit = $audit();
    $timeline->apply(true);
    $secondAudit = $audit();
    $cleanAudit = count($secondAudit) === 11;
    foreach ($secondAudit as $entity => $entry) {
        $expected = match ($entity) {
            'chat_message' => 2,
            'notification' => 3,
            default => 1,
        };
        $cleanAudit = $cleanAudit && (int) $entry['source_count'] === $expected && (int) $entry['matched_count'] === $expected
            && (int) $entry['missing_count'] === 0 && (int) $entry['difference_count'] === 0;
    }

    $checks = [
        'adoption requires the fixture launcher and exact checksums and timestamps' => $ledgerGuard && $hashGuard && $timeGuard,
        'duplicate local ledger retired after adoption without changing the original time' => $db->query("SELECT
            to_regclass('public.education_local_migrations') IS NULL AND EXISTS (
                SELECT FROM public.platform_migrations WHERE migration_name='$initial' AND applied_at='2001-01-01T10:00:00.123456Z'
            )")->fetchColumn(),
        'custom exercise sets abort cleanup and roll back earlier migrations' => $exerciseProtected,
        'device receipts survive a refused upgrade' => $receiptProtected,
        'unused seed and empty receipt tables retired' => $db->query("SELECT
            to_regclass('education.activity_exercise_sets') IS NULL AND
            to_regclass('device_management.privacy_receipts') IS NULL")->fetchColumn(),
        'historical identity and journal rows' => $before === $snapshot($db),
        'typing result and assignment' => $db->query("SELECT EXISTS (SELECT 1 FROM activity.attempts WHERE id='$attempt'
            AND assignment_id='$activityAssignment' AND participant_person_id='$studentPerson' AND participant_account_id IS NULL
            AND evaluation->'metrics'->>'wpm'='42.0'
            AND state='EVALUATED' AND results_published_at IS NOT NULL)")->fetchColumn(),
        'homework evidence' => $db->query("SELECT EXISTS (SELECT 1 FROM education.homework_attempt_links WHERE attempt_id='$attempt' AND recipient_id='$recipient')")->fetchColumn(),
        'assessment and version' => $db->query("SELECT EXISTS (SELECT 1 FROM activity.items WHERE id='$assessment' AND active_version_id='$version')")->fetchColumn(),
        'assessment attempt and score' => $db->query("SELECT EXISTS (SELECT 1 FROM activity.attempts WHERE id='$assessmentAttempt'
            AND activity_id='$assessment' AND version_id='$version' AND raw_score=7 AND percentage=70 AND passed)")->fetchColumn(),
        'question bank' => $db->query("SELECT EXISTS (SELECT 1 FROM activity.question_bank WHERE id='$question' AND answer_key='true')")->fetchColumn(),
        'chat message' => $db->query("SELECT EXISTS (SELECT 1 FROM chat.messages WHERE id='$message' AND room_id='$room' AND body='Historical message')")->fetchColumn(),
        'notification' => $db->query("SELECT EXISTS (SELECT 1 FROM notifications.items WHERE id='$notification' AND room_id='$room' AND message_id='$message')")->fetchColumn(),
        'historical semantic reconciliation' => $cleanAudit,
        'repeated upgrade does not change reconciliation' => $firstAudit === $secondAudit,
        'conflict aborts cutover and keeps source rows' => $rejected && $sourceIntact,
        'non-equivalent orphan notice aborts cutover and rolls back repairs' => $notificationRejected && $notificationRollback,
        'redundant orphan notices retain complete canonical copies and read state' => count($canonicalNotices) === 2
            && $canonicalNotices === $canonicalOrphanNotices(),
        'mirrored room retains the legacy creation time' => $db->query("SELECT EXISTS (
            SELECT 1 FROM chat.rooms target JOIN pg_temp.history_threads source USING (id)
            WHERE target.id='$room' AND target.created_at=source.created_at
            AND target.last_activity_at>=source.last_activity_at)")->fetchColumn(),
        'legacy messaging tables physically removed' => $db->query("SELECT
            to_regclass('education.threads') IS NULL AND to_regclass('education.thread_members') IS NULL
            AND to_regclass('education.messages') IS NULL AND to_regclass('education.message_reactions') IS NULL
            AND to_regclass('education.notifications') IS NULL")->fetchColumn(),
        'asset, reply, idempotency and non-object metadata' => $db->query("SELECT EXISTS (
            SELECT 1 FROM chat.messages m JOIN media.assets a ON a.id=m.media_asset_id AND a.organization_id=m.organization_id
            WHERE m.id='$attachment' AND m.reply_to_id='$message' AND a.id='$asset' AND m.client_key='historic-key'
              AND m.metadata->'legacyMetadata' = '[1,2]'::jsonb)")->fetchColumn(),
        'canonical homework foreign keys' => (int) $db->query("SELECT count(*) FROM pg_constraint WHERE contype='f'
            AND conrelid IN ('education.homework_recipients'::regclass,'education.homework_submissions'::regclass,
                'education.homework_submission_versions'::regclass,'education.homework_attempt_links'::regclass)
            AND confrelid IN ('activity.assignments'::regclass,'activity.attempts'::regclass)")->fetchColumn() === 4,
    ];
    foreach ($checks as $label => $passed) {
        if ($passed !== true) throw new RuntimeException('Upgrade verification failed: ' . $label);
    }
    echo json_encode($secondAudit, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT) . "\n";
    echo 'PASS: ' . count($checks) . " checks after upgrading and repeating the canonical plan. Evidence database: $database\n";
} catch (Throwable $error) {
    if ($db->inTransaction()) $db->rollBack();
    throw $error;
}
