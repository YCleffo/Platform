<?php

declare(strict_types=1);

namespace App\Tests\Unit\PlatformRuntime;

use App\PlatformRuntime\RuntimeMigrationArtifact;
use App\Shared\Database\MigrationTimeline;
use DomainException;
use PDO;
use PDOStatement;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Yiisoft\Db\Command\CommandInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final class RuntimeMigrationArtifactTest extends TestCase
{
    public function testHistoryFailsClosedWhenAppliedMigrationIsAbsentFromTargetArtifact(): void
    {
        $directory = $this->directory(['001_initial.sql' => 'SELECT 1']);
        $writes = 0;
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('createCommand')->willReturnCallback(function (?string $sql) use (&$writes): CommandInterface {
            $command = $this->createMock(CommandInterface::class);
            $command->method('execute')->willReturnCallback(static function () use (&$writes): int {
                ++$writes;
                return 1;
            });
            if (str_contains($sql ?? '', 'to_regclass')) {
                $command->method('queryScalar')->willReturn('platform_migrations');
            }
            if (str_contains($sql ?? '', 'SELECT migration_name')) {
                $command->method('queryColumn')->willReturn(['001_initial.sql', '002_removed.sql']);
            }
            return $command;
        });
        try {
            try {
                (new RuntimeMigrationArtifact($db))->validateHistory($directory);
                self::fail('Invalid history was applied.');
            } catch (DomainException) {
                self::assertSame(0, $writes);
            }
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testValidAppliedHistoryAndNewTargetMigrationAreAllowed(): void
    {
        $directory = $this->directory(['002_new.sql' => 'SELECT 2', '001_applied.sql' => 'SELECT 1']);
        $db = $this->createMock(ConnectionInterface::class);
        $db->method('createCommand')->willReturnCallback(function (?string $sql): CommandInterface {
            $command = $this->createMock(CommandInterface::class);
            if (str_contains($sql ?? '', 'to_regclass')) {
                $command->method('queryScalar')->willReturn('platform_migrations');
            }
            if (str_contains($sql ?? '', 'SELECT migration_name')) {
                $command->method('queryColumn')->willReturn(['001_applied.sql']);
            }
            return $command;
        });
        try {
            self::assertSame(
                ['001_applied.sql', '002_new.sql'],
                (new RuntimeMigrationArtifact($db))->validateHistory($directory),
            );
        } finally {
            $this->removeDirectory($directory);
        }
    }

    public function testEmptyArtifactFailsClosed(): void
    {
        $directory = $this->directory([]);
        $db = $this->createMock(ConnectionInterface::class);
        try {
            $this->expectException(DomainException::class);
            (new RuntimeMigrationArtifact($db))->validateHistory($directory);
        } finally {
            $this->removeDirectory($directory);
        }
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
