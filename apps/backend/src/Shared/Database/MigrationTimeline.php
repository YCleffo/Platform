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

    public function __construct(private PDO $db, private string $directory) {}

    /** @return array{problems: list<string>, pending: list<string>} */
    public function validateHistory(bool $education = false): array
    {
        $problems = [];
        $pending = [];
        $filesBySchema = [];
        $historyBySchema = [];

        if (!$this->db->beginTransaction()) {
            throw new RuntimeException('Cannot start migration history validation.');
        }
        try {
            if ($this->db->exec('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY') === false) {
                throw new RuntimeException('Cannot configure read-only migration history validation.');
            }
            foreach ($this->plan($education) as [$schema, $before, $from]) {
                [$ledger] = $this->ledger($schema);
                if (!isset($filesBySchema[$schema])) {
                    $files = $this->files($schema);
                    $filesBySchema[$schema] = $files;
                    if ($files === []) {
                        $problems[] = "$ledger [$schema]: artifact_empty";
                    }
                    $table = $this->db->query("SELECT to_regclass('$ledger')");
                    if ($table === false) {
                        throw new RuntimeException('Cannot locate migration ledger: ' . $ledger);
                    }
                    $history = $table->fetchColumn();
                    $historyBySchema[$schema] = $history === false || $history === null ? [] : $this->readHistory($schema);
                    array_push($problems, ...$this->unknownEntries($schema, $files, $historyBySchema[$schema]));
                }

                $applied = $historyBySchema[$schema];
                foreach ($this->phaseFiles($filesBySchema[$schema], $before, $from) as $name => $path) {
                    $sql = $this->readSql($path);
                    if ($sql === null) {
                        $problems[] = "$ledger [$schema/$name]: artifact_unreadable";
                        continue;
                    }
                    if (!array_key_exists($name, $applied)) {
                        $pending[] = "$schema/$name";
                        continue;
                    }
                    $problem = $this->checksumProblem($schema, $name, $applied[$name], hash('sha256', $sql));
                    if ($problem !== null) {
                        $problems[] = $problem;
                    }
                }
            }
            if (!$this->db->commit()) {
                throw new RuntimeException('Cannot finish migration history validation.');
            }
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }

        return ['problems' => $problems, 'pending' => $pending];
    }

    public function apply(bool $education = false, bool $adoptEducationFixtureHistory = false): void
    {
        $this->db->beginTransaction();
        try {
            $this->db->exec('SELECT pg_advisory_xact_lock(' . self::LOCK_KEY . ')');
            if ($adoptEducationFixtureHistory) {
                $this->adoptEducationFixtureHistory();
            }
            $repairLegacyImports = false;
            foreach ($this->plan($education) as [$schema, $before, $from]) {
                if ($schema === 'storage' && $education) {
                    $repairLegacyImports = $this->isPendingEducationRecovery();
                }
                $resumeReconciliation = $schema === 'education' && $from === '024_' && $this->shouldResumeEducationReconciliation();
                $this->applyDirectory($schema, $before, $from);
                if ($schema === 'activity' && $before === '004_' && $repairLegacyImports) {
                    $this->reconcileActivityImports();
                }
                if ($resumeReconciliation) {
                    // A database may have run the backfill before the old writers were retired.
                    // Reacquire the legacy write locks and repeat every reconciliation before DROP.
                    $this->replayIfMissing('education/025a_reconcile_chat_history.sql', 'SELECT true');
                    $this->replayIfMissing('education/026_reconcile_notifications.sql', 'SELECT true');
                }
            }

            $this->db->commit();
        } catch (Throwable $error) {
            if ($this->db->inTransaction()) {
                $this->db->rollBack();
            }
            throw $error;
        }
    }

    /** @return iterable<array{string, string|null, string|null}> */
    private function plan(bool $education): iterable
    {
        yield ['sql', null, null];
        // These phases define the legacy sources for the cross-schema backfills.
        // After 023, Education requires the canonical Activity and Workspace schemas.
        if ($education) {
            yield ['education', '024_', null];
            yield ['device_management', null, null];
        }
        yield ['storage', null, null]; // Also owns the media schema.
        yield ['activity', '004_', null];
        yield ['activity', null, '004_'];
        yield ['realtime', null, null];
        yield ['notifications', null, null];
        yield ['chat', null, null];
        yield ['workspace', null, null];
        if ($education) {
            yield ['education', '027_', '024_'];
            yield ['education', null, '027_'];
        }
    }

    private function shouldResumeEducationReconciliation(): bool
    {
        $history = $this->db->query(<<<'SQL'
SELECT to_regclass('education.notifications') IS NOT NULL
    AND EXISTS (SELECT 1 FROM education.module_migrations WHERE name = '026_reconcile_notifications.sql')
    AND NOT EXISTS (SELECT 1 FROM education.module_migrations WHERE name = '028_drop_reconciled_messaging.sql')
SQL);
        return $history !== false && $history->fetchColumn() === true;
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
        $condition = $this->db->query("SELECT to_regclass('public.education_local_migrations') IS NOT NULL");
        if ($condition === false) {
            throw new RuntimeException('Cannot locate the Education local Core migration history.');
        }
        if ($condition->fetchColumn() !== true) {
            return;
        }
        $this->db->exec('LOCK TABLE public.education_local_migrations IN ACCESS EXCLUSIVE MODE');
        $history = $this->db->query('SELECT name, sha256 FROM public.education_local_migrations');
        if ($history === false) {
            throw new RuntimeException('Cannot read the Education local Core migration history.');
        }
        $checksums = $history->fetchAll(PDO::FETCH_KEY_PAIR);
        foreach ($checksums as $name => $expectedHash) {
            $path = $this->directory . '/sql/' . $name;
            if (!is_string($name) || !preg_match('/\A[0-9]{3}_[a-z0-9_]+\.sql\z/', $name) || !is_file($path)
                || !is_string($expectedHash) || hash_file('sha256', $path) !== $expectedHash) {
                throw new RuntimeException('Education local Core migration history does not match the artifact.');
            }
        }
        // A previous run may already have copied the ledger. Never overwrite a conflicting entry.
        $exists = $this->db->query("SELECT to_regclass('public.platform_migrations') IS NOT NULL");
        if ($exists === false) {
            throw new RuntimeException('Cannot locate the Core migration history.');
        }
        if ($exists->fetchColumn() !== true) {
            $this->db->exec('CREATE TABLE public.platform_migrations (migration_name text PRIMARY KEY, applied_at timestamptz NOT NULL DEFAULT now())');
            $this->db->exec('INSERT INTO public.platform_migrations (migration_name, applied_at) SELECT name, applied_at FROM public.education_local_migrations');
        }
        // Education 037 also verifies the exact timestamps before retiring the duplicate.
        $verified = $this->db->prepare("SELECT set_config('platform.education_fixture_checksums', ?, true)");
        if ($verified === false || !$verified->execute([json_encode((object) $checksums, JSON_THROW_ON_ERROR)])) {
            throw new RuntimeException('Cannot pass the verified Education fixture history to the migration.');
        }
    }

    private function applyDirectory(string $schema, ?string $before = null, ?string $from = null): void
    {
        $files = $this->files($schema);
        if ($files === []) {
            throw new RuntimeException('Migration directory is empty: ' . $schema);
        }
        [$ledger, $column, $hasChecksums] = $this->ledger($schema);
        $core = !$hasChecksums;
        if (!$core) {
            $this->db->exec('CREATE SCHEMA IF NOT EXISTS ' . $schema);
        }
        $hashColumn = $core ? '' : 'sha256 char(64) NOT NULL, ';
        $this->db->exec("CREATE TABLE IF NOT EXISTS $ledger ($column text PRIMARY KEY, {$hashColumn}applied_at timestamptz NOT NULL DEFAULT now())");
        $applied = $this->readHistory($schema);
        $unknownEntries = $this->unknownEntries($schema, $files, $applied);
        if ($unknownEntries !== []) {
            throw new RuntimeException($unknownEntries[0]);
        }

        foreach ($this->phaseFiles($files, $before, $from) as $name => $path) {
            $sql = $this->readSql($path);
            if ($sql === null) {
                throw new RuntimeException('Cannot read migration: ' . $schema . '/' . $name);
            }
            // Hash the exact bytes already read for execution.
            $hash = hash('sha256', $sql);
            if (array_key_exists($name, $applied)) {
                $problem = $this->checksumProblem($schema, $name, $applied[$name], $hash);
                if ($problem !== null) {
                    throw new RuntimeException($problem);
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

    /** @return array{string, string, bool} */
    private function ledger(string $schema): array
    {
        return $schema === 'sql' ? ['public.platform_migrations', 'migration_name', false] : ["$schema.module_migrations", 'name', true];
    }

    /** @return array<string, string|null> */
    private function readHistory(string $schema): array
    {
        [$ledger, $column, $hasChecksums] = $this->ledger($schema);
        $history = $this->db->query("SELECT $column, " . ($hasChecksums ? 'sha256' : 'NULL AS sha256') . " FROM $ledger");
        if ($history === false) {
            throw new RuntimeException('Cannot read migration history: ' . $ledger);
        }
        /** @var array<string, string|null> */
        return $history->fetchAll(PDO::FETCH_KEY_PAIR);
    }

    /** @return array<string, string> */
    private function files(string $schema): array
    {
        $paths = glob($this->directory . '/' . $schema . '/*.sql') ?: [];
        $files = array_combine(array_map('basename', $paths), $paths);
        ksort($files, SORT_STRING);
        return $files;
    }

    /**
     * @param array<string, string> $files
     * @return iterable<string, string>
     */
    private function phaseFiles(array $files, ?string $before, ?string $from): iterable
    {
        foreach ($files as $name => $path) {
            if (($before === null || $name < $before) && ($from === null || $name >= $from)) {
                yield $name => $path;
            }
        }
    }

    private function readSql(string $path): ?string
    {
        $sql = is_readable($path) ? file_get_contents($path) : false;
        return $sql === false || trim($sql) === '' ? null : $sql;
    }

    /**
     * @param array<string, string> $files
     * @param array<string, string|null> $applied
     * @return list<string>
     */
    private function unknownEntries(string $schema, array $files, array $applied): array
    {
        [$ledger] = $this->ledger($schema);
        $names = array_keys(array_diff_key($applied, $files));
        sort($names, SORT_STRING);
        return array_map(static function (string $name) use ($ledger, $schema): string {
            $name = preg_match('/\A[0-9]{3}[a-z]?_[a-z0-9_]+\.sql\z/', $name) ? $name : '(invalid migration name)';
            return "$ledger [$schema/$name]: unknown_applied_migration";
        }, $names);
    }

    private function checksumProblem(string $schema, string $name, ?string $applied, string $current): ?string
    {
        [$ledger, , $hasChecksums] = $this->ledger($schema);
        if (!$hasChecksums || $applied === $current) {
            return null;
        }
        if ($applied === null || !preg_match('/\A[a-f0-9]{64}\z/', $applied)) {
            return "$ledger [$schema/$name]: invalid_recorded_checksum (artifact $current)";
        }
        $path = $this->directory . '/checksum-compatibility.json';
        if (is_file($path)) {
            $manifest = file_get_contents($path);
            if ($manifest === false) {
                throw new RuntimeException('Cannot read migration checksum compatibility manifest.');
            }
            $entries = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
            $entry = is_array($entries) ? ($entries["$schema/$name"] ?? null) : null;
            if (is_array($entry) && ($entry['recorded'] ?? null) === $applied && ($entry['artifact'] ?? null) === $current) {
                return null;
            }
        }
        return "$ledger [$schema/$name]: checksum_mismatch (recorded $applied, artifact $current)";
    }
}
