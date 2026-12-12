<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Billing\Domain\Money;
use Doctrine\DBAL\Connection;

/** Persists immutable invoice snapshots inside the caller's authorized, locked transaction. */
final class IssuedInvoiceWriter
{
    /** @return array<string,mixed> */
    public static function lockBillingProfile(Connection $db, string $accountId, string $profileId): array
    {
        $profile = $db->fetchAssociative(<<<'SQL'
SELECT id, legal_name, country_code, contact_name, contact_email, tax_identifier, address::text AS address
FROM commercial.billing_profiles
WHERE id = ? AND commercial_account_id = ? AND archived_at IS NULL
FOR UPDATE
SQL, [$profileId, $accountId]);
        if ($profile === false || !is_string($profile['id']) || !is_string($profile['legal_name'])
            || !is_string($profile['country_code']) || !is_string($profile['address'])) {
            throw new \DomainException('Subscription billing profile is not active for this account.');
        }

        return $profile;
    }

    /**
     * @param array<string,mixed> $profile
     * @param list<array{subscription_item_id:string,plan_price_id:string,plan_code:string,plan_version:int,plan_name:string,billing_period:string,description:string,quantity:int,unit_amount_minor:int}> $lines
     * @param array{start:string,end:string}|null $period
     * @return array{id:string,subscription_id:string,billing_reason:string,status:string,currency:string,total_minor:int,issued_at:string,service_period_start:?string,service_period_end:?string}
     */
    public static function issueInTransaction(
        Connection $db,
        string $accountId,
        string $subscriptionId,
        array $profile,
        string $currency,
        array $lines,
        string $auditAction,
        string $correlationId,
        ?string $actorId = null,
        ?array $period = null,
    ): array
    {
        if (!$db->isTransactionActive() || $lines === []) {
            throw new \LogicException('Invoice snapshots require an active transaction and at least one line.');
        }
        $invoiceId = $db->fetchOne(<<<'SQL'
INSERT INTO commercial.invoices (
 commercial_account_id, subscription_id, billing_profile_id, billing_reason, service_period_start, service_period_end,
 currency, total_minor, status, bill_to_legal_name, bill_to_country_code, bill_to_contact_name,
 bill_to_contact_email, bill_to_tax_identifier, bill_to_address
) VALUES (?, ?, ?, ?, ?::timestamptz, ?::timestamptz, ?, 0, 'draft', ?, ?, ?, ?, ?, ?::jsonb)
RETURNING id
SQL, [$accountId, $subscriptionId, $profile['id'], $period === null ? 'subscription_create' : 'subscription_renewal',
            $period['start'] ?? null, $period['end'] ?? null, $currency, $profile['legal_name'], $profile['country_code'],
            $profile['contact_name'], $profile['contact_email'], $profile['tax_identifier'], $profile['address']]);
        if (!is_string($invoiceId)) {
            throw new \LogicException('Invoice identity is unavailable.');
        }
        $total = 0;
        foreach ($lines as $line) {
            $lineTotal = Money::multiply($line['unit_amount_minor'], $line['quantity']);
            $total = Money::add($total, $lineTotal);
            $db->executeStatement(<<<'SQL'
INSERT INTO commercial.invoice_lines (
 invoice_id, subscription_item_id, plan_price_id, plan_code, plan_version, plan_name,
 billing_period, description, quantity, unit_amount_minor, total_minor
) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)
SQL, [$invoiceId, $line['subscription_item_id'], $line['plan_price_id'], $line['plan_code'], $line['plan_version'],
                $line['plan_name'], $line['billing_period'], $line['description'],
                $line['quantity'], $line['unit_amount_minor'], $lineTotal]);
        }
        $issued = $db->fetchAssociative(<<<'SQL'
UPDATE commercial.invoices SET total_minor = ?, status = 'issued', issued_at = now(), updated_at = now()
WHERE id = ?
RETURNING id, subscription_id, billing_reason, status, currency, total_minor, issued_at, service_period_start, service_period_end
SQL, [$total, $invoiceId]);
        if ($issued === false) {
            throw new \LogicException('Issued invoice state is unavailable.');
        }
        $db->executeStatement(<<<'SQL'
INSERT INTO commercial.audit_events (actor_type, actor_id, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome)
VALUES (?, ?, ?, ?, 'invoice', ?, ?, 'success')
SQL, [$actorId === null ? 'system' : 'control_user', $actorId, $accountId, $auditAction, $invoiceId, $correlationId]);
        $db->executeStatement(<<<'SQL'
INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload)
VALUES ('invoice.issued', 'invoice', ?, jsonb_build_object(
 'invoice_id', ?::text, 'subscription_id', ?::text, 'commercial_account_id', ?::text, 'currency', ?::text, 'total_minor', ?::bigint
))
SQL, [$invoiceId, $invoiceId, $subscriptionId, $accountId, $currency, $total]);

        return [
            'id' => $invoiceId,
            'subscription_id' => $subscriptionId,
            'billing_reason' => (string) $issued['billing_reason'],
            'status' => 'issued',
            'currency' => $currency,
            'total_minor' => $total,
            'issued_at' => (string) $issued['issued_at'],
            'service_period_start' => $issued['service_period_start'] === null ? null : (string) $issued['service_period_start'],
            'service_period_end' => $issued['service_period_end'] === null ? null : (string) $issued['service_period_end'],
        ];
    }
}
