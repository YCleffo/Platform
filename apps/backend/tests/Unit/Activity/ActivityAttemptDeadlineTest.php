<?php

declare(strict_types=1);

namespace App\Tests\Unit\Activity;

use App\Activity\Application\ActivityAttemptDeadline;
use PHPUnit\Framework\TestCase;
use UnexpectedValueException;

final class ActivityAttemptDeadlineTest extends TestCase
{
    public function testUnboundedAttemptDoesNotExpire(): void
    {
        $deadline = ActivityAttemptDeadline::fromStorage(null);

        self::assertFalse($deadline->isOverdue(1767225600));
        self::assertNull($deadline->remainingSeconds(1767225600));
    }

    public function testTimestampKeepsTheStorageTimezoneAndDeadlineBoundary(): void
    {
        $deadline = ActivityAttemptDeadline::fromStorage('2026-01-01 03:00:00+03');
        $instant = 1767225600;

        self::assertSame(15, $deadline->remainingSeconds($instant - 15));
        self::assertFalse($deadline->isOverdue($instant));
        self::assertTrue($deadline->isOverdue($instant + 1));
        self::assertSame(0, $deadline->remainingSeconds($instant + 1));
    }

    public function testEmptyStoredTimestampIsRejected(): void
    {
        $this->assertInvalidDeadline('');
    }

    public function testMalformedStoredTimestampIsRejected(): void
    {
        $this->assertInvalidDeadline('unparseable');
    }

    public function testUnexpectedStorageTypeIsNotCoercedToATimestamp(): void
    {
        $this->assertInvalidDeadline(0);
    }

    private function assertInvalidDeadline(mixed $value): void
    {
        $this->expectException(UnexpectedValueException::class);
        ActivityAttemptDeadline::fromStorage($value);
    }
}
