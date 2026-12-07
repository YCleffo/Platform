<?php

declare(strict_types=1);

namespace App\Media\Console;

use App\Media\Infrastructure\Ffmpeg;
use App\Media\Infrastructure\Ffprobe;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;

#[AsCommand(name: 'media:check', description: 'Verify FFmpeg, FFprobe and required encoders')]
final class MediaCheckCommand extends Command
{
    public function __construct(
        private readonly Ffmpeg $ffmpeg,
        private readonly Ffprobe $ffprobe,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $ffmpeg = $this->ffmpeg->version();
            $ffprobe = $this->ffprobe->version();
            $encoders = $this->ffmpeg->encoders();
            $missing = array_values(array_diff(['libx264', 'aac', 'libwebp'], $encoders));
            $output->writeln($ffmpeg);
            $output->writeln($ffprobe);
            $output->writeln('encoders=' . implode(',', ['libx264', 'aac', 'libwebp']));
            if ($missing !== []) {
                $output->writeln('missing=' . implode(',', $missing));
                return Command::FAILURE;
            }
            return Command::SUCCESS;
        } catch (Throwable) {
            $output->writeln('Media runtime is unavailable.');
            return Command::FAILURE;
        }
    }
}
