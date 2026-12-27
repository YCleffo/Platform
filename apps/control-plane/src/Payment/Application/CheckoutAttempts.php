<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Payment\Provider\ProviderRequestWindow;
use Doctrine\DBAL\Connection;

final class CheckoutAttempts
{
    /** @return list<array<string, mixed>> */
    public static function forPayment(Connection $db, string $paymentId, ?string $lockAttempt = null): array
    {
        $query = <<<'SQL'
SELECT a.*, p.provider_code, p.status AS shop_status, p.legal_publication_id,
       c.publication_id, c.control_user_id AS accepted_by, c.recurring_accepted_at
FROM commercial.payment_attempts a
JOIN commercial.payment_provider_accounts p ON p.id = a.provider_account_id
LEFT JOIN commercial.checkout_acceptances c ON c.payment_attempt_id = a.id
WHERE a.payment_id = ?
SQL;
        if ($lockAttempt !== null) {
            return $db->fetchAllAssociative($query . ' AND a.id = ? FOR UPDATE OF a', [$paymentId, $lockAttempt]);
        }

        return $db->fetchAllAssociative($query . ' ORDER BY a.created_at, a.id', [$paymentId]);
    }

    /** @param array<string, mixed> $attempt */
    public static function resumeUntil(array $attempt, string $paymentStatus, string $userId): ?string
    {
        if ($paymentStatus !== 'pending' || $attempt['status'] !== 'pending'
            || $attempt['reconciliation_status'] !== 'pending_reconciliation'
            || $attempt['provider_code'] !== 'yookassa' || $attempt['shop_status'] !== 'active'
            || $attempt['renewal_method_id'] !== null || $attempt['save_payment_method'] === null
            || $attempt['provider_payment_id'] !== null || $attempt['observed_provider_payment_id'] !== null
            || $attempt['lookup_match'] !== null || $attempt['publication_id'] !== $attempt['legal_publication_id']
            || ($attempt['publication_id'] !== null && ($attempt['accepted_by'] !== strtolower($userId)
                || ((bool) $attempt['save_payment_method'] && $attempt['recurring_accepted_at'] === null)))
            || ProviderRequestWindow::expired($attempt['created_at'])) {
            return null;
        }

        return gmdate(DATE_ATOM, ProviderRequestWindow::deadline($attempt['created_at']));
    }
}
