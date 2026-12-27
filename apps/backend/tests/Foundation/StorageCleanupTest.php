<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Settings\Application\SystemSettingsRepository;
use App\Core\Time\Application\ClockInterface;
use App\Core\Time\Infrastructure\SystemClock;
use App\Education\Infrastructure\EducationStorageReferences;
use App\Environment;
use App\Media\Infrastructure\MediaStorageReferences;
use App\PlatformRuntime\Scheduler\SchedulerLoop;
use App\Storage\Console\OrphanInventoryJob;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Infrastructure\BinaryCleanup;
use App\Tests\Storage02\ObservedS3Objects;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class StorageCleanupTest extends TestCase
{
    private ConnectionInterface $db;
    private StorageFileAdapter $files;
    private StorageCleanup $cleanup;
    private SystemSettingsRepository $settings;
    /** @var list<string> */
    private array $keys = [];

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))->getContainer();
        $this->db = $container->get(ConnectionInterface::class);
        $this->files = $container->get(StorageFileAdapter::class);
        $this->cleanup = $container->get(StorageCleanup::class);
        $this->settings = $container->get(SystemSettingsRepository::class);
    }

    protected function tearDown(): void
    {
        foreach ($this->keys as $key) {
            $this->db->createCommand(
                'DELETE FROM storage.object_cleanup WHERE object_key IN (:object, :staging)',
                [':object' => 'objects/' . $key, ':staging' => 'staging/' . $key],
            )->execute();
            if ($this->files->exists($key)) {
                $this->files->delete($key);
            }
        }
    }

    public function testReleaseRequiresCommitAndDrainsOnlyTheRequestedKeys(): void
    {
        $key = $this->writeBinary();
        $other = $this->writeBinary();
        $transaction = $this->db->beginTransaction();
        try {
            $this->cleanup->queue([$key]);
            self::assertSame([], $this->cleanup->deleteQueued([$key]));
            self::assertTrue($this->files->exists($key));
        } finally {
            $transaction->rollBack();
        }
        self::assertSame([], $this->cleanup->deleteQueued([$key]));
        self::assertTrue($this->files->exists($key));

        $this->cleanup->queue([$key, $key], 3600);
        $this->cleanup->queue([$other]);
        self::assertSame([], $this->cleanup->deleteQueued([$key]));
        self::assertTrue($this->files->exists($key));
        self::assertTrue($this->files->exists($other));
        $this->db->createCommand('UPDATE storage.object_cleanup SET not_before = now() WHERE object_key=:key', [
            ':key' => 'objects/' . $key,
        ])->execute();
        self::assertSame([$key], $this->cleanup->deleteQueued([$key, $key]));
        self::assertSame([], $this->cleanup->deleteQueued([$key]));
        self::assertFalse($this->files->exists($key));
        self::assertTrue($this->files->exists($other));
        self::assertSame([$other], $this->cleanup->deleteQueued([$other]));
    }

    public function testOrphanInventoryPagesCountOldObjectsWithoutChangingQueuesOrDeletingFiles(): void
    {
        $files = new ObservedS3Objects();
        $keys = [];
        try {
            foreach ([1, 2] as $i) {
                $key = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
                $keys[] = $key;
                $stream = fopen('php://temp', 'w+b');
                try {
                    fwrite($stream, 'test' . $i);
                    rewind($stream);
                    $files->write($key, $stream);
                } finally {
                    fclose($stream);
                }
            }
            $fresh = new BinaryCleanup(
                $this->db,
                $files,
                new MediaStorageReferences($this->db),
                new EducationStorageReferences($this->db),
                $this->settings,
                new SystemClock(),
            );
            self::assertSame(0, $fresh->queueOrphans());
            $old = new BinaryCleanup(
                $this->db,
                $files,
                new MediaStorageReferences($this->db),
                new EducationStorageReferences($this->db),
                $this->settings,
                clock: new class implements ClockInterface {
                    public function now(): \DateTimeImmutable
                    {
                        return new \DateTimeImmutable('+2 days');
                    }
                },
            );
            $pages = iterator_to_array($old->orphanCounts(1), false);
            self::assertSame(2, array_sum($pages));
            self::assertSame(1, max($pages));
            $this->assertInventoryScheduling($old, count($pages), $keys);
            self::assertSame($keys, $files->keys());
            self::assertSame(0, (int) $this->db->createCommand(
                'SELECT count(*) FROM storage.binary_cleanup WHERE storage_key = ANY(CAST(:ids AS uuid[]))',
                [':ids' => '{' . implode(',', $keys) . '}'],
            )->queryScalar());
            self::assertSame(2, $old->queueOrphans());
            self::assertSame(0, $old->queueOrphans());
            self::assertSame($keys, $files->keys());
        } finally {
            $this->db->createCommand(
                'DELETE FROM storage.binary_cleanup WHERE storage_key = ANY(CAST(:ids AS uuid[]))',
                [':ids' => '{' . implode(',', $keys) . '}'],
            )->execute();
            $files->removeOwned();
        }
    }

    /** @param list<string> $keys */
    private function assertInventoryScheduling(BinaryCleanup $cleanup, int $pageCount, array $keys): void
    {
        $previous = getenv();
        $reports = [];
        $log = static function (string $line) use (&$reports): void {
            $reports[] = json_decode($line, true, 32, JSON_THROW_ON_ERROR);
        };
        try {
            putenv('STORAGE_ORPHAN_SCAN_ENABLED');
            self::assertFalse(OrphanInventoryJob::schedule($cleanup, true, $log)->enabled);
            putenv('STORAGE_ORPHAN_SCAN_ENABLED=true');
            putenv('STORAGE_ORPHAN_SCAN_BATCH_LIMIT=1');
            self::assertFalse(OrphanInventoryJob::schedule($cleanup, false, $log)->enabled);
            $job = OrphanInventoryJob::schedule($cleanup, true, $log);
            self::assertTrue($job->enabled);
            self::assertSame(1, $job->batchLimit);
            $loop = new SchedulerLoop($this->db, [$job], $log);
            for ($i = 0; $i <= $pageCount; ++$i) {
                $loop->tick((float) ($job->intervalSeconds * $i));
            }
            $progress = array_values(array_filter($reports, static fn(array $row) => isset($row['complete'])));
            self::assertCount($pageCount + 1, $progress);
            self::assertSame(1, $progress[0]['pages']);
            self::assertFalse($progress[0]['complete']);
            self::assertSame($pageCount, $progress[$pageCount]['pages']);
            self::assertSame(2, $progress[$pageCount]['orphans']);
            self::assertTrue($progress[$pageCount]['complete']);
            self::assertSame(2, $reports[array_key_last($reports)]['processed']);
            foreach ($keys as $key) {
                self::assertStringNotContainsString($key, json_encode($reports, JSON_THROW_ON_ERROR));
            }
        } finally {
            foreach (['STORAGE_ORPHAN_SCAN_ENABLED', 'STORAGE_ORPHAN_SCAN_BATCH_LIMIT'] as $name) {
                putenv(isset($previous[$name]) ? $name . '=' . $previous[$name] : $name);
            }
        }
    }

    public function testProductionInventoryVisitsAllObjectPrefixesAndMultipartUploads(): void
    {
        self::assertInstanceOf(BinaryCleanup::class, $this->cleanup);
        $pages = iterator_to_array($this->cleanup->orphanCounts(100), false);
        self::assertGreaterThanOrEqual(4, count($pages));
    }

    public function testPublicationCanClaimOnlyUnexpiredWritesAndRollbackPreservesCleanup(): void
    {
        $key = $this->writeBinary();
        $expired = $this->writeBinary();
        $this->cleanup->queue([$key], 3600);
        $this->cleanup->queue([$expired]);
        $transaction = $this->db->beginTransaction();
        try {
            self::assertFalse($this->cleanup->claimPendingWrite($expired));
            self::assertTrue($this->cleanup->claimPendingWrite($key));
            self::assertFalse($this->cleanup->claimPendingWrite($key));
        } finally {
            $transaction->rollBack();
        }
        self::assertTrue($this->db->transaction(fn() => $this->cleanup->claimPendingWrite($key)));
        self::assertSame([$expired], $this->cleanup->deleteQueued([$key, $expired]));
        self::assertTrue($this->files->exists($key));
    }

    public function testScheduledBatchOnlyDrainsCommittedCandidatesThatAreDue(): void
    {
        $due = $this->writeBinary();
        $later = $this->writeBinary();
        $unlisted = $this->writeBinary();
        $this->cleanup->queue([$due]);
        $this->cleanup->queue([$later], 3600);

        self::assertInstanceOf(BinaryCleanup::class, $this->cleanup);
        self::assertGreaterThanOrEqual(1, $this->cleanup->drain(100));
        self::assertFalse($this->files->exists($due));
        self::assertTrue($this->files->exists($later));
        self::assertTrue($this->files->exists($unlisted));
    }

    public function testBrandingCleanupAcceptsOnlyIconUuidsAndKeepsTheStagingDelay(): void
    {
        $id = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        $transaction = $this->db->beginTransaction();
        try {
            $this->cleanup->queue(['branding/' . $id]);
            $this->cleanup->queue(['staging/' . $id . '/branding'], 600);
            self::assertSame(2, (int) $this->db->createCommand(
                'SELECT count(*) FROM storage.object_cleanup WHERE (object_key = :icon AND not_before <= now())
                 OR (object_key = :staging AND not_before >= now() + interval \'600 seconds\')',
                [':icon' => 'branding/' . $id, ':staging' => 'staging/' . $id . '/branding'],
            )->queryScalar());
            $this->expectException(\App\Storage\Application\StorageError::class);
            $this->cleanup->queue(['branding/../private']);
        } finally {
            $transaction->rollBack();
        }
    }

    public function testCoreOnlyBuildRequiresTheEducationProviderIfItsSchemaRemains(): void
    {
        $key = $this->writeBinary();
        $cleanup = new BinaryCleanup($this->db, $this->files, new MediaStorageReferences($this->db), null, $this->settings, new SystemClock());
        $cleanup->queue([$key]);
        $installed = $this->db->createCommand("SELECT 1 FROM pg_namespace WHERE nspname = 'education'")->queryScalar() !== false;
        if ($installed) {
            self::assertSame([], $cleanup->deleteQueued([$key]));
            self::assertTrue($this->files->exists($key));
            self::assertSame('reference_check_failed', $this->db->createCommand(
                'SELECT last_error FROM storage.object_cleanup WHERE object_key=:key AND completed_at IS NULL',
                [':key' => 'objects/' . $key],
            )->queryScalar());
            self::assertSame([$key], $this->cleanup->deleteQueued([$key]));
        } else {
            self::assertSame([$key], $cleanup->deleteQueued([$key]));
        }
        self::assertFalse($this->files->exists($key));
    }

    public function testPendingTransferProtectsFinalAndStagingKeysUntilRelease(): void
    {
        $key = $this->writeBinary();
        $staging = 'staging/' . $key;
        $space = $this->db->createCommand(
            'INSERT INTO storage.spaces(organization_id, student_id, account_id) VALUES(uuidv7(), uuidv7(), uuidv7()) RETURNING id::text',
        )->queryScalar();
        try {
            $ticket = $this->db->createCommand(
                "INSERT INTO storage.tickets(space_id, purpose, path, token_hash, expires_at)
                 VALUES(CAST(:space AS uuid), 'upload', 'held.txt', :hash, now()+interval '1 hour') RETURNING id::text",
                [':space' => $space, ':hash' => hash('sha256', $key)],
            )->queryScalar();
            $this->db->createCommand(
                "INSERT INTO storage.transfers(ticket_id, space_id, actor_account_id, direction, path, status, mode,
                    expected_size, expected_sha256, staging_key, final_storage_key)
                 SELECT CAST(:ticket AS uuid), id, account_id, 'upload', 'held.txt', 'verifying', 'single',
                    5, :sha, :staging, CAST(:key AS uuid) FROM storage.spaces WHERE id=CAST(:space AS uuid)",
                [':ticket' => $ticket, ':space' => $space, ':sha' => hash('sha256', 'bytes'), ':staging' => $staging, ':key' => $key],
            )->execute();
            $this->cleanup->queue([$key, $staging]);
            self::assertSame([], $this->cleanup->deleteQueued([$key, $staging]));
            self::assertSame(2, (int) $this->db->createCommand(
                'SELECT count(*) FROM storage.object_cleanup WHERE object_key IN (:object, :staging)
                 AND completed_at IS NULL AND last_error IS NULL AND attempts = 1',
                [':object' => 'objects/' . $key, ':staging' => $staging],
            )->queryScalar());
            self::assertTrue($this->files->exists($key));
            $this->db->createCommand(
                "UPDATE storage.transfers SET status='aborted' WHERE ticket_id = CAST(:ticket AS uuid)",
                [':ticket' => $ticket],
            )->execute();
            self::assertContains($key, $this->cleanup->deleteQueued([$key, $staging]));
            self::assertFalse($this->files->exists($key));
        } finally {
            $this->db->createCommand('DELETE FROM storage.tickets WHERE space_id = CAST(:space AS uuid)', [':space' => $space])->execute();
            $this->db->createCommand('DELETE FROM storage.spaces WHERE id = CAST(:space AS uuid)', [':space' => $space])->execute();
        }
    }

    private function writeBinary(): string
    {
        $key = (string) $this->db->createCommand('SELECT uuidv7()::text')->queryScalar();
        $this->keys[] = $key;
        $stream = fopen('php://temp', 'w+b');
        try {
            fwrite($stream, 'bytes');
            rewind($stream);
            $this->files->write($key, $stream);
        } finally {
            fclose($stream);
        }
        self::assertTrue($this->files->exists($key));
        return $key;
    }
}
