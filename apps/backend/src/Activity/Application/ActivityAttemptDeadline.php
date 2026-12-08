<?php

declare(strict_types=1);

namespace App\Activity\Application;

final readonly class ActivityAttemptDeadline
{
    private ?int $instant;

    public function __construct(?string $expiresAt)
    {
        $this->instant = $expiresAt === null ? null : (int) strtotime($expiresAt);
    }

    public function isOverdue(int $now): bool
    {
        return $this->instant !== null && $this->instant < $now;
    }

    public function remainingSeconds(int $now): ?int
    {
        return $this->instant === null ? null : max(0, $this->instant - $now);
    }
}
