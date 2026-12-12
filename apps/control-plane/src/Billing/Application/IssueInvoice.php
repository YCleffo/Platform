<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Billing\Domain\Money;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Doctrine\DBAL\Connection;
use Symfony\Component\Uid\Uuid;

final readonly class IssueInvoice
{
    public function __construct(private Connection $connection, private AccountAuthorization $authorization)
    {
    }

    /** @return array{id: string, subscription_id: string, status: 'issued', currency: string, total_minor: int, issued_at: string} */
    public function issue(string $controlUserId, string $commercialAccountId, string $subscriptionId, string $idempotencyKey, string $correlationId): array
    {
        if (!Uuid::isValid($controlUserId) || !Uuid::isValid($commercialAccountId) || !Uuid::isValid($subscriptionId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid public identifier.');
        }
        $idempotencyKey = IdentifierPolicy::opaqueKey($idempotencyKey);
        $scope = 'invoice.issue.' . str_replace('-', '', strtolower($commercialAccountId)) . '.' . str_replace('-', '', strtolower($subscriptionId));
        $hash = hash('sha256', json_encode([
            'operation' => 'invoice.issue',
            'commercial_account_id' => strtolower($commercialAccountId),
            'subscription_id' => strtolower($subscriptionId),
        ], JSON_THROW_ON_ERROR));

        return $this->connection->transactional(function (Connection $connection) use ($controlUserId, $commercialAccountId, $subscriptionId, $idempotencyKey, $correlationId, $scope, $hash): array {
            $this->authorization->requirePermission($controlUserId, $commercialAccountId, 'billing.manage');
            $subscription = $connection->fetchAssociative('SELECT id, billing_profile_id, status FROM commercial.subscriptions WHERE id = ? AND commercial_account_id = ? FOR UPDATE', [$subscriptionId, $commercialAccountId]);
            if ($subscription === false || !is_string($subscription['billing_profile_id'])) {
                throw new \DomainException('Subscription was not found.');
            }

            $connection->executeQuery('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [$idempotencyKey]);
            $otherScope = $connection->fetchOne('SELECT scope FROM commercial.idempotency_keys WHERE idempotency_key = ? AND scope <> ? LIMIT 1', [$idempotencyKey, $scope]);
            if ($otherScope !== false) {
                throw new \DomainException('Idempotency key was reused for a different request.');
            }
            $inserted = $connection->executeStatement(
                "INSERT INTO commercial.idempotency_keys (scope, idempotency_key, request_sha256, status, expires_at) VALUES (?, ?, decode(?, 'hex'), 'pending', now() + interval '24 hours') ON CONFLICT (scope, idempotency_key) DO NOTHING",
                [$scope, $idempotencyKey, $hash],
            );
            $idempotency = $connection->fetchAssociative("SELECT encode(request_sha256, 'hex') AS request_hash, status, result_reference FROM commercial.idempotency_keys WHERE scope = ? AND idempotency_key = ? FOR UPDATE", [$scope, $idempotencyKey]);
            if ($idempotency === false || !is_string($idempotency['request_hash'])) {
                throw new \LogicException('Idempotency record unavailable.');
            }
            if (!hash_equals($idempotency['request_hash'], $hash)) {
                throw new \DomainException('Idempotency key was reused with a different request.');
            }
            if ($inserted === 0) {
                if ($idempotency['status'] !== 'completed' || !is_string($idempotency['result_reference'])) {
                    throw new \DomainException('Idempotency operation is already in progress.');
                }

                return $this->result($connection, $commercialAccountId, $subscriptionId, $idempotency['result_reference']);
            }
            if ($subscription['status'] !== 'draft') {
                throw new \DomainException('Initial invoice requires a draft subscription.');
            }

            $existingInvoice = $connection->fetchAssociative("SELECT id, subscription_id, status, currency, total_minor, issued_at FROM commercial.invoices WHERE subscription_id = ? AND billing_reason = 'subscription_create' AND status = 'issued' FOR UPDATE", [$subscriptionId]);
            if ($existingInvoice !== false) {
                if (!is_string($existingInvoice['id'])) {
                    throw new \LogicException('Existing invoice identity is unavailable.');
                }
                $connection->executeStatement("UPDATE commercial.idempotency_keys SET status = 'completed', result_reference = ? WHERE scope = ? AND idempotency_key = ?", [$existingInvoice['id'], $scope, $idempotencyKey]);

                return $this->normalize($existingInvoice);
            }

            $profile = IssuedInvoiceWriter::lockBillingProfile($connection, $commercialAccountId, $subscription['billing_profile_id']);

            $items = $connection->fetchAllAssociative(<<<'SQL'
SELECT si.id AS subscription_item_id, si.plan_price_id, si.quantity,
       pp.currency, pp.amount_minor, pp.billing_period,
       p.code AS plan_code, p.version AS plan_version, p.name AS plan_name, p.status AS plan_status
FROM commercial.subscription_items si
JOIN commercial.plan_prices pp ON pp.id = si.plan_price_id
JOIN commercial.plans p ON p.id = pp.plan_id
WHERE si.subscription_id = ?
ORDER BY si.created_at, si.id
FOR UPDATE OF si, pp, p
SQL, [$subscriptionId]);
            if ($items === []) {
                throw new \DomainException('Subscription must contain at least one item.');
            }
            $currency = null;
            $billingPeriod = null;
            $lines = [];
            foreach ($items as $item) {
                if ($item['plan_status'] !== 'published' || !is_string($item['currency']) || !is_string($item['billing_period'])
                    || !is_string($item['subscription_item_id']) || !is_string($item['plan_price_id'])
                    || !is_string($item['plan_code']) || !is_string($item['plan_name'])) {
                    throw new \DomainException('Subscription invoice contract is invalid.');
                }
                if (!in_array($item['billing_period'], ['month', 'year'], true)) {
                    throw new \DomainException('Subscription invoice requires recurring prices.');
                }
                if (($currency !== null && $currency !== $item['currency']) || ($billingPeriod !== null && $billingPeriod !== $item['billing_period'])) {
                    throw new \DomainException('Subscription invoice contract has incompatible terms.');
                }
                $quantity = (int) $item['quantity'];
                if ($quantity <= 0) {
                    throw new \DomainException('Subscription item quantity is invalid.');
                }
                $unitAmount = Money::nonNegativeBigInt($item['amount_minor']);
                $currency = $item['currency'];
                $billingPeriod = $item['billing_period'];
                $lines[] = [
                    'subscription_item_id' => $item['subscription_item_id'],
                    'plan_price_id' => $item['plan_price_id'],
                    'plan_code' => $item['plan_code'],
                    'plan_version' => (int) $item['plan_version'],
                    'plan_name' => $item['plan_name'],
                    'billing_period' => $item['billing_period'],
                    'description' => sprintf('%s — %s subscription', $item['plan_name'], $item['billing_period'] === 'month' ? 'monthly' : 'yearly'),
                    'quantity' => $quantity,
                    'unit_amount_minor' => $unitAmount,
                ];
            }
            $issued = IssuedInvoiceWriter::issueInTransaction(
                $connection, $commercialAccountId, $subscriptionId, $profile, $currency, $lines,
                'invoice.issued', $correlationId, $controlUserId,
            );
            $invoiceId = $issued['id'];
            $connection->executeStatement("UPDATE commercial.idempotency_keys SET status = 'completed', result_reference = ? WHERE scope = ? AND idempotency_key = ?", [$invoiceId, $scope, $idempotencyKey]);

            return $this->normalize($issued);
        });
    }

    /** @return array{id: string, subscription_id: string, status: 'issued', currency: string, total_minor: int, issued_at: string} */
    private function result(Connection $connection, string $accountId, string $subscriptionId, string $invoiceId): array
    {
        $invoice = $connection->fetchAssociative("SELECT id, subscription_id, status, currency, total_minor, issued_at FROM commercial.invoices WHERE id = ? AND commercial_account_id = ? AND subscription_id = ? AND status = 'issued'", [$invoiceId, $accountId, $subscriptionId]);
        if ($invoice === false) {
            throw new \DomainException('Idempotent invoice result is no longer current.');
        }

        return $this->normalize($invoice);
    }

    /** @param array<string, mixed> $invoice
     * @return array{id: string, subscription_id: string, status: 'issued', currency: string, total_minor: int, issued_at: string}
     */
    private function normalize(array $invoice): array
    {
        if (!is_string($invoice['id']) || !is_string($invoice['subscription_id']) || $invoice['status'] !== 'issued'
            || !is_string($invoice['currency']) || !is_string($invoice['issued_at'])) {
            throw new \LogicException('Issued invoice result is invalid.');
        }

        return [
            'id' => $invoice['id'],
            'subscription_id' => $invoice['subscription_id'],
            'status' => 'issued',
            'currency' => $invoice['currency'],
            'total_minor' => Money::nonNegativeBigInt($invoice['total_minor']),
            'issued_at' => $invoice['issued_at'],
        ];
    }
}
