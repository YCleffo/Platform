<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Time;

use App\Core\Organization\Application\Organization;
use App\Core\Organization\Application\OrganizationPage;
use PHPUnit\Framework\TestCase;

final class OrganizationTimestampTest extends TestCase
{
    public function testOrganizationPageRetainsFractionalSecondsOffsetsAndAbsentDates(): void
    {
        $organization = new Organization(
            'id',
            'code',
            'Name',
            'active',
            '2026-12-28 00:00:01.012345+05',
            '2026-12-28 00:01:25-03:30',
            null,
        );
        $page = (new OrganizationPage([$organization], 10, 0, 1))->toArray();
        self::assertSame('2026-12-28T00:00:01.012345+05:00', $page['items'][0]['createdAt']);
        self::assertSame('2026-12-28T00:01:25.000000-03:30', $page['items'][0]['updatedAt']);
        self::assertNull($page['items'][0]['archivedAt']);
    }
}
