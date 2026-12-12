<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Billing\Domain\Money;
use Doctrine\DBAL\Connection;

/** Issues a priced replacement's immutable initial invoice inside its plan-change transaction. */
final readonly class PlanChangeInvoiceIssuer
{
    public function issueInTransaction(Connection $db, string $accountId, string $targetSubscriptionId,
        string $profileId, int $quantity, int $unitAmountMinor, int $totalMinor,
        string $description, string $correlationId, string $auditAction = 'invoice.plan_change_issued'): string
    {
        if ($totalMinor < 0 || Money::multiply($unitAmountMinor, $quantity) !== $totalMinor) {
            throw new \InvalidArgumentException('Invalid plan change invoice amount.');
        }
        $item = $db->fetchAssociative(<<<'SQL'
SELECT si.id AS subscription_item_id, si.plan_price_id, pp.currency, pp.billing_period,
       p.code, p.version, p.name
FROM commercial.subscription_items si
JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
JOIN commercial.plans p ON p.id = pp.plan_id
WHERE si.subscription_id = ? FOR UPDATE OF si, pp, p
SQL, [$targetSubscriptionId]);
        if ($item === false || !is_string($item['subscription_item_id']) || !is_string($item['plan_price_id'])
            || !is_string($item['currency']) || !is_string($item['billing_period'])) {
            throw new \LogicException('Replacement subscription item is unavailable.');
        }
        $profile = IssuedInvoiceWriter::lockBillingProfile($db, $accountId, $profileId);
        $existing = $db->fetchOne("SELECT id FROM commercial.invoices WHERE subscription_id = ? AND billing_reason = 'subscription_create' AND status IN ('issued','paid') FOR UPDATE", [$targetSubscriptionId]);
        if (is_string($existing)) {
            return $existing;
        }
        $issued = IssuedInvoiceWriter::issueInTransaction(
            $db, $accountId, $targetSubscriptionId, $profile, $item['currency'],
            [[
                'subscription_item_id' => $item['subscription_item_id'],
                'plan_price_id' => $item['plan_price_id'],
                'plan_code' => $item['code'],
                'plan_version' => (int) $item['version'],
                'plan_name' => $item['name'],
                'billing_period' => $item['billing_period'],
                'description' => $description,
                'quantity' => $quantity,
                'unit_amount_minor' => $unitAmountMinor,
            ]],
            $auditAction, $correlationId,
        );

        return $issued['id'];
    }
}
