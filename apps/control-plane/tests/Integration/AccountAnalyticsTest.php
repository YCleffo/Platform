<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Analytics\Application\GetAccountAnalytics;
use ControlPlane\Subscription\Application\CancelSubscription;
use ControlPlane\Usage\Application\CurrentUsage;

final class AccountAnalyticsTest extends InvoiceTestCase
{
    public function testAggregatesLedgerValuesIndependentlyFromActiveSubscriptionCurrency(): void
    {
        [$owner, $account, $profile, , , $rub] = $this->invoiceContext('analytics-currencies', 3, currency: 'RUB');
        $settledAt = new \DateTimeImmutable('-1 hour');
        $this->activatePaid($account, $rub, $settledAt, $this->uuid());
        $authorization = new AccountAuthorization($this->connection);
        (new CancelSubscription($this->connection, $authorization))->cancel(
            $owner, $account, $rub, 'analytics-currencies-cancel-rub', $this->uuid(),
        );
        [, $usdPrice] = $this->planPrice('analytics-currencies-usd', 'year', 'USD');
        $usd = $this->draftSubscription($account, $profile, [$usdPrice], 2);
        $this->activatePaid($account, $usd, $settledAt, $this->uuid());
        [, $eurPrice] = $this->planPrice('analytics-currencies-eur', currency: 'EUR');
        $eur = $this->draftSubscription($account, $profile, [$eurPrice], 4);
        $this->issuer()->issue($owner, $account, $eur, 'analytics-currencies-eur-invoice', $this->uuid());

        $analytics = new GetAccountAnalytics($this->connection, $authorization, new CurrentUsage($this->connection, $authorization));
        $billing = $analytics->forUser($owner, $account, 30)['billing'];

        self::assertSame([
            ['currency' => 'EUR', 'mrr_minor' => 0, 'paid_minor' => 0, 'outstanding_minor' => 4000],
            ['currency' => 'RUB', 'mrr_minor' => 0, 'paid_minor' => 3000, 'outstanding_minor' => 0],
            ['currency' => 'USD', 'mrr_minor' => 167, 'paid_minor' => 2000, 'outstanding_minor' => 0],
        ], $billing['by_currency']);
        self::assertSame('USD', $billing['currency']);
        self::assertSame(2000, $billing['paid_minor']);
        self::assertSame(0, $billing['outstanding_minor']);
        self::assertSame(2, $billing['payments_count']);
        self::assertSame(3, $billing['invoices_count']);
    }
}
