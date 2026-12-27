<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

final class RenewalInvoiceTest extends RenewalTestCase
{
    public function testRenewalRestoresBillingDayAfterFebruary(): void
    {
        [, $account, , , , $subscription] = $this->invoiceContext('renewal-month-end');
        $this->activatePaid($account, $subscription, new \DateTimeImmutable('2025-01-31T17:59:10.123456Z'), $this->uuid());
        $renewal = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());

        self::assertSame('2025-02-28 17:59:10.123456', (new \DateTimeImmutable($renewal['service_period_start']))->format('Y-m-d H:i:s.u'));
        self::assertSame('2025-03-31 17:59:10.123456', (new \DateTimeImmutable($renewal['service_period_end']))->format('Y-m-d H:i:s.u'));
        self::assertSame($renewal, $this->renewalIssuer()->issue($account, $subscription, $this->uuid()));
    }

    public function testRenewalInvoiceFreezesTheNextContiguousPeriodAndIsIdempotent(): void
    {
        [, $account, $subscription] = $this->activeRenewable('renewal-invoice');
        $first = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());
        $second = $this->renewalIssuer()->issue($account, $subscription, $this->uuid());

        self::assertSame($first['id'], $second['id']);
        self::assertSame('subscription_renewal', $first['billing_reason']);
        self::assertSame('Renewal-invoice-plan — monthly subscription renewal', $this->connection->fetchOne('SELECT description FROM commercial.invoice_lines WHERE invoice_id=?', [$first['id']]));
        self::assertSame('2026-02-15', (new \DateTimeImmutable($first['service_period_start']))->format('Y-m-d'));
        self::assertSame('2026-03-15', (new \DateTimeImmutable($first['service_period_end']))->format('Y-m-d'));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.invoices WHERE subscription_id = ? AND billing_reason = 'subscription_renewal' AND status IN ('issued','paid')", [$subscription]));
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type = 'subscription.renewal_invoice_issued' AND aggregate_id = ?", [$subscription]));
    }
}
