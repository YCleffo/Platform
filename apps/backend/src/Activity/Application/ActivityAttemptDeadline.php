<?php

declare(strict_types=1);

namespace App\Activity\Application;

final readonly class ActivityAttemptDeadline
{
    private function __construct(private ?int $instant) {}

    public static function fromStorage(mixed $expiresAt): self
    {
        if ($expiresAt === null) {
            return new self(null);
        }
        if (!is_string($expiresAt) || ($instant = strtotime($expiresAt)) === false) {
            throw new \UnexpectedValueException('Invalid stored Activity attempt deadline.');
        }

        return new self($instant);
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
