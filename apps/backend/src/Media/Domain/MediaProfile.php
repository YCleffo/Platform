<?php

declare(strict_types=1);

namespace App\Media\Domain;

use App\Media\Infrastructure\MediaRuntimeConfig;

/**
 * Canonical processing profile. Changing generated output requires a version bump;
 * variants from older versions remain distinguishable in media.variants.
 */
final class MediaProfile
{
    public const VERSION = 1;
    public const JOB_PROFILE = 'canonical';

    public const THUMBNAIL = 'thumbnail';
    public const PREVIEW = 'preview';
    public const PLAYBACK = 'playback';
    public const WAVEFORM = 'waveform';

    public const THUMBNAIL_MIME = 'image/webp';
    public const POSTER_MIME = 'image/jpeg';
    public const PLAYBACK_VIDEO_MIME = 'video/mp4';
    public const PLAYBACK_AUDIO_MIME = 'audio/mp4';
    public const WAVEFORM_MIME = 'application/json';

    /** @return list<string> */
    public static function variantsFor(MediaKind $kind, MediaProbe $probe, int $originalSizeBytes, MediaRuntimeConfig $config, ?string $mime = null): array
    {
        $variants = [];
        if (in_array($kind, [MediaKind::Image, MediaKind::Video, MediaKind::VideoNote], true) && $probe->hasVideo) {
            $variants[] = self::THUMBNAIL;
        }
        if ($kind === MediaKind::Image) {
            $longest = max(($probe->width ?? 0), ($probe->height ?? 0));
            if ($longest > $config->previewMaxDimension || $originalSizeBytes > 1572864) {
                $variants[] = self::PREVIEW;
            }
        }
        if (in_array($kind, [MediaKind::Video, MediaKind::VideoNote], true)
            && !$probe->browserVideoCompatible($mime)) {
            $variants[] = self::PLAYBACK;
        }
        if (in_array($kind, [MediaKind::Audio, MediaKind::Voice], true)
            && !$probe->browserAudioCompatible($mime)) {
            $variants[] = self::PLAYBACK;
        }
        if (in_array($kind, [MediaKind::Audio, MediaKind::Voice], true) && $probe->hasAudio) {
            $variants[] = self::WAVEFORM;
        }
        return array_values(array_unique($variants));
    }
}
