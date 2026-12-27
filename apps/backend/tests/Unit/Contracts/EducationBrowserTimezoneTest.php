<?php

declare(strict_types=1);

namespace App\Tests\Unit\Contracts;

use App\Tests\Support\EducationBrowserTimezone;
use DateTimeImmutable;
use DateTimeZone;
use PHPUnit\Framework\TestCase;

final class EducationBrowserTimezoneTest extends TestCase
{
    public function testAttendanceAndTodayReferToTheSameYesterdayAcrossYekaterinburgMidnight(): void
    {
        $start = new DateTimeImmutable('2026-12-27T18:59:27Z');
        $zone = new DateTimeZone(EducationBrowserTimezone::forStart($start));
        $before = $start->setTimezone($zone)->modify('+32 seconds');
        $after = $before->modify('+3 seconds');

        self::assertSame($before->modify('-1 day')->format('Y-m-d'), $after->modify('-1 day')->format('Y-m-d'));
    }

    public function testCurrentAndScheduledLessonsStayOnTheFixtureDayAtEveryStartHour(): void
    {
        foreach (['2026-06-30', '2026-12-31'] as $date) {
            for ($hour = 0; $hour < 24; ++$hour) {
                foreach (['00:00', '59:59'] as $minuteAndSecond) {
                    $start = new DateTimeImmutable(sprintf('%sT%02d:%sZ', $date, $hour, $minuteAndSecond));
                    $local = $start->setTimezone(new DateTimeZone(EducationBrowserTimezone::forStart($start)));
                    $day = $local->format('Y-m-d');
                    self::assertSame($day, $local->modify('-10 minutes')->format('Y-m-d'), $local->format('c'));
                    self::assertSame($day, $local->modify('+230 minutes')->format('Y-m-d'), $local->format('c'));
                }
            }
        }
    }
}
