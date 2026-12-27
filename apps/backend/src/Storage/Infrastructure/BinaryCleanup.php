<?php

declare(strict_types=1);

namespace App\Storage\Infrastructure;

use App\Branding\BrandingSettings;
use App\Core\Settings\Application\SystemSettingsRepository;
use App\Core\Time\Application\ClockInterface;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\StorageObjectAdapter;
use App\Storage\Application\StorageReferences;
use Aws\Exception\AwsException;
use DateTimeImmutable;
use DomainException;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Committed deletion outboxes are reconciled against references under the backup lock. */
final readonly class BinaryCleanup implements StorageCleanup
{
    private const BATCH_SIZE = 50;

    public function __construct(
        private ConnectionInterface $db,
        private StorageFileAdapter $files,
        private StorageReferences $media,
        private ?StorageReferences $education,
        private SystemSettingsRepository $settings,
        private ClockInterface $clock,
        private ?S3Objects $objects = null,
        private ?S3Config $config = null,
        private ?S3ClientFactory $clients = null,
    ) {}

    public function queue(array $keys, int $delaySeconds = 0): void
    {
        if ($keys === []) {
            return;
        }
        $this->db->createCommand(
            "INSERT INTO storage.object_cleanup(object_key, not_before)
             SELECT value, now() + CAST(:delay AS int) * interval '1 second'
             FROM jsonb_array_elements_text(CAST(:keys AS jsonb)) ORDER BY value
             ON CONFLICT(object_key) DO UPDATE SET
                 not_before = CASE WHEN storage.object_cleanup.completed_at IS NULL
                     THEN greatest(storage.object_cleanup.not_before, EXCLUDED.not_before)
                     ELSE EXCLUDED.not_before END,
                 completed_at = NULL, last_error = NULL",
            [
                ':keys' => json_encode(self::paths($keys), JSON_THROW_ON_ERROR),
                ':delay' => max(0, $delaySeconds),
            ],
        )->execute();
    }

    public function claimPendingWrite(string $key): bool
    {
        if ($this->db->getTransaction() === null) {
            throw new DomainException('Storage publication requires a metadata transaction.');
        }
        return $this->db->createCommand(
            'DELETE FROM storage.object_cleanup WHERE object_key = :key AND completed_at IS NULL
                AND transfer_id IS NULL AND multipart_upload_id IS NULL AND attempts = 0
                AND not_before > clock_timestamp()',
            [':key' => S3Objects::objectKey($key)],
        )->execute() === 1;
    }

    public function deleteQueued(array $keys): array
    {
        // A nested transaction may still roll back. Only the worker can drain after its commit.
        if ($keys === [] || $this->db->getTransaction() !== null) {
            return [];
        }
        return $this->process(self::paths($keys), binaryQueue: false, onlyExisting: true);
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private static function paths(array $keys): array
    {
        $paths = [];
        foreach ($keys as $key) {
            $isIcon = str_starts_with($key, 'branding/') && BrandingSettings::uuid(substr($key, 9));
            $paths[] = $isIcon || str_starts_with($key, 'staging/') ? $key : S3Objects::objectKey($key);
        }
        return array_values(array_unique($paths));
    }

    public function queueOrphans(): int
    {
        $this->assertCommitted();
        $queued = $this->reconcileTransfers();
        foreach ($this->orphanPages(self::BATCH_SIZE) as $page) {
            if ($page['keys'] !== []) {
                $queued += $this->db->createCommand(
                    'INSERT INTO storage.binary_cleanup(storage_key)
                     SELECT unnest(CAST(:keys AS uuid[])) ORDER BY 1 ON CONFLICT(storage_key) DO NOTHING',
                    [':keys' => '{' . implode(',', $page['keys']) . '}'],
                )->execute();
            }
            foreach ($page['objects'] as $object) {
                $queued += $this->queueObject($object['path'], $object['upload']);
            }
        }
        return $queued;
    }

    /** @return \Generator<int,int> Read-only. Does not reconcile transfers or write either cleanup queue. */
    public function orphanCounts(int $pageSize): \Generator
    {
        if ($pageSize < 1 || $pageSize > 1000) {
            throw new DomainException('Invalid inventory page size.');
        }
        if (!$this->files instanceof StorageObjectAdapter) {
            throw new DomainException('Storage inventory unavailable.');
        }
        foreach ($this->orphanPages($pageSize) as $page) {
            yield count($page['keys']) + count($page['objects']);
        }
    }

    /** @return \Generator<int,array{keys:list<string>,objects:list<array{path:string,upload:?string}>}> */
    private function orphanPages(int $pageSize): \Generator
    {
        if (!$this->files instanceof StorageObjectAdapter) {
            return;
        }
        $cutoff = $this->clock->now()->modify('-1 day');
        foreach ($this->files->keyPagesBefore($cutoff, $pageSize) as $keys) {
            $used = $keys === [] ? [] : $this->references($keys, []);
            yield ['keys' => array_values(array_diff($keys, array_keys($used))), 'objects' => []];
        }
        if ($this->objects !== null && $this->config !== null) {
            foreach (['branding/', 'staging/'] as $prefix) {
                foreach ($this->objects->keyPagesBefore($this->config->bucketStorage, $prefix, $cutoff, $pageSize) as $paths) {
                    $used = $paths === [] ? [] : $this->references([], $paths);
                    $objects = [];
                    foreach ($paths as $path) {
                        if (!isset($used[$path])) {
                            $objects[] = ['path' => $path, 'upload' => null];
                        }
                    }
                    yield ['keys' => [], 'objects' => $objects];
                }
            }
        }
        foreach ($this->multipartOrphans($cutoff, $pageSize) as $objects) {
            yield ['keys' => [], 'objects' => $objects];
        }
    }

    public function drain(int $limit = 100): int
    {
        $this->assertCommitted();
        $limit = max(1, min(1000, $limit));
        // Referenced jobs stay pending. Rotate them behind untried entries.
        /** @var list<string> $binaries */
        $binaries = $this->db->createCommand('SELECT storage_key::text FROM storage.binary_cleanup
            WHERE completed_at IS NULL ORDER BY attempts, queued_at, storage_key LIMIT :limit', [':limit' => $limit])->queryColumn();
        /** @var list<string> $objects */
        $objects = $this->db->createCommand(
            'SELECT object_key FROM storage.object_cleanup
            WHERE completed_at IS NULL AND not_before <= now() ORDER BY attempts, queued_at, object_key LIMIT :limit',
            [':limit' => $limit],
        )->queryColumn();
        return count($this->process($binaries, binaryQueue: true)) + count($this->process($objects, binaryQueue: false));
    }

    public function reconcileTransfers(): int
    {
        $this->assertCommitted();
        return $this->db->transaction(function (): int {
            $rows = $this->db->createCommand("SELECT id::text,staging_key,multipart_upload_id,final_storage_key::text,direction
                FROM storage.transfers WHERE status IN ('pending','uploading','verifying') AND expires_at<=now()
                ORDER BY expires_at LIMIT 1000 FOR UPDATE SKIP LOCKED")->queryAll();
            foreach ($rows as $row) {
                $this->db->createCommand("UPDATE storage.transfers SET status='expired',reserved_bytes=0,reserved_files=0,updated_at=now()
                    WHERE id=CAST(:id AS uuid)", [':id' => $row['id']])->execute();
                if ($row['direction'] !== 'upload') {
                    continue;
                }
                if (!is_string($row['staging_key']) || !is_string($row['id'])
                    || ($row['multipart_upload_id'] !== null && !is_string($row['multipart_upload_id']))) {
                    throw new DomainException('Incomplete transfer cleanup metadata.');
                }
                $this->queueObject($row['staging_key'], $row['multipart_upload_id'], $row['id'], 960);
                $this->db->createCommand('INSERT INTO storage.binary_cleanup(storage_key) VALUES(CAST(:key AS uuid))
                    ON CONFLICT(storage_key) DO NOTHING', [':key' => $row['final_storage_key']])->execute();
            }
            return count($rows);
        });
    }

    /**
     * @param list<string> $keys
     * @return list<string>
     */
    private function process(array $keys, bool $binaryQueue, bool $onlyExisting = false): array
    {
        $completed = [];
        foreach (array_chunk($keys, self::BATCH_SIZE) as $batch) {
            try {
                /** @var list<string> $deleted */
                $deleted = $this->db->transaction(function () use ($batch, $binaryQueue, $onlyExisting): array {
                    $this->lockBackup();
                    $sql = $binaryQueue
                        ? 'SELECT storage_key::text AS path, NULL::text AS multipart_upload_id FROM storage.binary_cleanup
                           WHERE storage_key = ANY(CAST(:keys AS uuid[])) AND completed_at IS NULL ORDER BY storage_key FOR UPDATE SKIP LOCKED'
                        : 'SELECT object_key AS path, multipart_upload_id FROM storage.object_cleanup
                           WHERE object_key IN (SELECT jsonb_array_elements_text(CAST(:keys AS jsonb)))
                             AND completed_at IS NULL AND not_before <= now() ORDER BY object_key FOR UPDATE SKIP LOCKED';
                    /** @var list<array{path:string,multipart_upload_id:?string}> $rows */
                    $rows = $this->db->createCommand($sql, [
                        ':keys' => $binaryQueue ? '{' . implode(',', $batch) . '}' : json_encode($batch, JSON_THROW_ON_ERROR),
                    ])->queryAll();
                    if ($rows === []) {
                        return [];
                    }

                    $binaries = [];
                    $objects = [];
                    foreach ($rows as $row) {
                        $path = $row['path'];
                        if (!$binaryQueue) {
                            $objects[] = $path;
                        }
                        if ($binaryQueue || str_starts_with($path, 'objects/')) {
                            $binaries[$path] = $binaryQueue ? $path : substr($path, 8);
                        }
                    }
                    $used = $this->references(array_values($binaries), $objects);
                    $result = [];
                    $deleted = [];
                    foreach ($rows as $row) {
                        $path = $row['path'];
                        $key = $binaries[$path] ?? $path;
                        $done = false;
                        $error = null;
                        if (!isset($used[$path]) && !isset($used[$key])) {
                            try {
                                if (isset($binaries[$path])) {
                                    if (!$onlyExisting || $this->files->exists($key)) {
                                        $this->files->delete($key);
                                        $deleted[] = $key;
                                    }
                                } elseif ($this->deleteObject($path, $row['multipart_upload_id']) || !$onlyExisting) {
                                    $deleted[] = $key;
                                }
                                $done = true;
                            } catch (Throwable) {
                                $error = 'object_delete_failed';
                            }
                        }
                        $result[] = ['path' => $path, 'done' => $done, 'error' => $error];
                    }
                    $this->recordAttempts($binaryQueue, $result);
                    return $deleted;
                });
                array_push($completed, ...$deleted);
            } catch (Throwable) {
                // In particular, a failed reference check must retain the entire batch.
                $this->recordAttempts($binaryQueue, array_map(
                    static fn(string $path): array => ['path' => $path, 'done' => false, 'error' => 'reference_check_failed'],
                    $batch,
                ));
            }
        }
        return $completed;
    }

    /** @param list<array{path:string,done:bool,error:?string}> $attempts */
    private function recordAttempts(bool $binaryQueue, array $attempts): void
    {
        $table = $binaryQueue ? 'storage.binary_cleanup' : 'storage.object_cleanup';
        $match = $binaryQueue ? 'job.storage_key = result.path::uuid' : 'job.object_key = result.path';
        $this->db->createCommand(
            "UPDATE {$table} AS job SET completed_at = CASE WHEN result.done THEN now() END,
                attempts = job.attempts + 1, last_error = result.error
             FROM jsonb_to_recordset(CAST(:attempts AS jsonb)) AS result(path text, done boolean, error text)
             WHERE {$match} AND job.completed_at IS NULL",
            [':attempts' => json_encode($attempts, JSON_THROW_ON_ERROR)],
        )->execute();
    }

    private function deleteObject(string $path, ?string $upload): bool
    {
        if (!str_starts_with($path, 'staging/') && !str_starts_with($path, 'branding/')) {
            throw new DomainException('Unsupported cleanup path.');
        }
        $bucket = $this->config?->bucketStorage;
        if ($this->objects === null || $bucket === null) {
            if ($upload !== null || $this->files instanceof S3StorageFileAdapter) {
                throw new StorageError(503, 's3_unavailable');
            }
            if (!$this->files->exists($path)) {
                return false;
            }
            $this->files->delete($path);
            return true;
        }
        if ($upload !== null) {
            if ($this->clients === null) {
                throw new StorageError(503, 's3_unavailable');
            }
            try {
                $this->clients->internal()->abortMultipartUpload(['Bucket' => $bucket, 'Key' => $path, 'UploadId' => $upload]);
            } catch (AwsException $error) {
                if ($error->getAwsErrorCode() !== 'NoSuchUpload') {
                    throw $error;
                }
            }
        }
        $this->objects->delete($bucket, $path);
        return true;
    }

    /** @return iterable<list<array{path:string,upload:string}>> */
    private function multipartOrphans(DateTimeImmutable $cutoff, int $pageSize): iterable
    {
        if ($this->clients === null || $this->config === null) {
            return;
        }
        $pages = $this->clients->internal()->getPaginator('ListMultipartUploads', [
            'Bucket' => $this->config->bucketStorage, 'Prefix' => 'staging/', 'MaxUploads' => $pageSize,
        ]);
        foreach ($pages as $page) {
            $objects = [];
            $uploads = $page['Uploads'] ?? [];
            if (!is_array($uploads)) {
                throw new StorageError(503, 's3_unavailable');
            }
            foreach ($uploads as $upload) {
                if (!is_array($upload)) {
                    throw new StorageError(503, 's3_unavailable');
                }
                $key = $upload['Key'] ?? null;
                $uploadId = $upload['UploadId'] ?? null;
                if (!is_string($key) || !is_string($uploadId)) {
                    throw new StorageError(503, 's3_unavailable');
                }
                if (!str_starts_with($key, 'staging/') || $uploadId === '') {
                    throw new StorageError(503, 's3_unavailable');
                }
                if (S3Objects::timestamp($upload['Initiated'] ?? null) >= $cutoff) {
                    continue;
                }
                $active = $this->db->createCommand(
                    "SELECT 1 FROM storage.transfers WHERE staging_key=:key
                    AND multipart_upload_id=:upload AND status IN ('pending','uploading','verifying')",
                    [':key' => $key, ':upload' => $uploadId],
                )->queryScalar();
                if ($active === false) {
                    $objects[] = ['path' => $key, 'upload' => $uploadId];
                }
            }
            yield $objects;
        }
    }

    private function queueObject(string $key, ?string $upload = null, ?string $transfer = null, int $delay = 0): int
    {
        return $this->db->createCommand(
            'INSERT INTO storage.object_cleanup(object_key,multipart_upload_id,transfer_id,not_before)
            VALUES(:key,:upload,CAST(:transfer AS uuid),now()+CAST(:delay AS int)*interval \'1 second\')
            ON CONFLICT(object_key) DO UPDATE SET multipart_upload_id=EXCLUDED.multipart_upload_id,
                transfer_id=EXCLUDED.transfer_id,not_before=EXCLUDED.not_before,completed_at=NULL,last_error=NULL
                WHERE storage.object_cleanup.completed_at IS NOT NULL',
            [':key' => $key, ':upload' => $upload, ':transfer' => $transfer, ':delay' => $delay],
        )->execute();
    }

    /**
     * @param list<string> $storageKeys
     * @param list<string> $objectKeys
     * @return array<string,true>
     */
    private function references(array $storageKeys, array $objectKeys): array
    {
        /** @var list<string> $own */
        $own = $this->db->createCommand(
            "SELECT storage_key::text FROM storage.versions WHERE storage_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT final_storage_key::text FROM storage.transfers
             WHERE direction = 'upload' AND status IN ('pending', 'uploading', 'verifying')
               AND final_storage_key = ANY(CAST(:keys AS uuid[]))
             UNION ALL
             SELECT staging_key FROM storage.transfers
             WHERE status IN ('pending', 'uploading', 'verifying')
               AND staging_key IN (SELECT jsonb_array_elements_text(CAST(:objects AS jsonb)))",
            [
                ':keys' => '{' . implode(',', $storageKeys) . '}',
                ':objects' => json_encode($objectKeys, JSON_THROW_ON_ERROR),
            ],
        )->queryColumn();
        $used = [...$own, ...$this->media->referencedKeys($storageKeys, $objectKeys)];
        // Installed data survives feature deactivation. A missing provider for an installed
        // schema must keep the queue pending even in a Core-only application build.
        if ($this->db->createCommand("SELECT 1 FROM pg_namespace WHERE nspname = 'education'")->queryScalar() !== false) {
            if ($this->education === null) {
                throw new DomainException('Education reference checks unavailable.');
            }
            array_push($used, ...$this->education->referencedKeys($storageKeys, $objectKeys));
        }
        foreach ($objectKeys as $path) {
            if (str_starts_with($path, 'branding/')) {
                $icon = $this->settings->findByKey(BrandingSettings::FAVICON)?->value;
                $iconId = is_array($icon) ? ($icon['id'] ?? null) : null;
                if (is_string($iconId)) {
                    $used[] = 'branding/' . $iconId;
                }
                break;
            }
        }
        return array_fill_keys($used, true);
    }

    private function lockBackup(): void
    {
        $this->db->createCommand("SELECT pg_advisory_xact_lock(hashtextextended('platform.storage.backup',0))")->queryScalar();
    }

    private function assertCommitted(): void
    {
        if ($this->db->getTransaction() !== null) {
            throw new DomainException('Cleanup requires committed metadata.');
        }
    }
}
