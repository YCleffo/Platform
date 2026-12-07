<?php

declare(strict_types=1);

namespace App\Media\Domain;

/** Normalized FFprobe facts used for variant planning and metadata. */
final readonly class MediaProbe
{
    /**
     * @param list<array<string, mixed>> $streams
     * @param list<array{index:int,codec:string,language:?string,title:?string}> $subtitles
     * @param array<string, mixed> $raw
     */
    public function __construct(
        public string $formatName,
        public ?float $durationSeconds,
        public ?int $bitRate,
        public ?string $videoCodec,
        public ?string $audioCodec,
        public ?string $pixelFormat,
        public ?int $width,
        public ?int $height,
        public ?float $frameRate,
        public ?int $sampleRate,
        public ?int $channels,
        public int $rotation,
        public bool $hasVideo,
        public bool $hasAudio,
        public array $subtitles,
        public array $streams,
        public array $raw,
    ) {}

    public function isImage(): bool
    {
        return $this->hasVideo && !$this->hasAudio && $this->durationSeconds === null;
    }

    /** A deliberately empty probe for formats that are stored but not decoded. */
    public static function unavailable(string $formatName = ''): self
    {
        return new self(
            formatName: $formatName,
            durationSeconds: null,
            bitRate: null,
            videoCodec: null,
            audioCodec: null,
            pixelFormat: null,
            width: null,
            height: null,
            frameRate: null,
            sampleRate: null,
            channels: null,
            rotation: 0,
            hasVideo: false,
            hasAudio: false,
            subtitles: [],
            streams: [],
            raw: [],
        );
    }

    public function browserVideoCompatible(?string $mime = null): bool
    {
        if (!$this->hasVideo) {
            return false;
        }
        $format = strtolower($this->formatName);
        $mime = strtolower((string) $mime);
        $webm = (str_contains($format, 'webm') && !str_contains($format, 'matroska'))
            || $mime === 'video/webm';
        $container = (str_contains($format, 'mp4') || str_contains($format, 'mov')) && $mime !== 'video/quicktime'
            || $webm;
        if (!$container) {
            return false;
        }
        $video = strtolower((string) $this->videoCodec);
        $videoOk = in_array($video, ['h264', 'vp8', 'vp9', 'av1'], true);
        $audio = strtolower((string) $this->audioCodec);
        $audioOk = $this->audioCodec === null || in_array($audio, ['aac', 'mp3', 'opus', 'vorbis'], true);
        $pixel = strtolower((string) $this->pixelFormat);
        $pixelOk = $video !== 'h264' || $pixel === '' || in_array($pixel, ['yuv420p', 'yuvj420p'], true);
        return $videoOk && $audioOk && $pixelOk;
    }

    public function browserAudioCompatible(?string $mime = null): bool
    {
        if (!$this->hasAudio || $this->hasVideo) {
            return false;
        }
        $format = strtolower($this->formatName);
        $codec = strtolower((string) $this->audioCodec);
        if (in_array($codec, ['mp3', 'aac'], true)) {
            return true;
        }
        if (in_array($codec, ['opus', 'vorbis'], true)) {
            return str_contains($format, 'ogg') || str_contains($format, 'mp4')
                || (str_contains($format, 'webm')
                    && (!str_contains($format, 'matroska') || strtolower((string) $mime) === 'audio/webm'));
        }
        if (str_starts_with($codec, 'pcm_')) {
            return str_contains($format, 'wav');
        }
        return false;
    }

    /** @return array<string, mixed> */
    public function toArray(): array
    {
        return [
            'format' => $this->formatName,
            'durationSeconds' => $this->durationSeconds,
            'bitRate' => $this->bitRate,
            'videoCodec' => $this->videoCodec,
            'audioCodec' => $this->audioCodec,
            'pixelFormat' => $this->pixelFormat,
            'width' => $this->width,
            'height' => $this->height,
            'frameRate' => $this->frameRate,
            'sampleRate' => $this->sampleRate,
            'channels' => $this->channels,
            'rotation' => $this->rotation,
            'hasVideo' => $this->hasVideo,
            'hasAudio' => $this->hasAudio,
            'subtitles' => $this->subtitles,
            'streams' => $this->streams,
        ];
    }
}
