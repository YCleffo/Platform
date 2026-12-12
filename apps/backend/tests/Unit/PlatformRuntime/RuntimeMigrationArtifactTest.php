<?php

declare(strict_types=1);

namespace App\Tests\Unit\PlatformRuntime;

use App\Console\RuntimeMigrationsValidateHistoryCommand;
use App\PlatformRuntime\RuntimeMigrationArtifact;
use App\Shared\Database\MigrationTimeline;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Tester\CommandTester;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

final class RuntimeMigrationArtifactTest extends TestCase
{
    public function testValidationFindsUnknownMigrationsAndChecksumMismatchesWithoutWrites(): void
    {
        $archive = file_get_contents(dirname(__DIR__, 3) . '/migrations/storage/003_lifecycle_consistency.sql');
        self::assertIsString($archive);
        $directory = $this->planFixture([
            'storage' => ['003_lifecycle_consistency.sql' => $archive, '004_not_the_exception.sql' => $archive],
            'activity' => ['004_modified.sql' => 'SELECT 4'],
        ]);
        $previous = str_repeat('a', 64);
        $originalStorage = '3eec9af4834b771d3eb132017d8f67aecacc9e2b6af4f57d680b668f6e206d8d';
        $pdo = $this->readOnlyPdo([
            'public.platform_migrations' => ['001_initial.sql' => null, '002_removed.sql' => null],
            'activity.module_migrations' => ['004_modified.sql' => $previous],
            'storage.module_migrations' => ['003_lifecycle_consistency.sql' => $originalStorage, '004_not_the_exception.sql' => $originalStorage],
        ]);
        try {
            $report = (new MigrationTimeline($pdo, $directory))->validateHistory();
            self::assertSame([
                'public.platform_migrations [sql/002_removed.sql]: unknown_applied_migration',
                'storage.module_migrations [storage/004_not_the_exception.sql]: checksum_mismatch (recorded ' . $originalStorage . ', artifact ' . hash('sha256', $archive) . ')',
                'activity.module_migrations [activity/004_modified.sql]: checksum_mismatch (recorded ' . $previous . ', artifact ' . hash('sha256', 'SELECT 4') . ')',
            ], $report['problems']);
        } finally {
            $this->removePlanFixture($directory);
        }
    }

    public function testPendingMigrationsFollowTheSamePlanWithEducationEnabled(): void
    {
        $directory = $this->planFixture([
            'education' => ['027_final.sql' => 'SELECT 27', '024_backfill.sql' => 'SELECT 24'],
            'activity' => ['004_final.sql' => 'SELECT 4'],
        ]);
        try {
            $report = (new MigrationTimeline($this->readOnlyPdo(['public.platform_migrations' => ['001_initial.sql' => null]]), $directory))->validateHistory(true);
            self::assertSame([], $report['problems']);
            self::assertSame([
                'education/001_initial.sql', 'device_management/001_initial.sql', 'storage/001_initial.sql',
                'activity/001_initial.sql', 'activity/004_final.sql', 'realtime/001_initial.sql',
                'notifications/001_initial.sql', 'chat/001_initial.sql', 'workspace/001_initial.sql',
                'education/024_backfill.sql', 'education/027_final.sql',
            ], $report['pending']);
        } finally {
            $this->removePlanFixture($directory);
        }
    }

    public function testRecoveredActivityAndEducationChecksumsMatchOnlyTheirPublishedSql(): void
    {
        $root = dirname(__DIR__, 3) . '/migrations';
        $activity = '004_activity_final_consolidation.sql';
        $education = '024_homework_activity_consolidation.sql';
        $activitySql = (string) file_get_contents("$root/activity/$activity");
        $educationSql = (string) file_get_contents("$root/education/$education");
        $historical = static fn (string $sql): string => strstr($sql, "\n-- Ensure Activity Engine permissions", true);
        $directory = $this->planFixture([
            'activity' => [$activity => $activitySql],
            'education' => [$education => $educationSql],
        ]);
        $ledgers = [
            'activity.module_migrations' => [$activity => hash('sha256', $historical($activitySql))],
            'education.module_migrations' => [$education => hash('sha256', $historical($educationSql))],
        ];
        try {
            $report = (new MigrationTimeline($this->readOnlyPdo($ledgers), $directory))->validateHistory(true);
            self::assertSame([], $report['problems']);
            self::assertNotContains("activity/$activity", $report['pending']);
            self::assertNotContains("education/$education", $report['pending']);

            file_put_contents("$directory/education/$education", $educationSql . "\nSELECT 1;\n");
            $report = (new MigrationTimeline($this->readOnlyPdo($ledgers), $directory))->validateHistory(true);
            self::assertCount(1, $report['problems']);
            self::assertStringStartsWith("education.module_migrations [education/$education]: checksum_mismatch", $report['problems'][0]);
        } finally {
            $this->removePlanFixture($directory);
        }
    }

    public function testEmptyModuleArtifactFailsClosedAndDisabledModulesAreSkipped(): void
    {
        $directory = $this->planFixture();
        unlink($directory . '/storage/001_initial.sql');
        $pdo = $this->readOnlyPdo(['education.module_migrations' => ['002_absent.sql' => null]]);
        try {
            $report = (new MigrationTimeline($pdo, $directory))->validateHistory();
            self::assertSame(['storage.module_migrations [storage]: artifact_empty'], $report['problems']);
            self::assertNotContains('education/001_initial.sql', $report['pending']);
        } finally {
            $this->removePlanFixture($directory);
        }
    }

    public function testCommandExplainsTheNamesOnlyLimitAndFailsWithSafeDiagnostics(): void
    {
        $pdo = $this->readOnlyPdo(['public.platform_migrations' => ['999_absent.sql' => null]]);
        $tester = new CommandTester(new RuntimeMigrationsValidateHistoryCommand($this->artifact($pdo)));
        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('names only (the ledger stores no checksums)', $tester->getDisplay());
        self::assertStringContainsString('Pending migrations:', $tester->getDisplay());
        self::assertStringContainsString('public.platform_migrations [sql/999_absent.sql]: unknown_applied_migration', $tester->getErrorOutput());
    }

    public function testCommandDoesNotPrintDriverException(): void
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->method('beginTransaction')->willReturn(true);
        $pdo->method('exec')->willReturn(0);
        $pdo->method('query')->willThrowException(new RuntimeException('sensitive synthetic diagnostic'));
        $pdo->method('inTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('rollBack')->willReturn(true);
        $pdo->expects(self::never())->method('commit');
        $tester = new CommandTester(new RuntimeMigrationsValidateHistoryCommand($this->artifact($pdo)));
        self::assertSame(Command::FAILURE, $tester->execute([], ['capture_stderr_separately' => true]));
        self::assertStringContainsString('read_failed', $tester->getErrorOutput());
        self::assertStringNotContainsString('sensitive', $tester->getErrorOutput());
    }

    public function testApplyIsSortedMonotonicAndIdempotent(): void
    {
        $directory = $this->directory([]);
        $files = ['002_second.sql' => 'SELECT 2', '001_first.sql' => 'SELECT 1'];
        foreach (['sql', 'activity', 'chat', 'notifications', 'realtime', 'storage', 'workspace'] as $module) {
            mkdir($directory . '/' . $module);
            foreach ($files as $name => $sql) {
                file_put_contents($directory . '/' . $module . '/' . $name, $sql);
            }
        }
        $appliedByLedger = [];
        $executed = [];
        $db = $this->createMock(PDO::class);
        $db->expects(self::exactly(2))->method('beginTransaction')->willReturn(true);
        $db->expects(self::exactly(2))->method('commit')->willReturn(true);
        $db->method('exec')->willReturnCallback(static function (string $sql) use (&$executed): int {
            if (in_array($sql, ['SELECT 1', 'SELECT 2'], true)) {
                $executed[] = $sql;
            }
            return 1;
        });
        $db->method('query')->willReturnCallback(function (string $sql) use (&$appliedByLedger): PDOStatement {
            $ledger = substr($sql, (int) strrpos($sql, ' ') + 1);
            $statement = $this->createMock(PDOStatement::class);
            $statement->method('fetchAll')->willReturn($appliedByLedger[$ledger] ?? []);
            return $statement;
        });
        $db->method('prepare')->willReturnCallback(function (string $sql) use (&$appliedByLedger): PDOStatement {
            $ledger = explode(' ', $sql)[2];
            $statement = $this->createMock(PDOStatement::class);
            $statement->method('execute')->willReturnCallback(static function (array $values) use (&$appliedByLedger, $ledger): bool {
                $appliedByLedger[$ledger][$values[0]] = $values[1] ?? null;
                return true;
            });
            return $statement;
        });
        try {
            $timeline = new MigrationTimeline($db, $directory);
            $timeline->apply();
            $timeline->apply();
            self::assertSame(array_merge(...array_fill(0, 7, ['SELECT 1', 'SELECT 2'])), $executed);
            self::assertSame(['001_first.sql', '002_second.sql'], array_keys($appliedByLedger['public.platform_migrations']));
            self::assertSame(hash('sha256', 'SELECT 1'), $appliedByLedger['activity.module_migrations']['001_first.sql']);
        } finally {
            foreach (glob($directory . '/*', GLOB_ONLYDIR) ?: [] as $schema) {
                $this->removeDirectory($schema);
            }
            $this->removeDirectory($directory);
        }
    }

    public function testFailedMigrationRollsBackWithoutRecordingHistory(): void
    {
        $directory = $this->directory([]);
        mkdir($directory . '/sql');
        file_put_contents($directory . '/sql/001_initial.sql', 'SELECT migration_error');
        $db = $this->createMock(PDO::class);
        $db->method('inTransaction')->willReturn(true);
        $db->expects(self::once())->method('rollBack')->willReturn(true);
        $db->expects(self::never())->method('commit');
        $db->expects(self::never())->method('prepare');
        $statement = $this->createMock(PDOStatement::class);
        $statement->method('fetchAll')->willReturn([]);
        $db->method('query')->willReturn($statement);
        $db->method('exec')->willReturnCallback(static function (string $sql): int {
            if ($sql === 'SELECT migration_error') {
                throw new RuntimeException('synthetic execution failure');
            }
            return 0;
        });
        try {
            $this->expectExceptionMessage('Migration failed: sql/001_initial.sql');
            (new MigrationTimeline($db, $directory))->apply();
        } finally {
            $this->removeDirectory($directory . '/sql');
            $this->removeDirectory($directory);
        }
    }

    /** @param array<string, array<string, string|null>> $ledgers */
    private function readOnlyPdo(array $ledgers): PDO
    {
        $pdo = $this->createMock(PDO::class);
        $pdo->expects(self::once())->method('beginTransaction')->willReturn(true);
        $pdo->expects(self::once())->method('commit')->willReturn(true);
        $pdo->expects(self::once())->method('exec')->with('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY')->willReturn(0);
        $pdo->expects(self::never())->method('prepare');
        $pdo->method('query')->willReturnCallback(function (string $sql) use ($ledgers): PDOStatement {
            $statement = $this->createMock(PDOStatement::class);
            if (preg_match("/SELECT to_regclass\\('([a-z_.]+)'\\)/", $sql, $matches)) {
                $ledger = $matches[1];
                $statement->method('fetchColumn')->willReturn(isset($ledgers[$ledger]) ? $ledger : null);
            } else {
                $ledger = substr($sql, (int) strrpos($sql, ' ') + 1);
                $statement->method('fetchAll')->willReturn($ledgers[$ledger]);
            }
            return $statement;
        });
        return $pdo;
    }

    private function artifact(PDO $pdo): RuntimeMigrationArtifact
    {
        $db = $this->createMock(PdoConnectionInterface::class);
        $db->method('getActivePdo')->willReturn($pdo);
        return new RuntimeMigrationArtifact($db);
    }

    /** @param array<string, array<string, string>> $additionalFiles */
    private function planFixture(array $additionalFiles = []): string
    {
        $directory = $this->directory([
            'checksum-compatibility.json' => (string) file_get_contents(
                dirname(__DIR__, 3) . '/migrations/checksum-compatibility.json',
            ),
        ]);
        foreach (['sql', 'education', 'device_management', 'activity', 'chat', 'notifications', 'realtime', 'storage', 'workspace'] as $schema) {
            mkdir($directory . '/' . $schema);
            foreach (['001_initial.sql' => 'SELECT 1'] + ($additionalFiles[$schema] ?? []) as $name => $sql) {
                file_put_contents($directory . '/' . $schema . '/' . $name, $sql);
            }
        }
        return $directory;
    }

    private function removePlanFixture(string $directory): void
    {
        foreach (glob($directory . '/*', GLOB_ONLYDIR) ?: [] as $schema) {
            $this->removeDirectory($schema);
        }
        $this->removeDirectory($directory);
    }

    /** @param array<string,string> $files */
    private function directory(array $files): string
    {
        $directory = sys_get_temp_dir() . '/runtime-migrations-' . bin2hex(random_bytes(6));
        mkdir($directory, 0700, true);
        foreach ($files as $name => $contents) {
            file_put_contents($directory . '/' . $name, $contents);
        }
        return $directory;
    }

    private function removeDirectory(string $directory): void
    {
        foreach (glob($directory . '/*') ?: [] as $file) {
            @unlink($file);
        }
        @rmdir($directory);
    }
}
