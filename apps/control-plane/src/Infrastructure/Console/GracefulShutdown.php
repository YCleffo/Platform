<?php

declare(strict_types=1);

namespace ControlPlane\Infrastructure\Console;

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

        /** @var int $sigterm */
        $sigterm = constant('SIGTERM');
        /** @var int $sigint */
        $sigint = constant('SIGINT');

        return [$sigterm, $sigint];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopRequested = true;
        return false;
    }
}
