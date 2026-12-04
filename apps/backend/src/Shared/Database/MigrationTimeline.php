<?php

declare(strict_types=1);

namespace App\Shared\Database;

use PDO;
use RuntimeException;
use Throwable;

/** Owns the order and ledgers for the PostgreSQL schemas shipped with Core. */
final readonly class MigrationTimeline
{
    private const LOCK_KEY = 1846202901;

    // Original PLATFORM_19_A checksum. The optional Education guard changes the source,
    // but the ledger keeps the exact SHA-256 of the file applied to that database.
    private const ORIGINAL_STORAGE_003 = '3eec9af4834b771d3eb132017d8f67aecacc9e2b6af4f57d680b668f6e206d8d';
    private const PORTABLE_STORAGE_003 = '72741d0cc4fbd3208cdb383c8421a55c318311c3054ba623324a3f6b1f0870de';

    public function __construct(private PDO $db, private string $directory) {}

    public function apply(bool $education = false, bool $adoptEducationFixtureHistory = false): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
            if ($adoptEducationFixtureHistory) {
                $this->adoptEducationFixtureHistory();
            }
            $this->applyDirectory('sql');

            // These migrations define the legacy sources for the cross-schema backfills.
            // After 023, Education requires the canonical Activity and Workspace schemas.
            if ($education) {
                $this->applyDirectory('education', before: '024_');
                $this->applyDirectory('device_management');
            }
            $repairLegacyImports = $education && $this->isPendingEducationRecovery();

            $this->applyDirectory('storage'); // Also owns the media schema.
            $this->applyDirectory('activity', before: '004_');
            if ($repairLegacyImports) {
                $this->reconcileActivityImports();
            }
            $this->applyDirectory('activity', from: '004_');
            $this->applyDirectory('realtime');
            $this->applyDirectory('notifications');
            $this->applyDirectory('chat');
            $this->applyDirectory('workspace');

            if ($education) {
                $resumeReconciliation = $this->db->query(<<<'SQL'
SELECT to_regclass('education.notifications') IS NOT NULL
    AND EXISTS (SELECT 1 FROM education.module_migrations WHERE name = '026_reconcile_notifications.sql')
    AND NOT EXISTS (SELECT 1 FROM education.module_migrations WHERE name = '028_drop_reconciled_messaging.sql')
SQL);
                $this->applyDirectory('education', before: '027_', from: '024_');
                if ($resumeReconciliation !== false && $resumeReconciliation->fetchColumn() === true) {
                    // A database may have run the backfill before the old writers were retired.
                    // Reacquire the legacy write locks and repeat every reconciliation before DROP.
                    $this->replayIfMissing('education/025a_reconcile_chat_history.sql', 'SELECT true');
                    $this->replayIfMissing('education/026_reconcile_notifications.sql', 'SELECT true');
                }
                $this->applyDirectory('education', from: '027_');
            }

            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    private function isPendingEducationRecovery(): bool
    {
        $history = $this->db->query("SELECT NOT EXISTS (SELECT 1 FROM education.module_migrations WHERE name = '025_workspace_and_homework_integrity.sql')");
        return $history !== false && $history->fetchColumn() === true;
    }

    private function reconcileActivityImports(): void
    {
        $this->replayIfMissing('activity/002_activity_consolidation.sql', <<<'SQL'
SELECT EXISTS (SELECT 1 FROM education.assessments legacy WHERE NOT EXISTS (SELECT 1 FROM activity.items target WHERE target.id = legacy.id))
    OR EXISTS (SELECT 1 FROM education.assessment_versions legacy WHERE NOT EXISTS (SELECT 1 FROM activity.versions target WHERE target.id = legacy.id))
    OR EXISTS (SELECT 1 FROM education.activity_assignments legacy WHERE NOT EXISTS (SELECT 1 FROM activity.assignments target WHERE target.id = legacy.id))
    OR EXISTS (SELECT 1 FROM education.activity_attempts legacy WHERE NOT EXISTS (SELECT 1 FROM activity.attempts target WHERE target.id = legacy.id))
    OR EXISTS (SELECT 1 FROM education.assessment_attempts legacy WHERE NOT EXISTS (SELECT 1 FROM activity.attempts target WHERE target.id = legacy.id))
SQL);
        $this->db->exec(<<<'SQL'
INSERT INTO activity.question_bank (
    id, organization_id, author_person_id, category, tags, difficulty, question_type,
    content, answer_key, explanation, default_points, archived_at, created_at, updated_at
)
SELECT id, organization_id, author_person_id, category, tags, difficulty, question_type,
    content, answer_key, explanation, default_points, archived_at, created_at, updated_at
FROM education.question_bank
ON CONFLICT (id) DO NOTHING;

UPDATE activity.attempts attempt
SET results_published_at = COALESCE(attempt.evaluated_at, attempt.submitted_at, attempt.created_at)
FROM activity.versions version
WHERE attempt.version_id = version.id AND version.auto_publish_results
  AND attempt.source_legacy_type IN ('education_assessment_attempt', 'education_activity_attempt')
  AND attempt.source_legacy_id = attempt.id AND attempt.state = 'EVALUATED' AND attempt.results_published_at IS NULL;
SQL);
    }

    private function replayIfMissing(string $name, string $predicate): void
    {
        $result = $this->db->query($predicate);
        if ($result === false || $result->fetchColumn() !== true) {
            return;
        }
        $sql = file_get_contents($this->directory . '/' . $name);
        if ($sql === false) {
            throw new RuntimeException('Cannot read migration for legacy import: ' . $name);
        }
        // The module ledger has already checked this immutable migration's checksum.
        try {
            $this->db->exec($sql);
        } catch (Throwable $error) {
            throw new RuntimeException('Migration failed: ' . $name, 0, $error);
        }
    }

    private function adoptEducationFixtureHistory(): void
    {
        $condition = $this->db->query("SELECT to_regclass('public.platform_migrations') IS NULL AND to_regclass('public.education_local_migrations') IS NOT NULL");
        if ($condition === false || $condition->fetchColumn() !== true) {
            return;
        }
        $history = $this->db->query('SELECT name, sha256 FROM public.education_local_migrations');
        if ($history === false) {
            throw new RuntimeException('Cannot read the Education local Core migration history.');
        }
        foreach ($history->fetchAll(PDO::FETCH_KEY_PAIR) as $name => $expectedHash) {
            $path = $this->directory . '/sql/' . $name;
            if (!is_string($name) || !preg_match('/\A[0-9]{3}_[a-z0-9_]+\.sql\z/', $name) || !is_file($path)
                || !is_string($expectedHash) || hash_file('sha256', $path) !== $expectedHash) {
                throw new RuntimeException('Education local Core migration history does not match the artifact.');
            }
        }
        $this->db->exec('CREATE TABLE public.platform_migrations (migration_name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
        $this->db->exec('INSERT INTO public.platform_migrations (migration_name, applied_at) SELECT name, applied_at FROM public.education_local_migrations');
    }

    private function applyDirectory(string $schema, ?string $before = null, ?string $from = null): void
    {
        $files = glob($this->directory . '/' . $schema . '/*.sql') ?: [];
        if ($files === []) {
            throw new RuntimeException('Migration directory is empty: ' . $schema);
        }
        sort($files, SORT_STRING);

        $core = $schema === 'sql';
        $ledger = $core ? 'public.platform_migrations' : $schema . '.module_migrations';
        $column = $core ? 'migration_name' : 'name';
        if (!$core) {
            $this->db->exec('CREATE SCHEMA IF NOT EXISTS ' . $schema);
        }
        $hashColumn = $core ? '' : 'sha256 char(64) NOT NULL, ';
        $this->db->exec("CREATE TABLE IF NOT EXISTS $ledger ($column text PRIMARY KEY, {$hashColumn}applied_at timestamptz NOT NULL DEFAULT now())");
        $history = $this->db->query("SELECT $column, " . ($core ? "NULL AS sha256" : 'sha256') . " FROM $ledger");
        if ($history === false) {
            throw new RuntimeException('Cannot read migration history: ' . $schema);
        }
        /** @var array<string, string|null> $applied */
        $applied = $history->fetchAll(PDO::FETCH_KEY_PAIR);
        if (array_diff(array_keys($applied), array_map('basename', $files)) !== []) {
            throw new RuntimeException('Applied migration is absent from target artifact: ' . $schema);
        }

        foreach ($files as $path) {
            $name = basename($path);
            if (($before !== null && $name >= $before) || ($from !== null && $name < $from)) {
                continue;
            }
            $sql = file_get_contents($path);
            if ($sql === false || trim($sql) === '') {
                throw new RuntimeException('Cannot read migration: ' . $schema . '/' . $name);
            }
            // Hash the exact bytes already read for execution.
            $hash = hash('sha256', $sql);
            if (array_key_exists($name, $applied)) {
                $originalStorage = $schema === 'storage' && $name === '003_lifecycle_consistency.sql'
                    && $hash === self::PORTABLE_STORAGE_003
                    && $applied[$name] === self::ORIGINAL_STORAGE_003;
                if (!$core && !$originalStorage && (!is_string($applied[$name]) || !hash_equals($applied[$name], $hash))) {
                    throw new RuntimeException('Applied migration has changed: ' . $schema . '/' . $name);
                }
                continue;
            }
            try {
                $this->db->exec($sql);
                $record = $this->db->prepare($core
                    ? "INSERT INTO $ledger ($column) VALUES (?)"
                    : "INSERT INTO $ledger ($column, sha256) VALUES (?, ?)");
                if ($record === false || !$record->execute($core ? [$name] : [$name, $hash])) {
                    throw new RuntimeException('Cannot record migration.');
                }
            } catch (Throwable $error) {
                throw new RuntimeException('Migration failed: ' . $schema . '/' . $name, 0, $error);
            }
        }
    }
}
