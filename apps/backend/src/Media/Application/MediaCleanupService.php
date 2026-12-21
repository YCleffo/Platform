<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Domain\MediaStatus;
use App\Storage\Application\StorageCleanup;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Bounded, idempotent maintenance for expired uploads and stuck processing jobs. */
final readonly class MediaCleanupService
{
    public function __construct(
        private ConnectionInterface $db,
        private StorageCleanup $cleanup,
        private ?MediaUploadObserver $uploads = null,
    ) {}

    public function cleanup(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        return $this->expireUploads($limit) + $this->failExhaustedJobs($limit);
    }

    public function expireUploads(int $limit): int
    {
        $rows = $this->db->createCommand(
            "SELECT a.id::text, a.storage_key::text AS \"storageKey\",
                    a.organization_id::text, a.owner_account_id::text, a.owner_person_id::text
             FROM media.assets a
             WHERE a.deleted_at IS NULL
               AND a.status IN ('RESERVED', 'UPLOADING')
               AND (a.created_at < now() - interval '24 hours' OR EXISTS (
                   SELECT 1 FROM media.upload_sessions s WHERE s.asset_id = a.id AND s.expires_at <= now()))
               AND NOT EXISTS (SELECT 1 FROM media.upload_sessions s WHERE s.asset_id = a.id AND s.expires_at > now())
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
                     WHERE id = CAST(:id AS uuid) AND status IN ('RESERVED', 'UPLOADING') AND deleted_at IS NULL
                       AND NOT EXISTS (SELECT 1 FROM media.upload_sessions s WHERE s.asset_id = media.assets.id AND s.expires_at > now())",
                    [':id' => $assetId],
                )->execute();
                if ($affected === 0) {
                    return 0;
                }
                /** @var list<string> $stagingKeys */
                $stagingKeys = $this->db->createCommand(
                    'DELETE FROM media.upload_sessions WHERE asset_id = CAST(:id AS uuid) RETURNING staging_key',
                    [':id' => $assetId],
                )->queryColumn();
                $this->cleanup->queue([(string) $row['storageKey'], ...$stagingKeys], 3600);
                $this->uploads?->settled(
                    $assetId,
                    (string) $row['organization_id'],
                    (string) $row['owner_account_id'],
                    (string) $row['owner_person_id'],
                    MediaStatus::Expired,
                );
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
}
