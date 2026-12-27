<?php

declare(strict_types=1);

namespace App\Tests\Unit\Core\Shared\Api;

use App\Api\Shared\Uuid;
use App\Core\Privacy\Api\PrivacyRequestInput;
use App\Realtime\Application\RealtimeService;
use PHPUnit\Framework\TestCase;

final class UuidTest extends TestCase
{
    public function testUnversionedShapeIsDistinctFromRfcValidation(): void
    {
        foreach ([
            '00000000-0000-0000-0000-000000000000' => true,
            'ABCDEF01-1111-FFFF-CCCC-1234567890AB' => true,
            "abcdef01-1111-4444-8888-1234567890ab\n" => false,
            'abcdef01-1111-4444-8888-1234567890ag' => false,
            'abcdef011111444488881234567890ab' => false,
        ] as $value => $valid) {
            self::assertSame($valid, Uuid::isAny($value));
            self::assertSame($valid, PrivacyRequestInput::uuid($value));
            self::assertSame($valid, RealtimeService::isUuid($value));
            self::assertFalse(Uuid::isValid($value));
        }
        self::assertTrue(Uuid::isCanonicalV4('abcdef01-1111-4444-8888-1234567890ab'));
    }
}
