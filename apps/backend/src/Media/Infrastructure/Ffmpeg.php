<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingError;
use App\Media\Domain\MediaProbe;

/**
 * Builds every FFmpeg argument array on the server. User input never selects
 * codecs, filters, protocols or paths.
 */
final readonly class Ffmpeg
{
    public function __construct(
        private ProcessRunner $processes,
        private MediaRuntimeConfig $config,
    ) {}

    public function version(): string
    {
        $result = $this->processes->run(
            [$this->config->ffmpegBinary, '-version'],
            null,
            10,
            65536,
        );
        if (!$result->successful()) {
            throw MediaProcessingError::transient('ffmpeg_unavailable');
        }
        return trim(strtok($result->stdout, "\n") ?: 'ffmpeg');
    }

    /** @return list<string> */
    public function encoders(): array
    {
        $result = $this->processes->run(
            [$this->config->ffmpegBinary, '-hide_banner', '-encoders'],
            null,
            15,
            1048576,
        );
        if (!$result->successful()) {
            throw MediaProcessingError::transient('ffmpeg_unavailable');
        }
        $encoders = [];
        foreach (preg_split('/\R/', $result->stdout) ?: [] as $line) {
            if (preg_match('/^\s*[VAS][A-Z.]{5}\s+(\S+)/', $line, $match) === 1) {
                $encoders[] = strtolower($match[1]);
            }
        }
        return array_values(array_unique($encoders));
    }

    public function thumbnail(string $input, string $output, MediaProbe $probe, bool $video = false): void
    {
        $args = $this->base();
        if ($video) {
            $seek = min(30.0, max(0.0, ($probe->durationSeconds ?? 0.0) * 0.1));
            $args = [
                ...$args,
                '-ss', sprintf('%.3f', $seek),
                '-i', $input,
                '-map', '0:v:0',
                '-frames:v', '1',
                '-vf', $this->scaleFilter($this->config->thumbnailMaxDimension, $this->config->thumbnailMaxDimension),
                '-q:v', '3',
                '-an', '-sn', '-dn',
                '-map_metadata', '-1',
                $output,
            ];
            $this->execute($args, $this->durationTimeout($probe->durationSeconds, 2.0, 60), 'thumbnail_failed');
            return;
        }
        $args = [
            ...$args,
            '-i', $input,
            '-map', '0:v:0',
            '-frames:v', '1',
            '-vf', $this->webpScaleFilter($this->config->thumbnailMaxDimension, $probe),
            '-c:v', 'libwebp',
            '-quality', '80',
            '-an', '-sn', '-dn',
            '-map_metadata', '-1',
            $output,
        ];
        $this->execute($args, $this->config->probeTimeoutSeconds + 120, 'thumbnail_failed');
    }

    public function preview(string $input, string $output): void
    {
        $this->execute([
            ...$this->base(),
            '-i', $input,
            '-map', '0:v:0',
            '-frames:v', '1',
            '-vf', $this->scaleFilter($this->config->previewMaxDimension, $this->config->previewMaxDimension),
            '-c:v', 'libwebp',
            '-quality', '82',
            '-an', '-sn', '-dn',
            '-map_metadata', '-1',
            $output,
        ], $this->config->probeTimeoutSeconds + 120, 'preview_failed');
    }

    public function playbackVideo(string $input, string $output, MediaProbe $probe): void
    {
        $timeout = $this->durationTimeout($probe->durationSeconds, 4.0, 180);
        $args = [
            ...$this->base(),
            '-i', $input,
            '-map', '0:v:0',
        ];
        if ($probe->hasAudio) {
            $args = [...$args, '-map', '0:a:0?'];
        }
        $args = [
            ...$args,
            '-vf', $this->scaleFilter($this->config->playbackMaxWidth, $this->config->playbackMaxHeight),
            '-c:v', 'libx264',
            '-preset', 'veryfast',
            '-crf', '23',
            '-pix_fmt', 'yuv420p',
            '-profile:v', 'high',
            '-level', '4.1',
            '-max_muxing_queue_size', '1024',
            '-movflags', '+faststart',
        ];
        if ($probe->hasAudio) {
            $args = [...$args, '-c:a', 'aac', '-b:a', '128k', '-ac', '2', '-ar', '48000'];
        } else {
            $args = [...$args, '-an'];
        }
        $args = [...$args, '-sn', '-dn', '-map_metadata', '-1', '-map_chapters', '-1', $output];
        $this->execute($args, $timeout, 'playback_transcode_failed');
    }

    public function playbackAudio(string $input, string $output, MediaProbe $probe): void
    {
        $timeout = $this->durationTimeout($probe->durationSeconds, 4.0, 120);
        $args = [
            ...$this->base(),
            '-i', $input,
            '-map', '0:a:0',
            '-vn', '-sn', '-dn',
            '-c:a', 'aac',
            '-b:a', '128k',
            '-ac', '2',
            '-ar', '48000',
            '-movflags', '+faststart',
            '-map_metadata', '-1',
            $output,
        ];
        $this->execute($args, $timeout, 'audio_transcode_failed');
    }

    /**
     * Decodes the real audio signal to mono PCM and derives peaks in PHP.
     *
     * @return array{peaks: list<float>, durationSeconds: float, truncated: bool}
     */
    public function waveform(string $input, string $output, MediaProbe $probe): array
    {
        $duration = $probe->durationSeconds ?? 0.0;
        $take = $duration > 0 ? min($duration, (float) $this->config->maxWaveformSeconds) : (float) $this->config->maxWaveformSeconds;
        $timeout = $this->durationTimeout($take, 3.0, 60);
        $this->execute([
            ...$this->base(),
            '-i', $input,
            '-map', '0:a:0',
            '-vn', '-sn', '-dn',
            '-ac', '1',
            '-ar', '8000',
            '-f', 's16le',
            '-acodec', 'pcm_s16le',
            '-t', sprintf('%.3f', $take),
            '-map_metadata', '-1',
            $output,
        ], $timeout, 'waveform_failed');

        $bytes = filesize($output);
        if ($bytes === false || $bytes < 2) {
            throw MediaProcessingError::permanent('waveform_empty');
        }
        $handle = fopen($output, 'rb');
        if ($handle === false) {
            throw MediaProcessingError::transient('waveform_read_failed');
        }
        $sampleCount = intdiv($bytes, 2);
        $peaks = array_fill(0, $this->config->waveformPeaks, 0.0);
        $bucketSize = max(1, (int) ceil($sampleCount / $this->config->waveformPeaks));
        $max = 33000.0;
        try {
            $pending = '';
            $index = 0;
            while (!feof($handle)) {
                $chunk = fread($handle, 65536);
                if ($chunk === false || ($chunk === '' && !feof($handle))) {
                    throw MediaProcessingError::transient('waveform_read_failed');
                }
                $chunk = $pending . $chunk;
                $even = strlen($chunk) - (strlen($chunk) % 2);
                for ($offset = 0; $offset < $even; $offset += 2, ++$index) {
                    $value = (int) (unpack('v', substr($chunk, $offset, 2))[1] ?? 0);
                    $signed = $value >= 32768 ? $value - 65536 : $value;
                    $slot = intdiv($index, $bucketSize);
                    if ($slot >= $this->config->waveformPeaks) {
                        break;
                    }
                    $peaks[$slot] = max($peaks[$slot], min(1.0, abs((float) $signed) / $max));
                }
                $pending = $even === strlen($chunk) ? '' : substr($chunk, $even);
                if ($index >= $sampleCount) {
                    break;
                }
            }
        } finally {
            fclose($handle);
        }
        return [
            'peaks' => array_map(static fn(float $peak): float => round($peak, 4), $peaks),
            'durationSeconds' => round($take, 3),
            'truncated' => $duration > $take,
        ];
    }

    /** @param list<string> $args */
    private function execute(array $args, int $timeoutSeconds, string $reason): void
    {
        $result = $this->processes->run($args, null, $timeoutSeconds, 1048576);
        if ($result->timedOut) {
            throw MediaProcessingError::transient('ffmpeg_timeout');
        }
        if (!$result->successful()) {
            throw MediaProcessingError::transient($reason, $result->lastErrorLine());
        }
    }

    private function webpScaleFilter(int $limit, MediaProbe $probe): string
    {
        $width = $probe->width ?? 0;
        $height = $probe->height ?? 0;
        if ($width > 0 && $height > 0) {
            $scale = min(1, $limit / max($width, $height));
            // The regular even-dimension filter rounds a one-pixel side down to zero.
            if (round(min($width, $height) * $scale) < 2) {
                return sprintf('scale=%d:%d', max(1, round($width * $scale)), max(1, round($height * $scale)));
            }
        }
        return $this->scaleFilter($limit, $limit);
    }

    private function scaleFilter(int $maxWidth, int $maxHeight): string
    {
        return sprintf(
            "scale='min(%d,iw)':'min(%d,ih)':force_original_aspect_ratio=decrease:force_divisible_by=2",
            $maxWidth,
            $maxHeight,
        );
    }

    private function durationTimeout(?float $duration, float $multiplier, int $minimum): int
    {
        if ($duration === null || $duration <= 0) {
            return min($this->config->ffmpegTimeoutSeconds, max($minimum, 120));
        }
        $computed = (int) ceil($duration * $multiplier) + 60;
        return min($this->config->ffmpegTimeoutSeconds, max($minimum, $computed));
    }

    /** @return list<string> */
    private function base(): array
    {
        return [
            $this->config->ffmpegBinary,
            '-nostdin',
            '-hide_banner',
            '-loglevel', 'error',
            '-y',
            '-protocol_whitelist', 'file',
        ];
    }
}
