<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Shared\Application\IsolatedBatch;
use ControlPlane\Subscription\Application\CancelSubscriptionPlanChange;
use ControlPlane\Subscription\Application\SubscriptionPeriodCalculator;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Uid\Uuid;

final readonly class IssueRenewalInvoice
{
    private const DUE = <<<'SQL'
SELECT s.id, s.commercial_account_id, s.billing_profile_id, s.status, s.auto_renew_enabled, s.current_period_end
FROM commercial.subscriptions s
WHERE s.status = 'active' AND s.auto_renew_enabled AND s.current_period_end <= ?::timestamptz
  AND NOT EXISTS (
    SELECT 1 FROM commercial.subscription_plan_changes c
    WHERE c.source_subscription_id = s.id AND c.status IN ('scheduled','payment_required','paid_unapplied')
      AND NOT (c.change_kind = 'upgrade' AND c.status = 'payment_required' AND c.period_end <= ?::timestamptz
        AND NOT EXISTS (
          SELECT 1 FROM commercial.payments p JOIN commercial.payment_attempts a ON a.payment_id=p.id
          WHERE p.invoice_id=c.invoice_id AND a.status='pending'
        ))
  )
  AND NOT EXISTS (
    SELECT 1 FROM commercial.invoices i
    WHERE i.subscription_id = s.id AND i.billing_reason = 'subscription_renewal'
      AND i.service_period_start = s.current_period_end AND i.status IN ('issued','paid')
  )
SQL;

    private IsolatedBatch $batch;

    public function __construct(private Connection $connection, private SubscriptionPeriodCalculator $periods, ?IsolatedBatch $batch = null)
    {
        $this->batch = $batch ?? new IsolatedBatch($connection);
    }

    /** @return array{id: string, subscription_id: string, billing_reason: string, status: string, currency: string, total_minor: int, service_period_start: string, service_period_end: string} */
    public function issue(string $accountId, string $subscriptionId, string $correlationId): array
    {
        if (!Uuid::isValid($accountId) || !Uuid::isValid($subscriptionId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid renewal invoice request.');
        }

        return $this->connection->transactional(function (Connection $connection) use ($accountId, $subscriptionId, $correlationId): array {
            $subscription = $connection->fetchAssociative('SELECT * FROM commercial.subscriptions WHERE id = ? AND commercial_account_id = ? FOR UPDATE', [$subscriptionId, $accountId]);
            if ($subscription === false) {
                throw new \DomainException('Subscription was not found.');
            }

            return $this->issueLocked($connection, $subscription, $correlationId);
        });
    }

    public function prepareDue(\DateTimeImmutable $instant, int $leadDays, int $limit, string $correlationId): int
    {
        if ($leadDays < 0 || $leadDays > 365 || $limit < 1 || $limit > 1000 || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid renewal preparation request.');
        }
        $cutoff = $instant->setTimezone(new \DateTimeZone('UTC'))->modify(sprintf('+%d days', $leadDays))->format('Y-m-d H:i:s.uP');

        $now = $instant->format('Y-m-d H:i:s.uP');
        $ids = $this->connection->fetchFirstColumn(self::DUE . ' ORDER BY s.current_period_end, s.id LIMIT ?', [$cutoff, $now, $limit], [ParameterType::STRING, ParameterType::STRING, ParameterType::INTEGER]);
        $issued = 0;
        $this->batch->runAll('renewal.issue', $correlationId, $ids, function (string $id) use ($cutoff, $now, $correlationId, &$issued): void {
            $issued += $this->connection->transactional(function (Connection $connection) use ($id, $cutoff, $now, $correlationId): int {
                $subscription = $connection->fetchAssociative(self::DUE . ' AND s.id = ? FOR UPDATE OF s SKIP LOCKED', [$cutoff, $now, $id]);
                if ($subscription === false) {
                    return 0;
                }
                CancelSubscriptionPlanChange::cancelExpiredUpgradeInTransaction($connection, $id, $subscription['commercial_account_id'], $now, $correlationId);
                $this->issueLocked($connection, $subscription, $correlationId);

                return 1;
            });
        });

        return $issued;
    }

    /** @param array<string, mixed> $subscription
     * @return array{id: string, subscription_id: string, billing_reason: string, status: string, currency: string, total_minor: int, service_period_start: string, service_period_end: string}
     */
    private function issueLocked(Connection $connection, array $subscription, string $correlationId): array
    {
        foreach (['id', 'commercial_account_id', 'billing_profile_id', 'current_period_end'] as $field) {
            if (!is_string($subscription[$field] ?? null)) {
                throw new \LogicException('Active subscription renewal contract is incomplete.');
            }
        }
        if ($subscription['status'] !== 'active') {
            throw new \DomainException('Renewal invoice requires an active subscription.');
        }
        if (!in_array($subscription['auto_renew_enabled'], [true, 't', '1', 1], true)) {
            throw new \DomainException('Auto-renewal is disabled for this subscription.');
        }
        if ($connection->fetchOne("SELECT 1 FROM commercial.subscription_plan_changes WHERE source_subscription_id = ? AND status IN ('scheduled','payment_required','paid_unapplied')", [$subscription['id']]) !== false) {
            throw new \DomainException('A plan change fixes the next subscription terms.');
        }
        $items = $connection->fetchAllAssociative(<<<'SQL'
SELECT si.id AS subscription_item_id, si.plan_price_id, si.quantity,
       pp.currency, pp.amount_minor, pp.billing_period,
       p.code AS plan_code, p.version AS plan_version, p.name AS plan_name
FROM commercial.subscription_items si
JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
JOIN commercial.plans p ON p.id = pp.plan_id
WHERE si.subscription_id = ?
ORDER BY si.created_at, si.id
FOR UPDATE OF si, pp, p
SQL, [$subscription['id']]);
        if ($items === []) {
            throw new \DomainException('Subscription must contain at least one item.');
        }
        $currency = null;
        $billingPeriod = null;
        $lines = [];
        foreach ($items as $item) {
            if (!is_string($item['currency']) || !is_string($item['billing_period']) || !in_array($item['billing_period'], ['month', 'year'], true)) {
                throw new \DomainException('Subscription renewal contract is invalid.');
            }
            if (($currency !== null && $currency !== $item['currency']) || ($billingPeriod !== null && $billingPeriod !== $item['billing_period'])) {
                throw new \DomainException('Subscription renewal contract has incompatible terms.');
            }
            $quantity = (int) $item['quantity'];
            $unit = Money::nonNegativeBigInt($item['amount_minor']);
            $currency = $item['currency'];
            $billingPeriod = $item['billing_period'];
            $lines[] = [
                'subscription_item_id' => $item['subscription_item_id'],
                'plan_price_id' => $item['plan_price_id'],
                'plan_code' => $item['plan_code'],
                'plan_version' => (int) $item['plan_version'],
                'plan_name' => $item['plan_name'],
                'billing_period' => $item['billing_period'],
                'description' => sprintf('%s — %s subscription renewal', $item['plan_name'], $item['billing_period'] === 'month' ? 'monthly' : 'yearly'),
                'quantity' => $quantity,
                'unit_amount_minor' => $unit,
            ];
        }
        $start = (new \DateTimeImmutable($subscription['current_period_end']))->setTimezone(new \DateTimeZone('UTC'));
        $startText = $start->format('Y-m-d H:i:s.uP');
        $existing = $connection->fetchAssociative("SELECT id, subscription_id, billing_reason, status, currency, total_minor, service_period_start, service_period_end FROM commercial.invoices WHERE subscription_id = ? AND billing_reason = 'subscription_renewal' AND service_period_start = ?::timestamptz AND status IN ('issued','paid') FOR UPDATE", [$subscription['id'], $startText]);
        if ($existing !== false) {
            return $this->normalize($existing);
        }
        // An upgrade keeps the source period. Only a downgrade starts a new billing cycle.
        $anchor = $connection->fetchOne(<<<'SQL'
WITH RECURSIVE lineage(id) AS (
    SELECT ?::uuid
    UNION
    SELECT c.source_subscription_id FROM commercial.subscription_plan_changes c
    JOIN lineage l ON c.target_subscription_id = l.id
    WHERE c.commercial_account_id = ? AND c.change_kind = 'upgrade' AND c.status = 'applied'
)
SELECT min(first_period.starts_at)
FROM lineage l
CROSS JOIN LATERAL (
    SELECT starts_at FROM commercial.usage_periods WHERE subscription_id=l.id ORDER BY starts_at LIMIT 1
) first_period
SQL, [$subscription['id'], $subscription['commercial_account_id']]);
        if (!is_string($anchor)) {
            throw new \LogicException('Subscription billing anchor is unavailable.');
        }
        $period = $this->periods->calculate($start, (string) $billingPeriod, new \DateTimeImmutable($anchor));
        $endText = $period['end']->format('Y-m-d H:i:s.uP');
        $profile = IssuedInvoiceWriter::lockBillingProfile($connection, $subscription['commercial_account_id'], $subscription['billing_profile_id']);
        $issued = IssuedInvoiceWriter::issueInTransaction(
            $connection, $subscription['commercial_account_id'], $subscription['id'], $profile, $currency, $lines,
            'invoice.renewal_issued', $correlationId, period: ['start' => $startText, 'end' => $endText],
        );
        $invoiceId = $issued['id'];
        $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('subscription.renewal_invoice_issued', 'subscription', ?, jsonb_build_object('subscription_id', ?::text, 'invoice_id', ?::text, 'commercial_account_id', ?::text, 'service_period_start', to_jsonb(?::timestamptz), 'service_period_end', to_jsonb(?::timestamptz)))", [$subscription['id'], $subscription['id'], $invoiceId, $subscription['commercial_account_id'], $startText, $endText]);

        return $this->normalize($issued);
    }

    /** @param array<string, mixed> $row
     * @return array{id: string, subscription_id: string, billing_reason: string, status: string, currency: string, total_minor: int, service_period_start: string, service_period_end: string}
     */
    private function normalize(array $row): array
    {
        foreach (['id', 'subscription_id', 'billing_reason', 'status', 'currency', 'service_period_start', 'service_period_end'] as $field) {
            if (!is_string($row[$field] ?? null)) {
                throw new \LogicException('Renewal invoice result is invalid.');
            }
        }

        return ['id' => $row['id'], 'subscription_id' => $row['subscription_id'], 'billing_reason' => $row['billing_reason'], 'status' => $row['status'], 'currency' => $row['currency'], 'total_minor' => Money::nonNegativeBigInt($row['total_minor']), 'service_period_start' => $row['service_period_start'], 'service_period_end' => $row['service_period_end']];
    }
}
