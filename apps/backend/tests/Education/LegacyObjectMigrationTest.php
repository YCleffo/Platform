<?php

declare(strict_types=1);

namespace App\Tests\Education;

use App\Core\Shared\Infrastructure\TestRuntimeGuard;
use App\Environment;
use App\Storage\Infrastructure\LegacyObjectMigration;
use App\Storage\Infrastructure\S3Config;
use App\Storage\Infrastructure\S3Objects;
use DomainException;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class LegacyObjectMigrationTest extends TestCase
{
    public function testMissingEducationProviderStopsTheExplicitMigrationWithoutBreakingStorage(): void
    {
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $migration = new LegacyObjectMigration($db, $container->get(S3Objects::class), $container->get(S3Config::class));
        $root = sys_get_temp_dir() . '/core-source-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root, 0700));
        try {
            self::assertSame('dry-run', $migration->run('storage', $root)['mode']);
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('Education migration source is unavailable.');
            $migration->run('education', $root);
        } finally {
            rmdir($root);
        }
    }

    public function testEducationInventoryIncludesRetainedHomeworkAndRejectsConflictingChecksums(): void
    {
        self::assertSame('1', getenv('EDUCATION_ENABLED'));
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $db = $container->get(ConnectionInterface::class);
        self::assertInstanceOf(ConnectionInterface::class, $db);
        TestRuntimeGuard::assertDestructiveOperationsAllowed($db);
        $migration = $container->get(LegacyObjectMigration::class);
        $root = sys_get_temp_dir() . '/education-source-' . bin2hex(random_bytes(12));
        self::assertTrue(mkdir($root, 0700));
        $tx = $db->beginTransaction();
        try {
            $file = (string) $db->createCommand(
                "INSERT INTO education.files
                (organization_id, owner_account_id, owner_person_id, name, mime, size_bytes, sha256, storage_key)
                VALUES (uuidv7(), uuidv7(), uuidv7(), 'file', 'text/plain', 4, :sha, uuidv7()) RETURNING storage_key::text",
                [':sha' => hash('sha256', 'file')],
            )->queryScalar();
            $work = (string) $db->createCommand("WITH assignment AS (INSERT INTO education.homework_assignments
                    (organization_id, author_account_id, author_person_id, title, type, deleted_at)
                    VALUES (uuidv7(), uuidv7(), uuidv7(), 'Fixture', 'text', now()) RETURNING *)
                INSERT INTO education.homework_files
                    (organization_id, assignment_id, owner_person_id, purpose, name, mime, size_bytes, sha256, storage_key)
                SELECT organization_id, id, author_person_id, 'material', 'work', 'text/plain', 4, :sha, uuidv7() FROM assignment
                RETURNING storage_key::text", [':sha' => hash('sha256', 'work')])->queryScalar();
            $before = $migration->run('education', $root);
            self::assertFalse($before['success']);
            self::assertContains(['key' => $file, 'error' => 'source_missing_or_unsafe'], $before['errors']);
            self::assertContains(['key' => $work, 'error' => 'source_missing_or_unsafe'], $before['errors']);
            self::assertSame(4, file_put_contents("$root/$file", 'file'));
            self::assertSame(4, file_put_contents("$root/$work", 'work'));
            $verified = $migration->run('education', $root);
            self::assertSame('dry-run', $verified['mode']);
            self::assertSame($before['verifiedSourceObjects'] + 2, $verified['verifiedSourceObjects']);
            self::assertSame(0, $verified['sourcesDeleted']);
            self::assertSame(0, (int) $db->createCommand('SELECT count(*) FROM storage.object_migrations
                WHERE storage_key IN (:file, :work)', [':file' => $file, ':work' => $work])->queryScalar());
            self::assertSame(4, file_put_contents("$root/$work", 'edit'));
            $changed = $migration->run('education', $root);
            self::assertFalse($changed['success']);
            self::assertContains(['key' => $work, 'error' => 'source_checksum_or_size_mismatch'], $changed['errors']);

            $db->createCommand('UPDATE education.homework_files SET storage_key = :file, sha256 = :sha
                WHERE storage_key = :work', [':file' => $file, ':work' => $work, ':sha' => hash('sha256', 'file')])->execute();
            self::assertSame($before['referencedObjects'] - 1, $migration->run('education', $root)['referencedObjects']);
            $db->createCommand(
                'UPDATE education.homework_files SET sha256 = :sha WHERE storage_key = :file',
                [':file' => $file, ':sha' => hash('sha256', 'work')],
            )->execute();
            $this->expectException(DomainException::class);
            $this->expectExceptionMessage('Conflicting metadata references the same object key.');
            $migration->run('education', $root);
        } finally {
            $tx->rollBack();
            foreach ([$file ?? null, $work ?? null] as $key) {
                if ($key !== null && is_file("$root/$key")) {
                    unlink("$root/$key");
                }
            }
            rmdir($root);
        }
    }
}
