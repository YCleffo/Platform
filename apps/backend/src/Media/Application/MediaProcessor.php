<?php

declare(strict_types=1);

namespace App\Media\Application;

use App\Media\Domain\MediaKind;
use App\Media\Domain\MediaProfile;
use App\Media\Domain\MediaProbe;
use App\Media\Infrastructure\Ffmpeg;
use App\Media\Infrastructure\Ffprobe;
use App\Media\Infrastructure\MediaRuntimeConfig;
use App\Media\Infrastructure\MediaTempDirectory;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Storage\Application\StorageFileAdapter;
use Throwable;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Materializes the canonical media profiles. Each derivative is uploaded as a
 * separate immutable S3 object and only then published in PostgreSQL.
 */
final readonly class MediaProcessor
{
    public function __construct(
        private ConnectionInterface $db,
        private StorageFileAdapter $storage,
        private MediaProcessingQueue $queue,
        private Ffprobe $ffprobe,
        private Ffmpeg $ffmpeg,
        private MediaRuntimeConfig $config,
        private ?RealtimeService $realtime = null,
        private ?NotificationsService $notifications = null,
    ) {}

    /**
     * @param array<string, mixed> $job
     */
    public function process(array $job, string $workerId, ?callable $onProgress = null): string
    {
        $jobId = (string) ($job['id'] ?? '');
        $assetId = (string) ($job['assetId'] ?? '');
        $attempt = (int) ($job['attemptCount'] ?? 0);
        $maxAttempts = (int) ($job['maxAttempts'] ?? $this->config->jobMaxAttempts);
        $profileVersion = (int) ($job['profileVersion'] ?? MediaProfile::VERSION);
        $temp = null;
        /** @var list<string> $uploadedKeys */
        $uploadedKeys = [];

        $asset = $this->queue->asset($assetId);
        if ($asset === null || ($asset['deletedAt'] ?? null) !== null) {
            $this->queue->cancel($jobId, 'asset_missing');
            return 'cancelled';
        }
        if ($asset['status'] !== 'READY' || ($asset['mediaState'] ?? '') === 'CANCELLED') {
            $this->queue->cancel($jobId, 'asset_unavailable');
            return 'cancelled';
        }
        $kind = MediaKind::tryFrom((string) $asset['kind']);
        if ($kind === null || $kind === MediaKind::Document) {
            $this->queue->cancel($jobId, 'not_media');
            return 'cancelled';
        }
        if (!$this->queue->markAssetProcessing($assetId)) {
            $current = $this->queue->asset($assetId);
            if ($current === null || ($current['deletedAt'] ?? null) !== null) {
                $this->queue->cancel($jobId, 'asset_missing');
                return 'cancelled';
            }
        }
        $this->publish($asset, 'media.processing.started', [
            'assetId' => $assetId,
            'jobId' => $jobId,
            'mediaState' => 'PROCESSING',
            'kind' => (string) $asset['kind'],
            'attempt' => $attempt,
        ]);

        try {
            $temp = MediaTempDirectory::create();
            $local = $temp->file('original.bin');
            $this->downloadOriginal($asset, $local);
            $this->queue->heartbeat($jobId, $workerId, $this->config->jobLeaseSeconds, 15);
            if ($onProgress !== null) {
                $onProgress();
            }

            $originalMime = strtolower((string) ($asset['verifiedMime'] ?? $asset['originalMime'] ?? ''));
            if ($originalMime === 'image/svg+xml') {
                $probe = MediaProbe::unavailable($originalMime);
            } else {
                $probe = $this->ffprobe->probe($local);
                $this->assertProbeWithinLimits($probe);
            }
            $this->queue->heartbeat($jobId, $workerId, $this->config->jobLeaseSeconds, 25);
            if ($onProgress !== null) {
                $onProgress();
            }

            $variantPlan = $originalMime === 'image/svg+xml'
                ? []
                : MediaProfile::variantsFor($kind, $probe, (int) $asset['sizeBytes'], $this->config, $originalMime);
            $existing = $this->existingVariants($assetId);
            $artifacts = [];
            $publishedKeys = [];
            $progress = 30;
            foreach ($variantPlan as $variantKey) {
                /** @var array<string, mixed>|null $current */
                $current = $existing[$variantKey] ?? null;
                if ($current !== null && $this->variantMatches($current, (string) $asset['sha256'], $profileVersion)) {
                    $publishedKeys[] = (string) $current['variant_key'];
                    continue;
                }
                $artifact = $this->generateVariant($kind, $variantKey, $local, $probe, $temp);
                /** @var array<string, mixed> $meta */
                $meta = is_array($artifact['meta'] ?? null) ? $artifact['meta'] : [];
                $meta['sourceSha256'] = strtolower((string) $asset['sha256']);
                $artifact['meta'] = $meta;
                $artifact['storageKey'] = $this->newKey();
                $this->uploadVariant($artifact, $temp);
                $uploadedKeys[] = (string) $artifact['storageKey'];
                $artifacts[] = $artifact;
                $publishedKeys[] = $variantKey;
                $progress = min(90, $progress + 15);
                $this->queue->heartbeat($jobId, $workerId, $this->config->jobLeaseSeconds, $progress);
                if ($onProgress !== null) {
                    $onProgress();
                }
            }

            $probeArray = $probe->toArray();
            $oldKeys = [];
            foreach ($existing as $variant) {
                /** @var array<string, mixed> $variant */
                $oldKeys[(string) $variant['variant_key']] = (string) $variant['storageKey'];
            }
            $committed = $this->db->transaction(function () use (
                $jobId,
                $workerId,
                $assetId,
                $profileVersion,
                $probeArray,
                $artifacts,
                $publishedKeys,
                $oldKeys,
            ): bool {
                $owner = $this->db->createCommand(
                    "SELECT state, worker_id FROM media.processing_jobs
                     WHERE id = CAST(:id AS uuid) FOR UPDATE",
                    [':id' => $jobId],
                )->queryOne();
                if (!is_array($owner) || $owner['state'] !== 'RUNNING' || (string) $owner['worker_id'] !== $workerId) {
                    return false;
                }
                $current = $this->db->createCommand(
                    'SELECT deleted_at, status FROM media.assets WHERE id = CAST(:id AS uuid) FOR UPDATE',
                    [':id' => $assetId],
                )->queryOne();
                if (!is_array($current) || $current['deleted_at'] !== null || $current['status'] === 'CANCELLED') {
                    return false;
                }
                foreach ($artifacts as $artifact) {
                    $this->db->createCommand(
                        'INSERT INTO media.variants(asset_id, variant_key, storage_key, mime_type, size_bytes,
                            width, height, duration_seconds, metadata, profile, profile_version, sha256, state)
                         VALUES(CAST(:asset AS uuid), :key, CAST(:storage AS uuid), :mime, :size,
                            :width, :height, :duration, CAST(:meta AS jsonb), :profile, :version, :sha, \'READY\')
                         ON CONFLICT(asset_id, variant_key) DO UPDATE SET
                            storage_key = EXCLUDED.storage_key,
                            mime_type = EXCLUDED.mime_type,
                            size_bytes = EXCLUDED.size_bytes,
                            width = EXCLUDED.width,
                            height = EXCLUDED.height,
                            duration_seconds = EXCLUDED.duration_seconds,
                            metadata = EXCLUDED.metadata,
                            profile = EXCLUDED.profile,
                            profile_version = EXCLUDED.profile_version,
                            sha256 = EXCLUDED.sha256,
                            state = \'READY\'',
                        [
                            ':asset' => $assetId,
                            ':key' => $artifact['variantKey'],
                            ':storage' => $artifact['storageKey'],
                            ':mime' => $artifact['mimeType'],
                            ':size' => $artifact['sizeBytes'],
                            ':width' => $artifact['width'],
                            ':height' => $artifact['height'],
                            ':duration' => $artifact['durationSeconds'],
                            ':meta' => json_encode($artifact['metadata'], JSON_THROW_ON_ERROR),
                            ':profile' => $artifact['profile'],
                            ':version' => $profileVersion,
                            ':sha' => $artifact['sha256'],
                        ],
                    )->execute();
                    $old = $oldKeys[(string) $artifact['variantKey']] ?? null;
                    if (is_string($old) && $old !== '' && $old !== $artifact['storageKey']) {
                        $this->queueObjectCleanup($old);
                    }
                }
                foreach ($oldKeys as $oldKey => $oldStorageKey) {
                    if (in_array($oldKey, $publishedKeys, true)) {
                        continue;
                    }
                    $this->db->createCommand(
                        'DELETE FROM media.variants WHERE asset_id = CAST(:asset AS uuid) AND variant_key = :key',
                        [':asset' => $assetId, ':key' => $oldKey],
                    )->execute();
                    if ($oldStorageKey !== '') {
                        $this->queueObjectCleanup($oldStorageKey);
                    }
                }
                $this->queue->markAssetReady($assetId, $profileVersion, $probeArray, $publishedKeys);
                $this->queue->ready($jobId, $workerId, [
                    'assetId' => $assetId,
                    'profileVersion' => $profileVersion,
                    'variants' => $publishedKeys,
                ]);
                return true;
            });

            if (!$committed) {
                foreach ($uploadedKeys as $key) {
                    $this->discardKey($key);
                }
                $this->queue->cancel($jobId, 'stale_job');
                return 'cancelled';
            }

            $this->publish($asset, 'media.processing.completed', [
                'assetId' => $assetId,
                'jobId' => $jobId,
                'mediaState' => 'READY',
                'kind' => (string) $asset['kind'],
                'variants' => $publishedKeys,
            ]);
            $this->notify($asset, 'media_processing_completed', 'Media processing completed', $profileVersion);
            return 'ready';
        } catch (MediaProcessingError $error) {
            foreach ($uploadedKeys as $key) {
                $this->discardKey($key);
            }
            return $this->handleFailure($jobId, $assetId, $workerId, $attempt, $maxAttempts, $error, $asset);
        } catch (Throwable $error) {
            foreach ($uploadedKeys as $key) {
                $this->discardKey($key);
            }
            $wrapped = MediaProcessingError::transient('processing_failed', $error->getMessage());
            return $this->handleFailure($jobId, $assetId, $workerId, $attempt, $maxAttempts, $wrapped, $asset);
        } finally {
            $temp?->cleanup();
        }
    }

    /** @param array<string, mixed> $asset */
    private function downloadOriginal(array $asset, string $path): void
    {
        $stream = $this->storage->open((string) $asset['storageKey']);
        $handle = fopen($path, 'wb');
        if ($handle === false) {
            fclose($stream);
            throw MediaProcessingError::transient('temporary_storage_unavailable');
        }
        $expected = (int) $asset['sizeBytes'];
        $hash = hash_init('sha256');
        $bytes = 0;
        try {
            while (!feof($stream)) {
                $chunk = fread($stream, 65536);
                if ($chunk === false || ($chunk === '' && !feof($stream))) {
                    throw MediaProcessingError::transient('storage_read_failed');
                }
                $bytes += strlen($chunk);
                if ($bytes > $expected || $bytes > $this->config->maxInputBytes) {
                    throw MediaProcessingError::permanent('source_size_exceeded');
                }
                hash_update($hash, $chunk);
                if (fwrite($handle, $chunk) !== strlen($chunk)) {
                    throw MediaProcessingError::transient('temporary_storage_unavailable');
                }
            }
        } finally {
            fclose($stream);
            fclose($handle);
        }
        if ($bytes !== $expected) {
            throw MediaProcessingError::permanent('source_size_mismatch');
        }
        if (!hash_equals(strtolower((string) $asset['sha256']), hash_final($hash))) {
            throw MediaProcessingError::permanent('source_checksum_mismatch');
        }
    }

    private function assertProbeWithinLimits(MediaProbe $probe): void
    {
        $duration = $probe->durationSeconds;
        if ($duration !== null && $duration > $this->config->maxDurationSeconds) {
            throw MediaProcessingError::permanent('duration_exceeded');
        }
        $pixels = ($probe->width ?? 0) * ($probe->height ?? 0);
        if ($pixels > $this->config->maxPixels) {
            throw MediaProcessingError::permanent('pixel_limit_exceeded');
        }
        if (count($probe->streams) > 64) {
            throw MediaProcessingError::permanent('stream_limit_exceeded');
        }
    }

    private function existingVariants(string $assetId): array
    {
        $rows = $this->db->createCommand(
            'SELECT variant_key, storage_key::text AS "storageKey", profile_version AS "profileVersion",
                    metadata, state
             FROM media.variants WHERE asset_id = CAST(:id AS uuid)',
            [':id' => $assetId],
        )->queryAll();
        $result = [];
        foreach ($rows as $row) {
            $raw = $row['metadata'] ?? null;
            $metadata = is_string($raw) ? json_decode($raw, true) : (is_array($raw) ? $raw : []);
            $row['metadata'] = is_array($metadata) ? $metadata : [];
            $row['profileVersion'] = (int) $row['profileVersion'];
            $result[(string) $row['variant_key']] = $row;
        }
        return $result;
    }

    /** @param array<string, mixed>|null $variant */
    private function variantMatches(?array $variant, string $sourceSha256, int $profileVersion): bool
    {
        if ($variant === null || $variant['state'] !== 'READY'
            || $variant['profileVersion'] !== $profileVersion) {
            return false;
        }
        $source = $variant['metadata']['sourceSha256'] ?? null;
        if (!is_string($source) || !hash_equals(strtolower($sourceSha256), strtolower($source))) {
            return false;
        }
        try {
            return $this->storage->exists((string) $variant['storageKey']);
        } catch (Throwable) {
            return false;
        }
    }

    /** @return array<string, mixed> */
    private function generateVariant(
        MediaKind $kind,
        string $variantKey,
        string $input,
        MediaProbe $probe,
        MediaTempDirectory $temp,
    ): array {
        $width = null;
        $height = null;
        $duration = null;
        $metadata = ['sourceSha256' => '', 'generator' => 'ffmpeg'];
        if ($variantKey === MediaProfile::THUMBNAIL) {
            $video = in_array($kind, [MediaKind::Video, MediaKind::VideoNote], true);
            $file = $temp->file($video ? 'thumbnail.jpg' : 'thumbnail.webp');
            $this->ffmpeg->thumbnail($input, $file, $probe, $video);
            $mime = $video ? MediaProfile::POSTER_MIME : MediaProfile::THUMBNAIL_MIME;
            $size = $this->imageDimensions($file);
            $width = $size[0];
            $height = $size[1];
        } elseif ($variantKey === MediaProfile::PREVIEW) {
            $file = $temp->file('preview.webp');
            $this->ffmpeg->preview($input, $file);
            $mime = MediaProfile::THUMBNAIL_MIME;
            $size = $this->imageDimensions($file);
            $width = $size[0];
            $height = $size[1];
        } elseif ($variantKey === MediaProfile::PLAYBACK) {
            if (in_array($kind, [MediaKind::Video, MediaKind::VideoNote], true)) {
                $file = $temp->file('playback.mp4');
                $this->ffmpeg->playbackVideo($input, $file, $probe);
                $mime = MediaProfile::PLAYBACK_VIDEO_MIME;
            } else {
                $file = $temp->file('playback.m4a');
                $this->ffmpeg->playbackAudio($input, $file, $probe);
                $mime = MediaProfile::PLAYBACK_AUDIO_MIME;
            }
            $derivative = $this->ffprobe->probe($file);
            $width = $derivative->width;
            $height = $derivative->height;
            $duration = $derivative->durationSeconds;
            $metadata['codec'] = $derivative->videoCodec ?? $derivative->audioCodec;
        } elseif ($variantKey === MediaProfile::WAVEFORM) {
            $raw = $temp->file('waveform.pcm');
            $waveform = $this->ffmpeg->waveform($input, $raw, $probe);
            $file = $temp->file('waveform.json');
            $json = json_encode($waveform, JSON_THROW_ON_ERROR);
            if (file_put_contents($file, $json, LOCK_EX) !== strlen($json)) {
                throw MediaProcessingError::transient('temporary_storage_unavailable');
            }
            $mime = MediaProfile::WAVEFORM_MIME;
            $duration = $waveform['durationSeconds'];
            $metadata['peaks'] = count($waveform['peaks']);
            $metadata['truncated'] = $waveform['truncated'];
        } else {
            throw MediaProcessingError::permanent('unknown_media_profile');
        }
        $sizeBytes = filesize($file);
        if ($sizeBytes === false || $sizeBytes <= 0) {
            throw MediaProcessingError::permanent('variant_empty');
        }
        if ($sizeBytes > $this->config->maxOutputBytes) {
            throw MediaProcessingError::permanent('variant_size_exceeded');
        }
        $sha256 = hash_file('sha256', $file);
        if (!is_string($sha256)) {
            throw MediaProcessingError::transient('variant_read_failed');
        }
        return [
            'variantKey' => $variantKey,
            'path' => $file,
            'mimeType' => $mime,
            'sizeBytes' => $sizeBytes,
            'width' => $width,
            'height' => $height,
            'durationSeconds' => $duration,
            'sha256' => $sha256,
            'profile' => $variantKey,
            'meta' => $metadata,
            'metadata' => [],
        ];
    }

    /** @param array<string, mixed> $artifact */
    private function uploadVariant(array &$artifact, MediaTempDirectory $temp): void
    {
        $handle = fopen((string) $artifact['path'], 'rb');
        if ($handle === false) {
            throw MediaProcessingError::transient('variant_read_failed');
        }
        try {
            $this->storage->write((string) $artifact['storageKey'], $handle);
        } finally {
            fclose($handle);
        }
        if (!$this->storage->exists((string) $artifact['storageKey'])) {
            throw MediaProcessingError::transient('variant_storage_missing');
        }
        /** @var array<string, mixed> $metadata */
        $metadata = is_array($artifact['meta'] ?? null) ? $artifact['meta'] : [];
        $metadata['sha256'] = $artifact['sha256'];
        $metadata['sourceProfile'] = $artifact['profile'];
        $artifact['metadata'] = $metadata;
        unset($artifact['meta']);
    }

    /** @return array{int|null, int|null} */
    private function imageDimensions(string $path): array
    {
        $size = @getimagesize($path);
        if (!is_array($size)) {
            $probe = $this->ffprobe->probe($path);
            return [$probe->width, $probe->height];
        }
        return [$size[0], $size[1]];
    }

    private function newKey(): string
    {
        $bytes = random_bytes(16);
        $bytes[6] = chr((ord($bytes[6]) & 0x0f) | 0x40);
        $bytes[8] = chr((ord($bytes[8]) & 0x3f) | 0x80);
        return vsprintf('%s%s-%s-%s-%s-%s%s%s', str_split(bin2hex($bytes), 4));
    }

    private function queueObjectCleanup(string $storageKey): void
    {
        if (preg_match('/\A[0-9a-f-]{36}\z/i', $storageKey) !== 1) {
            return;
        }
        $this->db->createCommand(
            "INSERT INTO storage.object_cleanup(object_key, not_before)
             VALUES(:key, now() + interval '1 hour')
             ON CONFLICT(object_key) DO UPDATE SET completed_at = NULL, not_before = EXCLUDED.not_before,
                 last_error = NULL",
            [':key' => 'objects/' . strtolower($storageKey)],
        )->execute();
    }

    private function discardKey(string $storageKey): void
    {
        try {
            $this->storage->delete($storageKey);
        } catch (Throwable) {
            try {
                $this->queueObjectCleanup($storageKey);
            } catch (Throwable) {
                // Reconciliation remains the final safety net.
            }
        }
    }

    /** @param array<string, mixed> $asset */
    private function handleFailure(
        string $jobId,
        string $assetId,
        string $workerId,
        int $attempt,
        int $maxAttempts,
        MediaProcessingError $error,
        array $asset,
    ): string {
        $detail = mb_substr($error->getMessage(), 0, 512);
        $reason = self::sanitizeReason($error->reasonCode);
        if ($error->permanent || $attempt >= $maxAttempts) {
            if ($this->queue->failed($jobId, $workerId, $reason, $detail) === 0) {
                return 'cancelled';
            }
            $this->queue->markAssetFailed($assetId, $reason);
            $this->publish($asset, 'media.processing.failed', [
                'assetId' => $assetId,
                'jobId' => $jobId,
                'mediaState' => 'FAILED',
                'kind' => (string) $asset['kind'],
                'errorCode' => $reason,
            ]);
            $this->notify($asset, 'media_processing_failed', 'Media processing failed', (int) ($asset['mediaProfileVersion'] ?? MediaProfile::VERSION));
            return 'failed';
        }
        $delay = (int) min(86400, 30 * (2 ** max(0, $attempt - 1)));
        if ($this->queue->retry($jobId, $workerId, $reason, $detail, $delay) === 0) {
            return 'cancelled';
        }
        $this->queue->markAssetRetry($assetId);
        return 'retry';
    }

    private static function sanitizeReason(string $reason): string
    {
        $clean = strtolower(preg_replace('/[^a-z0-9_]+/i', '_', $reason) ?? 'processing_failed');
        $clean = trim($clean, '_');
        return $clean === '' ? 'processing_failed' : mb_substr($clean, 0, 64);
    }

    /** @param array<string, mixed> $asset */
    private function notify(array $asset, string $kind, string $title, int $profileVersion): void
    {
        if ($this->notifications === null) {
            return;
        }
        try {
            $personId = (string) ($asset['ownerPersonId'] ?? '');
            $organizationId = (string) ($asset['organizationId'] ?? '');
            if ($personId === '' || $organizationId === '') {
                return;
            }
            $this->notifications->notify(
                organizationId: $organizationId,
                personId: $personId,
                category: 'media',
                kind: $kind,
                title: $title,
                resourceType: 'media.asset',
                resourceId: (string) ($asset['id'] ?? ''),
                resourcePath: '/drive',
                eventKey: 'media:' . $kind . ':' . (string) ($asset['id'] ?? '') . ':' . $profileVersion,
                priority: $kind === 'media_processing_failed' ? 'high' : 'normal',
                accountId: (string) ($asset['ownerAccountId'] ?? '') ?: null,
                groupKey: 'media:' . (string) ($asset['id'] ?? ''),
            );
        } catch (Throwable) {
            // Media processing remains authoritative even if notification persistence fails.
        }
    }

    /** @param array<string, mixed> $asset
     *  @param array<string, mixed> $payload
     */
    private function publish(array $asset, string $eventType, array $payload): void
    {
        if ($this->realtime === null) {
            return;
        }
        try {
            $personId = (string) ($asset['ownerPersonId'] ?? '');
            if ($personId === '') {
                return;
            }
            $organizationId = (string) ($asset['organizationId'] ?? '');
            $this->realtime->publish(
                organizationId: $organizationId,
                channel: 'user:' . $personId,
                eventType: $eventType,
                payload: $payload,
                actorAccountId: (string) ($asset['ownerAccountId'] ?? '') ?: null,
                actorPersonId: $personId,
                targetPersonIds: [$personId],
                aggregateType: 'media.asset',
                aggregateId: (string) $asset['id'],
            );
            if ($organizationId !== '') {
                $this->realtime->publish(
                    organizationId: $organizationId,
                    channel: 'org:' . $organizationId,
                    eventType: $eventType,
                    payload: $payload,
                    actorAccountId: (string) ($asset['ownerAccountId'] ?? '') ?: null,
                    actorPersonId: $personId,
                    targetPersonIds: null,
                    aggregateType: 'media.asset',
                    aggregateId: (string) $asset['id'],
                );
            }
        } catch (Throwable) {
            // Processing remains authoritative even if the realtime outbox is unavailable.
        }
    }
}
