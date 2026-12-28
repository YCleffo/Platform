<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Domain\Money;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use Doctrine\DBAL\Connection;

final readonly class RefundSnapshot
{
    public static function boundId(Connection $db, string $merchantId, string $reference): ?string
    {
        $id = $db->fetchOne('SELECT id FROM commercial.refunds WHERE provider_account_id=? AND provider_refund_id=?', [$merchantId, $reference]);
        return is_string($id) ? $id : null;
    }

    /** @return array{array<string, mixed>, ProviderAccount, RefundProviderRequest} */
    public function load(Connection $connection, string $refundId): array
    {
        $changeId = ReserveUnappliedPlanChangeRefund::PLAN_CHANGE_ID;
        $open = ReviewRefund::OPEN_LATE_CONFLICT;
        $row = $connection->fetchAssociative(<<<SQL
SELECT r.*, $changeId AS plan_change_id, pa.provider_payment_id, ppa.provider_code, ppa.external_account_id, ppa.secret_ref, ppa.receipt_mode,
       ($open) AS late_provider_conflict,
       (SELECT s.id FROM commercial.refunds s WHERE s.settles_refund_id=r.id AND s.status='succeeded') AS late_settlement,
       ppa.receipt_vat_code, ppa.receipt_payment_subject, ppa.receipt_payment_mode, ppa.tax_system_code, ppa.enabled_methods,
       ppa.revision AS merchant_revision, ppa.test_mode
FROM commercial.refunds r
JOIN commercial.payment_attempts pa ON pa.payment_id = r.payment_id AND pa.provider_account_id = r.provider_account_id AND pa.status = 'succeeded'
JOIN commercial.payment_provider_accounts ppa ON ppa.id = r.provider_account_id
WHERE r.id = ? AND (r.review_status IS NULL OR r.review_status='approved')
SQL, [$refundId]);
        if ($row === false || !is_string($row['provider_payment_id'])) {
            throw new \DomainException('Refund was not found.');
        }
        $account = ProviderAccountLocator::fromRow($row);
        $request = new RefundProviderRequest((string) $row['provider_request_key'], $row['provider_payment_id'], Money::nonNegativeBigInt($row['amount_minor']), (string) $row['currency'], (string) $row['id']);

        return [$row, $account, $request];
    }
}
