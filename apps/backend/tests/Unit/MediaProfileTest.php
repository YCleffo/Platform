<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Media\Domain\MediaKind;
use App\Media\Domain\MediaProbe;
use App\Media\Domain\MediaProfile;
use App\Media\Infrastructure\MediaRuntimeConfig;
use Codeception\Test\Unit;

use function PHPUnit\Framework\assertContains;
use function PHPUnit\Framework\assertFalse;
use function PHPUnit\Framework\assertTrue;

final class MediaProfileTest extends Unit
{
    public function testCompatibleMp4VideoNeedsOnlyAPoster(): void
    {
        $probe = $this->probe('mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'aac', 1920, 1080, 60.0, 'yuv420p');
        $variants = MediaProfile::variantsFor(MediaKind::Video, $probe, 10_000_000, new MediaRuntimeConfig());

        assertSameList([MediaProfile::THUMBNAIL], $variants);
    }

    public function testMatroskaWithBrowserCodecsStillNeedsTranscoding(): void
    {
        $probe = $this->probe('matroska,webm', 'h264', 'aac', 800, 600, 3.0, 'yuv420p');

        assertFalse($probe->browserVideoCompatible());
        $variants = MediaProfile::variantsFor(MediaKind::Video, $probe, 500_000, new MediaRuntimeConfig());
        assertSameList([MediaProfile::THUMBNAIL, MediaProfile::PLAYBACK], $variants);
    }

    public function testWebmVp9OpusIsPlayableInBrowser(): void
    {
        $probe = $this->probe('matroska,webm', 'vp9', 'opus', 1280, 720, 4.0, 'yuv420p');

        assertTrue($probe->browserVideoCompatible('video/webm'));
        assertSameList([MediaProfile::THUMBNAIL], MediaProfile::variantsFor(
            MediaKind::Video,
            $probe,
            1_000_000,
            new MediaRuntimeConfig(),
            'video/webm',
        ));
    }

    public function testHevcOrYuv444IsNotTreatedAsCompatible(): void
    {
        assertFalse($this->probe('mov,mp4,m4a,3gp,3g2,mj2', 'hevc', 'aac', 1920, 1080, 5.0, 'yuv420p')
            ->browserVideoCompatible());
        assertFalse($this->probe('mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'aac', 1920, 1080, 5.0, 'yuv444p')
            ->browserVideoCompatible());
    }

    public function testQuickTimeContainerIsTranscodedEvenWithBrowserCodecs(): void
    {
        $probe = $this->probe('mov,mp4,m4a,3gp,3g2,mj2', 'h264', 'aac', 1280, 720, 5.0, 'yuv420p');

        assertTrue($probe->browserVideoCompatible('video/mp4'));
        assertFalse($probe->browserVideoCompatible('video/quicktime'));
    }

    public function testLargeImageGetsPreviewVariant(): void
    {
        $probe = $this->probe('png_pipe', 'png', null, 2400, 1200, null, 'rgb24');
        $config = new MediaRuntimeConfig();
        $variants = MediaProfile::variantsFor(MediaKind::Image, $probe, 200_000, $config);

        assertContains(MediaProfile::THUMBNAIL, $variants);
        assertContains(MediaProfile::PREVIEW, $variants);
    }

    public function testSmallImageDoesNotGetNeedlessPreview(): void
    {
        $probe = $this->probe('png_pipe', 'png', null, 640, 480, null, 'rgb24');
        $variants = MediaProfile::variantsFor(MediaKind::Image, $probe, 200_000, new MediaRuntimeConfig());

        assertSameList([MediaProfile::THUMBNAIL], $variants);
    }

    public function testDurationAndAudioPresenceDoNotDetermineTheMediaKind(): void
    {
        $config = new MediaRuntimeConfig();
        $gif = $this->probe('gif', 'gif', null, 640, 480, 3.0, 'bgra');
        assertSameList([MediaProfile::THUMBNAIL], MediaProfile::variantsFor(MediaKind::Image, $gif, 1000, $config));

        $silentVideo = $this->probe('avi', 'mpeg4', null, 640, 480, null, 'yuv420p');
        assertSameList([MediaProfile::THUMBNAIL, MediaProfile::PLAYBACK], MediaProfile::variantsFor(
            MediaKind::Video,
            $silentVideo,
            1000,
            $config,
        ));
    }

    public function testFlacAudioNeedsPlaybackAndWaveform(): void
    {
        $probe = $this->probe('flac', null, 'flac', null, null, 3.0, null);
        $variants = MediaProfile::variantsFor(MediaKind::Audio, $probe, 500_000, new MediaRuntimeConfig());

        assertContains(MediaProfile::PLAYBACK, $variants);
        assertContains(MediaProfile::WAVEFORM, $variants);
    }

    public function testCompatibleMp3AudioNeedsOnlyWaveform(): void
    {
        $probe = $this->probe('mp3', null, 'mp3', null, null, 10.0, null);
        $variants = MediaProfile::variantsFor(MediaKind::Audio, $probe, 500_000, new MediaRuntimeConfig());

        assertSameList([MediaProfile::WAVEFORM], $variants);
    }

    public function testDocumentsAreNotScheduledForMediaProfiles(): void
    {
        $probe = $this->probe('pdf', null, null, null, null, null, null);
        assertSameList([], MediaProfile::variantsFor(MediaKind::Document, $probe, 1000, new MediaRuntimeConfig()));
    }

    public function testOggOpusIsBrowserCompatibleButMatroskaAudioStillTranscodes(): void
    {
        assertTrue($this->probe('ogg', null, 'opus', null, null, 2.0, null)->browserAudioCompatible());
        assertTrue($this->probe('matroska,webm', null, 'opus', null, null, 2.0, null)->browserAudioCompatible('audio/webm'));
        assertFalse($this->probe('matroska,webm', null, 'opus', null, null, 2.0, null)->browserAudioCompatible('audio/x-matroska'));
    }

    private function probe(
        string $format,
        ?string $videoCodec,
        ?string $audioCodec,
        ?int $width,
        ?int $height,
        ?float $duration,
        ?string $pixelFormat,
    ): MediaProbe {
        return new MediaProbe(
            formatName: $format,
            durationSeconds: $duration,
            bitRate: null,
            videoCodec: $videoCodec,
            audioCodec: $audioCodec,
            pixelFormat: $pixelFormat,
            width: $width,
            height: $height,
            frameRate: null,
            sampleRate: null,
            channels: null,
            rotation: 0,
            hasVideo: $videoCodec !== null,
            hasAudio: $audioCodec !== null,
            subtitles: [],
            streams: [],
            raw: [],
        );
    }
}

/** @param list<string> $expected
 *  @param list<string> $actual
 */
function assertSameList(array $expected, array $actual): void
{
    sort($expected);
    sort($actual);
    \PHPUnit\Framework\Assert::assertSame($expected, $actual);
}
