<?php

declare(strict_types=1);

namespace App\Console;

/** Let Symfony stop accepting new work while the current operation finishes. */
trait GracefulShutdown
{
    private bool $stopRequested = false;

    /** @return list<int> */
    public function getSubscribedSignals(): array
    {
        if (!function_exists('pcntl_signal') || !defined('SIGTERM') || !defined('SIGINT')) {
            return [];
        }

        $sigterm = constant('SIGTERM');
        $sigint = constant('SIGINT');

        return is_int($sigterm) && is_int($sigint) ? [$sigterm, $sigint] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopRequested = true;
        return false;
    }
}
