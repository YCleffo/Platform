<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingError;
use App\Media\Domain\MediaProbe;
use JsonException;

/** Structured, bounded FFprobe invocation for untrusted local files. */
final readonly class Ffprobe
{
    public function __construct(
        private ProcessRunner $processes,
        private MediaRuntimeConfig $config,
    ) {}

    public function version(): string
    {
        $result = $this->processes->run(
            [$this->config->ffprobeBinary, '-version'],
            null,
            10,
            65536,
        );
        if (!$result->successful()) {
            throw MediaProcessingError::transient('ffprobe_unavailable');
        }
        return trim(strtok($result->stdout, "\n") ?: 'ffprobe');
    }

    public function probe(string $path): MediaProbe
    {
        if (!is_file($path) || !is_readable($path)) {
            throw MediaProcessingError::permanent('input_unavailable');
        }
        $result = $this->processes->run(
            [
                $this->config->ffprobeBinary,
                '-v', 'error',
                '-print_format', 'json',
                '-show_format',
                '-show_streams',
                '-protocol_whitelist', 'file',
                '-i', $path,
            ],
            dirname($path),
            $this->config->probeTimeoutSeconds,
            4194304,
        );
        if ($result->timedOut) {
            throw MediaProcessingError::transient('probe_timeout');
        }
        if (!$result->successful()) {
            $detail = $result->lastErrorLine();
            if (stripos($detail, 'invalid data') !== false || stripos($detail, 'moov atom not found') !== false) {
                throw MediaProcessingError::permanent('invalid_media', $detail);
            }
            throw MediaProcessingError::permanent('probe_failed', $detail);
        }
        try {
            $payload = json_decode($result->stdout, true, 64, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            throw MediaProcessingError::permanent('probe_invalid_output');
        }
        if (!is_array($payload) || !isset($payload['format']) || !is_array($payload['format'])) {
            throw MediaProcessingError::permanent('probe_invalid_output');
        }
        /** @var array<string, mixed> $payload */
        return self::normalize($payload);
    }

    /** @param array<string, mixed> $payload */
    private static function normalize(array $payload): MediaProbe
    {
        /** @var array<string, mixed> $format */
        $format = is_array($payload['format'] ?? null) ? $payload['format'] : [];
        /** @var array<array-key, mixed> $streams */
        $streams = is_array($payload['streams'] ?? null) ? $payload['streams'] : [];
        /** @var array<string, mixed>|null $video */
        $video = null;
        /** @var array<string, mixed>|null $audio */
        $audio = null;
        $subtitles = [];
        $sanitized = [];
        foreach ($streams as $stream) {
            if (!is_array($stream)) {
                continue;
            }
            $type = is_string($stream['codec_type'] ?? null) ? $stream['codec_type'] : '';
            if ($type === 'video' && $video === null) {
                $video = $stream;
            } elseif ($type === 'audio' && $audio === null) {
                $audio = $stream;
            } elseif ($type === 'subtitle') {
                /** @var array<array-key, mixed> $tags */
                $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
                $subtitles[] = [
                    'index' => self::int($stream['index'] ?? null) ?? count($subtitles),
                    'codec' => self::stringValue($stream['codec_name'] ?? null),
                    'language' => self::stringOrNull($tags['language'] ?? null),
                    'title' => self::stringOrNull($tags['title'] ?? null),
                ];
            }
            $sanitized[] = self::streamSummary($stream);
        }
        $rotation = 0;
        if (is_array($video)) {
            $rotation = self::rotation($video);
        }
        $duration = self::float($format['duration'] ?? null);
        if ($duration === null && is_array($video)) {
            $duration = self::float($video['duration'] ?? null);
        }
        $videoCodec = is_array($video) ? self::stringOrNull($video['codec_name'] ?? null) : null;
        $audioCodec = is_array($audio) ? self::stringOrNull($audio['codec_name'] ?? null) : null;
        return new MediaProbe(
            formatName: self::stringValue($format['format_name'] ?? null),
            durationSeconds: $duration,
            bitRate: self::int($format['bit_rate'] ?? null),
            videoCodec: $videoCodec,
            audioCodec: $audioCodec,
            pixelFormat: is_array($video) ? self::stringOrNull($video['pix_fmt'] ?? null) : null,
            width: is_array($video) ? self::int($video['width'] ?? null) : null,
            height: is_array($video) ? self::int($video['height'] ?? null) : null,
            frameRate: is_array($video) ? self::rate($video['avg_frame_rate'] ?? $video['r_frame_rate'] ?? null) : null,
            sampleRate: is_array($audio) ? self::int($audio['sample_rate'] ?? null) : null,
            channels: is_array($audio) ? self::int($audio['channels'] ?? null) : null,
            rotation: $rotation,
            hasVideo: $video !== null,
            hasAudio: $audio !== null,
            subtitles: $subtitles,
            streams: $sanitized,
            raw: [
                'format' => [
                    'format_name' => $format['format_name'] ?? null,
                    'duration' => $format['duration'] ?? null,
                    'bit_rate' => $format['bit_rate'] ?? null,
                ],
                'streams' => $sanitized,
            ],
        );
    }

    /** @param array<array-key, mixed> $stream
     *  @return array<string, mixed>
     */
    private static function streamSummary(array $stream): array
    {
        return array_filter([
            'index' => is_int($stream['index'] ?? null) ? $stream['index'] : null,
            'type' => is_string($stream['codec_type'] ?? null) ? $stream['codec_type'] : null,
            'codec' => is_string($stream['codec_name'] ?? null) ? $stream['codec_name'] : null,
            'profile' => is_string($stream['profile'] ?? null) ? $stream['profile'] : null,
            'width' => self::int($stream['width'] ?? null),
            'height' => self::int($stream['height'] ?? null),
            'pixFmt' => is_string($stream['pix_fmt'] ?? null) ? $stream['pix_fmt'] : null,
            'sampleRate' => self::int($stream['sample_rate'] ?? null),
            'channels' => self::int($stream['channels'] ?? null),
            'bitRate' => self::int($stream['bit_rate'] ?? null),
            'durationSeconds' => self::float($stream['duration'] ?? null),
            'frameRate' => self::rate($stream['avg_frame_rate'] ?? $stream['r_frame_rate'] ?? null),
        ], static fn(mixed $value): bool => $value !== null);
    }

    /** @param array<array-key, mixed> $stream */
    private static function rotation(array $stream): int
    {
        /** @var array<array-key, mixed> $tags */
        $tags = is_array($stream['tags'] ?? null) ? $stream['tags'] : [];
        $raw = $tags['rotate'] ?? null;
        if (is_string($raw) && preg_match('/\A-?\d{1,4}\z/', $raw) === 1) {
            return ((int) $raw % 360 + 360) % 360;
        }
        $sideData = $stream['side_data_list'] ?? null;
        if (is_array($sideData)) {
            foreach ($sideData as $entry) {
                if (is_array($entry) && isset($entry['rotation']) && is_numeric($entry['rotation'])) {
                    return ((int) $entry['rotation'] % 360 + 360) % 360;
                }
            }
        }
        return 0;
    }

    private static function stringValue(mixed $value, string $default = ''): string
    {
        return is_string($value) ? $value : $default;
    }

    private static function stringOrNull(mixed $value): ?string
    {
        return is_string($value) ? $value : null;
    }

    private static function int(mixed $value): ?int
    {
        return is_int($value) || (is_string($value) && ctype_digit($value)) ? (int) $value : null;
    }

    private static function float(mixed $value): ?float
    {
        if (is_int($value) || is_float($value)) {
            return (float) $value;
        }
        return is_string($value) && is_numeric($value) ? (float) $value : null;
    }

    private static function rate(mixed $value): ?float
    {
        if (!is_string($value) || $value === '') {
            return null;
        }
        if (str_contains($value, '/')) {
            $parts = explode('/', $value, 2);
            if (count($parts) !== 2) {
                return null;
            }
            $numerator = (int) $parts[0];
            $denominator = (int) $parts[1];
            return $denominator > 0 ? $numerator / $denominator : null;
        }
        return is_numeric($value) ? (float) $value : null;
    }
}
