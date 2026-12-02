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
        return function_exists('pcntl_signal') ? [SIGTERM, SIGINT] : [];
    }

    public function handleSignal(int $signal, int|false $previousExitCode = 0): int|false
    {
        $this->stopRequested = true;
        return false;
    }
}
