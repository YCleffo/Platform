<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaError;

/** Server-side limits for untrusted media processing. Values are never request-controlled. */
final readonly class MediaRuntimeConfig
{
    public string $ffmpegBinary;
    public string $ffprobeBinary;
    public int $probeTimeoutSeconds;
    public int $ffmpegTimeoutSeconds;
    public int $maxInputBytes;
    public int $maxOutputBytes;
    public int $maxDurationSeconds;
    public int $maxPixels;
    public int $maxWaveformSeconds;
    public int $waveformPeaks;
    public int $thumbnailMaxDimension;
    public int $previewMaxDimension;
    public int $playbackMaxWidth;
    public int $playbackMaxHeight;
    public int $jobLeaseSeconds;
    public int $jobMaxAttempts;
    public int $workerPollSeconds;
    public int $workerLimit;

    public function __construct()
    {
        $this->ffmpegBinary = $this->text('MEDIA_FFMPEG_BINARY', 'ffmpeg');
        $this->ffprobeBinary = $this->text('MEDIA_FFPROBE_BINARY', 'ffprobe');
        $this->probeTimeoutSeconds = $this->integer('MEDIA_PROBE_TIMEOUT_SECONDS', 30, 5, 120);
        $this->ffmpegTimeoutSeconds = $this->integer('MEDIA_FFMPEG_TIMEOUT_SECONDS', 900, 30, 7200);
        $this->maxInputBytes = $this->integer('MEDIA_MAX_INPUT_BYTES', 2147483648, 1, 5497558138880);
        $this->maxOutputBytes = $this->integer('MEDIA_MAX_OUTPUT_BYTES', 2147483648, 1, 5497558138880);
        $this->maxDurationSeconds = $this->integer('MEDIA_MAX_DURATION_SECONDS', 14400, 1, 604800);
        $this->maxPixels = $this->integer('MEDIA_MAX_PIXELS', 100000000, 1000000, 2000000000);
        $this->maxWaveformSeconds = $this->integer('MEDIA_MAX_WAVEFORM_SECONDS', 3600, 10, 86400);
        $this->waveformPeaks = $this->integer('MEDIA_WAVEFORM_PEAKS', 160, 32, 1000);
        $this->thumbnailMaxDimension = $this->integer('MEDIA_THUMBNAIL_MAX_DIMENSION', 480, 64, 2048);
        $this->previewMaxDimension = $this->integer('MEDIA_PREVIEW_MAX_DIMENSION', 1600, 256, 8192);
        $this->playbackMaxWidth = $this->integer('MEDIA_PLAYBACK_MAX_WIDTH', 1920, 320, 7680);
        $this->playbackMaxHeight = $this->integer('MEDIA_PLAYBACK_MAX_HEIGHT', 1080, 240, 4320);
        $this->jobLeaseSeconds = $this->integer('MEDIA_JOB_LEASE_SECONDS', 900, 60, 7200);
        $this->jobMaxAttempts = $this->integer('MEDIA_JOB_MAX_ATTEMPTS', 3, 1, 10);
        $this->workerPollSeconds = $this->integer('MEDIA_WORKER_POLL_SECONDS', 2, 1, 60);
        $this->workerLimit = $this->integer('MEDIA_WORKER_BATCH_LIMIT', 10, 1, 100);
    }

    private function text(string $name, string $default): string
    {
        $value = getenv($name);
        $value = is_string($value) && $value !== '' ? $value : $default;
        if (trim($value) === '' || preg_match('/[\x00-\x1f\x7f]/', $value) === 1) {
            throw new MediaError(503, 'media_runtime_configuration_invalid');
        }
        return $value;
    }

    private function integer(string $name, int $default, int $minimum, int $maximum): int
    {
        $value = $this->text($name, (string) $default);
        if (!ctype_digit($value) || (int) $value < $minimum || (int) $value > $maximum) {
            throw new MediaError(503, 'media_runtime_configuration_invalid');
        }
        return (int) $value;
    }
}
