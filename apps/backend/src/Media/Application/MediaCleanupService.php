<?php

declare(strict_types=1);

namespace App\Media\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Bounded, idempotent maintenance for expired uploads and stuck processing jobs. */
final readonly class MediaCleanupService
{
    public function __construct(private ConnectionInterface $db) {}

    public function cleanup(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        return $this->expireUploads($limit) + $this->failExhaustedJobs($limit);
    }

    public function expireUploads(int $limit): int
    {
        $rows = $this->db->createCommand(
            "SELECT a.id::text, a.storage_key::text AS \"storageKey\",
                    s.staging_key
             FROM media.assets a
             LEFT JOIN media.upload_sessions s ON s.asset_id = a.id
             WHERE a.deleted_at IS NULL
               AND a.status IN ('RESERVED', 'UPLOADING')
               AND (s.expires_at <= now() OR (s.id IS NULL AND a.created_at < now() - interval '24 hours'))
             ORDER BY a.created_at ASC
             LIMIT :limit
             FOR UPDATE OF a SKIP LOCKED",
            [':limit' => $limit],
        )->queryAll();
        $expired = 0;
        foreach ($rows as $row) {
            $assetId = (string) ($row['id'] ?? '');
            $expired += $this->db->transaction(function () use ($row, $assetId): int {
                $affected = $this->db->createCommand(
                    "UPDATE media.assets
                     SET status = 'EXPIRED', failure_code = 'upload_expired', media_state = 'NONE', updated_at = now()
                     WHERE id = CAST(:id AS uuid) AND status IN ('RESERVED', 'UPLOADING')",
                    [':id' => $assetId],
                )->execute();
                if ($affected === 0) {
                    return 0;
                }
                $this->db->createCommand(
                    'DELETE FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid)',
                    [':id' => $assetId],
                )->execute();
                $this->queueObject((string) ($row['storageKey'] ?? ''));
                $stagingKey = $row['staging_key'] ?? null;
                if (is_string($stagingKey) && $stagingKey !== '') {
                    $this->queueObject($stagingKey);
                }
                return 1;
            });
        }
        return $expired;
    }

    public function failExhaustedJobs(int $limit): int
    {
        $rows = $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET state = 'FAILED', finished_at = now(), lease_expires_at = NULL,
                 error_code = COALESCE(error_code, 'attempts_exhausted'), updated_at = now()
             WHERE id IN (
                SELECT id FROM media.processing_jobs
                WHERE attempt_count >= max_attempts
                  AND (state = 'PENDING' AND available_at < now() - interval '1 hour'
                       OR state = 'RUNNING' AND lease_expires_at < now())
                ORDER BY updated_at ASC
                LIMIT :limit
                FOR UPDATE SKIP LOCKED
             )
             RETURNING asset_id::text",
            [':limit' => $limit],
        )->queryColumn();
        foreach ($rows as $assetId) {
            $this->db->createCommand(
                "UPDATE media.assets
                 SET media_state = 'FAILED', media_error = 'attempts_exhausted', updated_at = now()
                 WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL",
                [':id' => $assetId],
            )->execute();
        }
        return count($rows);
    }

    private function queueObject(string $key): void
    {
        $objectKey = $key;
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $key) === 1) {
            $objectKey = 'objects/' . strtolower($key);
        }
        if ($objectKey === '' || strlen($objectKey) > 160) {
            return;
        }
        $this->db->createCommand(
            "INSERT INTO storage.object_cleanup(object_key, not_before)
             VALUES(:key, now() + interval '1 hour')
             ON CONFLICT(object_key) DO UPDATE SET completed_at = NULL, not_before = EXCLUDED.not_before,
                 last_error = NULL",
            [':key' => $objectKey],
        )->execute();
    }
}
