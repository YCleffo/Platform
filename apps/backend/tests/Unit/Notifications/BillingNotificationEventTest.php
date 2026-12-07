<?php

declare(strict_types=1);

namespace App\Tests\Unit\Notifications;

use App\Notifications\Application\BillingNotificationEvent;
use PHPUnit\Framework\TestCase;

final class BillingNotificationEventTest extends TestCase
{
    public function testCanonicalEventIsNormalizedAndBounded(): void
    {
        $event = BillingNotificationEvent::tryFromFeed([
            'cursor' => '42',
            'event_id' => '018f2892-aaaa-7aaa-8aaa-111111111111',
            'event_type' => 'payment.succeeded',
            'occurred_at' => '2026-12-07T10:00:00+02:00',
            'data' => [
                'amount_minor' => 12345,
                'currency' => 'RUB',
                'invoice_id' => '018f2892-bbbb-7bbb-8bbb-222222222222',
                'provider_token' => 'must-not-leak',
            ],
        ]);
        self::assertNotNull($event);
        self::assertSame(42, $event->cursor);
        self::assertSame('billing.payment.succeeded', $event->kind());
        self::assertSame('normal', $event->priority());
        self::assertStringContainsString('123.45 RUB', $event->body());
        self::assertSame('2026-12-07T08:00:00+00:00', $event->occurredAt);
        self::assertArrayNotHasKey('provider_token', $event->payload());
    }

    public function testHighPriorityAndRefundEventsUseIntegerMoneyFormatting(): void
    {
        $event = BillingNotificationEvent::tryFromFeed([
            'cursor' => '43',
            'event_id' => '018f2892-cccc-7ccc-8ccc-333333333333',
            'event_type' => 'payment.failed',
            'occurred_at' => '2026-12-07T10:00:00Z',
            'data' => ['amount_minor' => 5, 'currency' => 'USD'],
        ]);
        self::assertNotNull($event);
        self::assertSame('high', $event->priority());
        self::assertStringContainsString('0.05 USD', $event->body());
    }

    public function testMalformedOrUnknownEventsAreRejected(): void
    {
        $base = [
            'cursor' => '1',
            'event_id' => '018f2892-aaaa-7aaa-8aaa-111111111111',
            'event_type' => 'invoice.created',
            'occurred_at' => '2026-12-07T10:00:00Z',
            'data' => [],
        ];
        foreach ([
            ['event_type' => 'invoice.future_event'],
            ['event_id' => 'not-a-uuid'],
            ['cursor' => '-1'],
            ['occurred_at' => 'not-a-date'],
            ['data' => 'not-an-object'],
        ] as $change) {
            self::assertNull(BillingNotificationEvent::tryFromFeed($change + $base));
        }
    }
}
