<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Domain\MediaKind;
use App\Media\Domain\MediaProfile;
use App\Media\Infrastructure\MediaRuntimeConfig;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Durable PostgreSQL queue for one canonical processing job per asset. */
final readonly class MediaProcessingQueue
{
    public function __construct(
        private ConnectionInterface $db,
        private ?MediaRuntimeConfig $config = null,
    ) {}

    public function enqueue(string $assetId, bool $force = false): bool
    {
        return $this->db->transaction(function () use ($assetId, $force): bool {
            $asset = $this->db->createCommand(
                'SELECT id::text, kind, status, media_state, media_profile_version,
                        deleted_at::text AS "deletedAt"
                 FROM media.assets WHERE id = CAST(:id AS uuid) FOR UPDATE',
                [':id' => $assetId],
            )->queryOne();
            if (!is_array($asset) || ($asset['deletedAt'] ?? null) !== null) {
                return false;
            }
            $kind = MediaKind::tryFrom((string) $asset['kind']);
            if ($kind === null || $kind === MediaKind::Document || $asset['status'] !== 'READY') {
                return false;
            }
            $state = (string) $asset['media_state'];
            if (!$force && in_array($state, ['PENDING', 'PROCESSING', 'READY'], true)) {
                return false;
            }
            $queued = $this->db->createCommand(
                'INSERT INTO media.processing_jobs(asset_id, profile, profile_version, state, attempt_count,
                    max_attempts, available_at, lease_expires_at, worker_id, started_at, finished_at,
                    error_code, error_detail, progress, result)
                 VALUES(CAST(:asset AS uuid), :profile, :version, \'PENDING\', 0, :attempts, now(), NULL, NULL,
                    NULL, NULL, NULL, NULL, 0, \'{}\'::jsonb)
                 ON CONFLICT (asset_id, profile) DO UPDATE SET
                    profile_version = EXCLUDED.profile_version,
                    state = \'PENDING\',
                    attempt_count = 0,
                    max_attempts = EXCLUDED.max_attempts,
                    available_at = now(),
                    lease_expires_at = NULL,
                    worker_id = NULL,
                    started_at = NULL,
                    finished_at = NULL,
                    error_code = NULL,
                    error_detail = NULL,
                    progress = 0,
                    result = \'{}\'::jsonb,
                    updated_at = now()
                 WHERE media.processing_jobs.state IN (\'READY\', \'FAILED\', \'CANCELLED\')',
                [
                    ':asset' => $assetId,
                    ':profile' => MediaProfile::JOB_PROFILE,
                    ':version' => MediaProfile::VERSION,
                    ':attempts' => $this->config?->jobMaxAttempts ?? 3,
                ],
            )->execute();
            // A repeated request cannot reset an asset while a worker still owns the job.
            if ($queued === 0) {
                return false;
            }
            $this->db->createCommand(
                "UPDATE media.assets
                 SET media_state = 'PENDING', media_error = NULL, media_profile_version = :version, updated_at = now()
                 WHERE id = CAST(:id AS uuid)",
                [':id' => $assetId, ':version' => MediaProfile::VERSION],
            )->execute();
            return true;
        });
    }

    /** @return array<string, mixed>|null */
    public function claim(string $workerId, int $leaseSeconds): ?array
    {
        if ($workerId === '' || strlen($workerId) > 128) {
            throw new MediaError(422, 'invalid_worker_id');
        }
        $row = $this->db->createCommand(
            "WITH candidate AS (
                SELECT id FROM media.processing_jobs
                WHERE state = 'PENDING' AND available_at <= now()
                   OR state = 'RUNNING' AND lease_expires_at IS NOT NULL AND lease_expires_at < now()
                ORDER BY available_at ASC, id ASC
                LIMIT 1
                FOR UPDATE SKIP LOCKED
             )
             UPDATE media.processing_jobs job
             SET state = 'RUNNING',
                 attempt_count = job.attempt_count + 1,
                 worker_id = :worker,
                 started_at = COALESCE(job.started_at, now()),
                 lease_expires_at = now() + CAST(:lease AS integer) * interval '1 second',
                 updated_at = now()
             FROM candidate
             WHERE job.id = candidate.id
             RETURNING job.id::text, job.asset_id::text AS \"assetId\", job.profile,
                 job.profile_version AS \"profileVersion\", job.attempt_count AS \"attemptCount\",
                 job.max_attempts AS \"maxAttempts\"",
            [':worker' => $workerId, ':lease' => max(60, min(7200, $leaseSeconds))],
        )->queryOne();
        return is_array($row) ? $row : null;
    }

    public function heartbeat(string $jobId, string $workerId, int $leaseSeconds, int $progress): void
    {
        $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET lease_expires_at = now() + CAST(:lease AS integer) * interval '1 second',
                 progress = GREATEST(progress, :progress), updated_at = now()
             WHERE id = CAST(:id AS uuid) AND state = 'RUNNING' AND worker_id = :worker",
            [
                ':id' => $jobId,
                ':worker' => $workerId,
                ':lease' => max(60, min(7200, $leaseSeconds)),
                ':progress' => max(0, min(99, $progress)),
            ],
        )->execute();
    }

    public function ready(string $jobId, string $workerId, array $result): void
    {
        $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET state = 'READY', progress = 100, result = CAST(:result AS jsonb), finished_at = now(),
                 lease_expires_at = NULL, error_code = NULL, error_detail = NULL, updated_at = now()
             WHERE id = CAST(:id AS uuid) AND state = 'RUNNING' AND worker_id = :worker",
            [
                ':id' => $jobId,
                ':worker' => $workerId,
                ':result' => json_encode($result, JSON_THROW_ON_ERROR),
            ],
        )->execute();
    }

    public function retry(string $jobId, string $workerId, string $reason, string $detail, int $delaySeconds): int
    {
        return $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET state = 'PENDING', available_at = now() + CAST(:delay AS integer) * interval '1 second',
                 lease_expires_at = NULL, worker_id = NULL, error_code = :reason, error_detail = :detail,
                 progress = 0, updated_at = now()
             WHERE id = CAST(:id AS uuid) AND state = 'RUNNING' AND worker_id = :worker",
            [
                ':id' => $jobId,
                ':worker' => $workerId,
                ':delay' => max(1, min(86400, $delaySeconds)),
                ':reason' => $reason,
                ':detail' => mb_substr($detail, 0, 512),
            ],
        )->execute();
    }

    public function failed(string $jobId, string $workerId, string $reason, string $detail): int
    {
        return $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET state = 'FAILED', finished_at = now(), lease_expires_at = NULL,
                 error_code = :reason, error_detail = :detail, updated_at = now()
             WHERE id = CAST(:id AS uuid) AND state = 'RUNNING' AND worker_id = :worker",
            [
                ':id' => $jobId,
                ':worker' => $workerId,
                ':reason' => $reason,
                ':detail' => mb_substr($detail, 0, 512),
            ],
        )->execute();
    }

    public function cancel(string $jobId, string $workerId, string $reason): void
    {
        $this->db->createCommand(
            "UPDATE media.processing_jobs
             SET state = 'CANCELLED', finished_at = now(), lease_expires_at = NULL,
                 error_code = :reason, updated_at = now()
             WHERE id = CAST(:id AS uuid) AND state = 'RUNNING' AND worker_id = :worker",
            [':id' => $jobId, ':worker' => $workerId, ':reason' => mb_substr($reason, 0, 64)],
        )->execute();
    }

    /** @return array<string, mixed>|null */
    public function asset(string $assetId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id::text, organization_id::text AS "organizationId",
                    owner_person_id::text AS "ownerPersonId", owner_account_id::text AS "ownerAccountId",
                    kind, original_name AS "originalName", original_mime AS "originalMime",
                    verified_mime AS "verifiedMime", size_bytes AS "sizeBytes", sha256,
                    storage_key::text AS "storageKey", status, media_state AS "mediaState",
                    media_profile_version AS "mediaProfileVersion", deleted_at::text AS "deletedAt",
                    probe
             FROM media.assets WHERE id = CAST(:id AS uuid)',
            [':id' => $assetId],
        )->queryOne();
        if (!is_array($row)) {
            return null;
        }
        $row['sizeBytes'] = (int) $row['sizeBytes'];
        $row['mediaProfileVersion'] = (int) $row['mediaProfileVersion'];
        if (isset($row['probe']) && is_string($row['probe'])) {
            $decoded = json_decode($row['probe'], true);
            $row['probe'] = is_array($decoded) ? $decoded : [];
        }
        return $row;
    }

    public function markAssetProcessing(string $assetId, string $jobId, string $workerId): bool
    {
        $affected = $this->db->createCommand(
            "UPDATE media.assets
             SET media_state = 'PROCESSING', media_error = NULL, updated_at = now()
             WHERE id = CAST(:id AS uuid)
               AND deleted_at IS NULL
               AND status = 'READY'
               AND media_state IN ('PENDING', 'PROCESSING', 'FAILED', 'NONE')
               AND EXISTS (SELECT 1 FROM media.processing_jobs
                           WHERE id = CAST(:job AS uuid) AND asset_id = CAST(:id AS uuid)
                             AND state = 'RUNNING' AND worker_id = :worker)",
            [':id' => $assetId, ':job' => $jobId, ':worker' => $workerId],
        )->execute();
        return $affected > 0;
    }

    /** @param list<string> $variantKeys */
    public function markAssetReady(string $assetId, int $profileVersion, array $probe, array $variantKeys): void
    {
        $this->db->createCommand(
            "UPDATE media.assets
             SET media_state = 'READY', media_error = NULL, processed_at = now(),
                 media_profile_version = :version,
                 duration_seconds = COALESCE(CAST(:duration AS numeric), duration_seconds),
                 width = COALESCE(CAST(:width AS integer), width),
                 height = COALESCE(CAST(:height AS integer), height),
                 codec = COALESCE(CAST(:codec AS varchar), codec),
                 probe = CAST(:probe AS jsonb),
                 updated_at = now()
             WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL",
            [
                ':id' => $assetId,
                ':version' => $profileVersion,
                ':duration' => $probe['durationSeconds'] ?? null,
                ':width' => $probe['width'] ?? null,
                ':height' => $probe['height'] ?? null,
                ':codec' => $probe['videoCodec'] ?? $probe['audioCodec'] ?? null,
                ':probe' => json_encode(['variants' => $variantKeys] + $probe, JSON_THROW_ON_ERROR),
            ],
        )->execute();
    }

    public function markAssetRetry(string $assetId): void
    {
        $this->db->createCommand(
            "UPDATE media.assets SET media_state = 'PENDING', updated_at = now()
             WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL AND media_state = 'PROCESSING'",
            [':id' => $assetId],
        )->execute();
    }

    public function markAssetFailed(string $assetId, string $reason): void
    {
        $this->db->createCommand(
            "UPDATE media.assets SET media_state = 'FAILED', media_error = :reason, updated_at = now()
             WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL",
            [':id' => $assetId, ':reason' => mb_substr($reason, 0, 64)],
        )->execute();
    }

    /** Called under the asset lock when moving an original to the trash. */
    public function markAssetCancelled(string $assetId): void
    {
        $this->db->createCommand(
            "WITH cancelled AS (
                UPDATE media.processing_jobs j
                SET state = 'CANCELLED', error_code = 'asset_trashed', finished_at = now(),
                    lease_expires_at = NULL, updated_at = now()
                FROM media.assets a
                WHERE a.id = CAST(:id AS uuid) AND a.deleted_at IS NOT NULL
                  AND a.media_state IN ('PENDING', 'PROCESSING')
                  AND j.asset_id = a.id AND j.profile = :profile AND j.state IN ('PENDING', 'RUNNING')
                RETURNING j.asset_id
             )
             UPDATE media.assets SET media_state = 'CANCELLED', updated_at = now()
             WHERE id IN (SELECT asset_id FROM cancelled)",
            [':id' => $assetId, ':profile' => MediaProfile::JOB_PROFILE],
        )->execute();
    }

    /** @return array<string, mixed>|null */
    public function job(string $jobId): ?array
    {
        $row = $this->db->createCommand(
            'SELECT id::text, asset_id::text AS "assetId", profile, profile_version AS "profileVersion",
                    state, attempt_count AS "attemptCount", max_attempts AS "maxAttempts"
             FROM media.processing_jobs WHERE id = CAST(:id AS uuid)',
            [':id' => $jobId],
        )->queryOne();
        return is_array($row) ? $row : null;
    }

    /** Queue existing assets that have no processing job, bounded for controlled backfill. */
    public function enqueueMissing(int $limit): int
    {
        $limit = max(1, min(500, $limit));
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            "SELECT a.id::text FROM media.assets a
             WHERE a.deleted_at IS NULL AND a.status = 'READY'
               AND a.kind <> 'document'
               AND NOT EXISTS (SELECT 1 FROM media.processing_jobs j WHERE j.asset_id = a.id)
             ORDER BY a.created_at ASC LIMIT :limit",
            [':limit' => $limit],
        )->queryColumn();
        $queued = 0;
        foreach ($ids as $id) {
            if ($this->enqueue($id)) {
                ++$queued;
            }
        }
        return $queued;
    }
}
