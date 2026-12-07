<?php

declare(strict_types=1);

namespace App\Media\Infrastructure;

use App\Media\Application\MediaProcessingError;
use InvalidArgumentException;

/**
 * Runs an executable with an argument array, a hard timeout and bounded output.
 * No shell is involved, so untrusted values cannot become shell syntax.
 */
final class ProcessRunner
{
    public function run(
        array $command,
        ?string $cwd,
        int $timeoutSeconds,
        int $maxOutputBytes = 1048576,
    ): ProcessResult {
        if ($command === []) {
            throw new InvalidArgumentException('An executable is required.');
        }
        foreach ($command as $argument) {
            if (!is_string($argument) || str_contains($argument, "\0")) {
                throw new InvalidArgumentException('Process arguments must be strings without NUL bytes.');
            }
        }
        $timeout = max(1, min(7200, $timeoutSeconds));
        $cap = max(1024, min(16777216, $maxOutputBytes));
        $path = getenv('PATH');
        $environment = [
            'PATH' => is_string($path) && $path !== '' ? $path : '/usr/local/bin:/usr/bin:/bin',
            'LANG' => 'C.UTF-8',
            'LC_ALL' => 'C.UTF-8',
        ];
        $descriptors = [
            0 => ['file', $this->nullDevice(), 'r'],
            1 => ['pipe', 'w'],
            2 => ['pipe', 'w'],
        ];
        $pipes = [];
        $process = proc_open(
            $command,
            $descriptors,
            $pipes,
            $cwd,
            $environment,
            ['bypass_shell' => true, 'suppress_errors' => true],
        );
        if (!is_resource($process)) {
            throw MediaProcessingError::transient('process_start_failed');
        }

        $started = microtime(true);
        $stdout = '';
        $stderr = '';
        $timedOut = false;
        $exitCode = -1;
        try {
            foreach ([1, 2] as $descriptor) {
                if (isset($pipes[$descriptor])) {
                    stream_set_blocking($pipes[$descriptor], false);
                }
            }
            while (true) {
                $status = proc_get_status($process);
                $this->readAvailable($pipes[1] ?? null, $stdout, $cap);
                $this->readAvailable($pipes[2] ?? null, $stderr, $cap);
                if (!$status['running']) {
                    $exitCode = $status['exitcode'] ?? -1;
                    break;
                }
                if (microtime(true) - $started > $timeout) {
                    $timedOut = true;
                    proc_terminate($process, 9);
                    $this->waitForExit($process, 2.0);
                    $exitCode = -1;
                    break;
                }
                $read = [];
                foreach ([1, 2] as $descriptor) {
                    if (isset($pipes[$descriptor]) && !feof($pipes[$descriptor])) {
                        $read[] = $pipes[$descriptor];
                    }
                }
                if ($read === []) {
                    usleep(10000);
                    continue;
                }
                $write = null;
                $except = null;
                @stream_select($read, $write, $except, 0, 100000);
            }
            $this->readAvailable($pipes[1] ?? null, $stdout, $cap);
            $this->readAvailable($pipes[2] ?? null, $stderr, $cap);
        } finally {
            foreach ($pipes as $pipe) {
                fclose($pipe);
            }
            $closeCode = proc_close($process);
            if ($exitCode < 0 && !$timedOut) {
                $exitCode = $closeCode;
            }
        }

        return new ProcessResult(
            exitCode: $exitCode,
            stdout: $stdout,
            stderr: $stderr,
            timedOut: $timedOut,
            durationSeconds: microtime(true) - $started,
        );
    }

    /** @param resource|null $pipe */
    private function readAvailable($pipe, string &$buffer, int $cap): void
    {
        if (!is_resource($pipe)) {
            return;
        }
        while (($chunk = fread($pipe, 65536)) !== false && $chunk !== '') {
            if (strlen($buffer) < $cap) {
                $buffer .= substr($chunk, 0, $cap - strlen($buffer));
            }
        }
    }

    /** @param resource $process */
    private function waitForExit($process, float $seconds): void
    {
        $until = microtime(true) + $seconds;
        while (microtime(true) < $until) {
            $status = proc_get_status($process);
            if (!$status['running']) {
                return;
            }
            usleep(20000);
        }
    }

    private function nullDevice(): string
    {
        return DIRECTORY_SEPARATOR === '\\' ? 'NUL' : '/dev/null';
    }
}
