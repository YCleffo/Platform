<?php

declare(strict_types=1);

namespace App\Tests\Support;

use DateTimeImmutable;
use DateTimeZone;

final class EducationBrowserTimezone
{
    public static function forStart(DateTimeImmutable $start): string
    {
        // These two zones stay 12 hours apart. Seed the whole roster in daytime
        // so "yesterday" and the lesson calendar stay stable on the real clock.
        $zone = new DateTimeZone('Asia/Yekaterinburg');
        $hour = (int) $start->setTimezone($zone)->format('G');

        return $hour >= 6 && $hour < 18 ? $zone->getName() : 'America/Phoenix';
    }
}
