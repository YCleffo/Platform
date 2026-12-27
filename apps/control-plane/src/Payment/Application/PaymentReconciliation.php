<?php

declare(strict_types=1);

namespace ControlPlane\Payment\Application;

use ControlPlane\Payment\Provider\PaymentAttemptLookup;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\PaymentProviderGateway;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use Doctrine\DBAL\Connection;

final class PaymentReconciliation
{
    public static function uncertain(Connection $db, string $attemptId): void
    {
        $db->executeStatement("UPDATE commercial.payment_attempts SET reconciliation_status='pending_reconciliation'
            WHERE id=? AND status='pending' AND provider_payment_id IS NULL AND reconciliation_status IS NULL", [$attemptId]);
    }

    /**
     * One page per scheduled check. Do not bind the first match until uniqueness is known.
     * @param array<string,mixed> $attempt
     */
    public static function discover(Connection $db, PaymentProviderGateway $gateway, ProviderAccount $account, array $attempt): ?string
    {
        $id = $attempt['attempt_id'];
        $cursor = $attempt['lookup_cursor'];
        $match = $attempt['lookup_match'];
        $created = new \DateTimeImmutable($attempt['created_at']);
        $expired = ProviderRequestWindow::expired($attempt['created_at']);
        self::uncertain($db, $id);
        try {
            if (!$gateway instanceof PaymentAttemptLookup) {
                throw new \DomainException('Provider lookup is unavailable.');
            }
            $page = $gateway->lookupAttempts($account, $id, $created, $cursor);
        } catch (PaymentProviderException|\DomainException $error) {
            // A temporary failure says nothing about the payment, however old the attempt is.
            if ($error instanceof \DomainException || ($expired && !$error->retryable)) {
                self::review($db, $id);
            }
            throw $error;
        }
        $ids = array_values(array_unique([...($match === null ? [] : [$match]), ...$page['ids']]));
        if (count($ids) > 1 || ($page['cursor'] === null && $ids === [] && $expired)) {
            self::review($db, $id);
            return null;
        }
        if ($page['cursor'] === null && $ids !== []) {
            return $ids[0];
        }
        $db->executeStatement("UPDATE commercial.payment_attempts SET lookup_cursor=?,lookup_match=?
            WHERE id=? AND status='pending' AND provider_payment_id IS NULL AND reconciliation_status='pending_reconciliation'
              AND lookup_cursor IS NOT DISTINCT FROM CAST(? AS text)", [$page['cursor'], $ids[0] ?? null, $id, $cursor]);
        return null;
    }

    public static function review(Connection $db, string $id): void
    {
        $db->executeStatement("UPDATE commercial.payment_attempts SET reconciliation_status='manual_review',lookup_cursor=NULL,lookup_match=NULL
            WHERE id=? AND status='pending' AND provider_payment_id IS NULL", [$id]);
    }
}
