<?php

declare(strict_types=1);

namespace App\Tests\Unit;

use App\Media\Infrastructure\Ffmpeg;
use App\Media\Infrastructure\Ffprobe;
use App\Media\Infrastructure\MediaRuntimeConfig;
use App\Media\Infrastructure\MediaTempDirectory;
use App\Media\Infrastructure\ProcessRunner;
use Codeception\Test\Unit;
use Throwable;

use function PHPUnit\Framework\assertGreaterThan;
use function PHPUnit\Framework\assertTrue;

/** Exercises the actual FFmpeg/FFprobe binaries available in the test runtime. */
final class MediaRuntimeIntegrationTest extends Unit
{
    public function testWebpThumbnailPreservesSinglePixelImages(): void
    {
        $config = new MediaRuntimeConfig();
        $runner = new ProcessRunner();
        $ffmpeg = new Ffmpeg($runner, $config);
        $ffprobe = new Ffprobe($runner, $config);
        $temp = MediaTempDirectory::create();
        try {
            $source = $temp->file('pixel.png');
            file_put_contents($source, base64_decode('iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mP8/x8AAwMCAO+jRZkAAAAASUVORK5CYII=', true));
            $output = $temp->file('thumbnail.webp');
            $ffmpeg->thumbnail($source, $output, $ffprobe->probe($source));
            $image = $ffprobe->probe($output);
            self::assertSame([1, 1], [$image->width, $image->height]);
        } finally {
            $temp->cleanup();
        }
    }

    public function testWebpPreviewScalesLongStripsWithoutDroppingTheShortSide(): void
    {
        $config = new MediaRuntimeConfig();
        $runner = new ProcessRunner();
        $ffmpeg = new Ffmpeg($runner, $config);
        $ffprobe = new Ffprobe($runner, $config);
        $temp = MediaTempDirectory::create();
        try {
            $source = $temp->file('strip.ppm');
            $height = 2 * $config->previewMaxDimension;
            file_put_contents($source, "P6\n1 {$height}\n255\n" . str_repeat("\xff\x00\x00", $height));
            $output = $temp->file('preview.webp');
            $ffmpeg->preview($source, $output, $ffprobe->probe($source));
            $image = $ffprobe->probe($output);
            self::assertSame([1, $config->previewMaxDimension], [$image->width, $image->height]);
        } finally {
            $temp->cleanup();
        }
    }

    public function testRealProbeThumbnailTranscodeAndWaveform(): void
    {
        $config = new MediaRuntimeConfig();
        $processes = new ProcessRunner();
        $ffmpeg = new Ffmpeg($processes, $config);
        $ffprobe = new Ffprobe($processes, $config);
        try {
            $ffmpeg->version();
            $ffprobe->version();
        } catch (Throwable) {
            $this->markTestSkipped('FFmpeg and FFprobe are not available in this runtime.');
        }
        $temp = MediaTempDirectory::create();
        try {
            $source = $temp->file('source.mkv');
            $result = $processes->run([
                $config->ffmpegBinary,
                '-nostdin', '-hide_banner', '-loglevel', 'error', '-y',
                '-f', 'lavfi', '-i', 'testsrc2=size=320x240:rate=15:duration=1',
                '-f', 'lavfi', '-i', 'sine=frequency=440:duration=1',
                '-c:v', 'libx264', '-pix_fmt', 'yuv420p', '-c:a', 'aac', '-shortest',
                $source,
            ], null, 60, 1048576);
            assertTrue($result->successful(), $result->lastErrorLine());

            $probe = $ffprobe->probe($source);
            assertTrue($probe->hasVideo);
            assertTrue($probe->hasAudio);
            assertGreaterThan(0.5, (float) $probe->durationSeconds);

            $poster = $temp->file('poster.jpg');
            $ffmpeg->thumbnail($source, $poster, $probe, true);
            $posterProbe = $ffprobe->probe($poster);
            assertGreaterThan(0, (int) $posterProbe->width);
            assertTrue((int) $posterProbe->width <= $config->thumbnailMaxDimension);

            $playback = $temp->file('playback.mp4');
            $ffmpeg->playbackVideo($source, $playback, $probe);
            $playbackProbe = $ffprobe->probe($playback);
            assertTrue($playbackProbe->browserVideoCompatible('video/mp4'));

            $waveform = $ffmpeg->waveform($source, $temp->file('waveform.pcm'), $probe);
            assertGreaterThan(0, count($waveform['peaks']));
            assertGreaterThan(0.0, array_sum($waveform['peaks']));
        } finally {
            $temp->cleanup();
        }
    }
}
