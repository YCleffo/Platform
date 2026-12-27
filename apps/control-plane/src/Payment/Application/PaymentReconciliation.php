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
    /** The caller waits for this search. A longer list is left to the scheduler. */
    private const INLINE_SEARCH_PAGES = 10;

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
            self::lookupFailed($db, $id, $error, $attempt['created_at']);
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
            WHERE id=? AND status='pending' AND provider_payment_id IS NULL AND observed_provider_payment_id IS NULL AND reconciliation_status='pending_reconciliation'
              AND lookup_cursor IS NOT DISTINCT FROM CAST(? AS text)", [$page['cursor'], $ids[0] ?? null, $id, $cursor]);
        return null;
    }

    /**
     * Reads every page from the start: the only matching payment, or null when the provider has none.
     *
     * @throws \DomainException when the answer is ambiguous or incomplete
     */
    public static function search(PaymentProviderGateway $gateway, ProviderAccount $account, string $attemptId, string $createdAt, int $maxPages): ?string
    {
        if (!$gateway instanceof PaymentAttemptLookup) {
            throw new \DomainException('Provider lookup is unavailable.');
        }
        $ids = [];
        $cursor = null;
        for ($i = 0; $i < $maxPages; ++$i) {
            $page = $gateway->lookupAttempts($account, $attemptId, new \DateTimeImmutable($createdAt), $cursor);
            $ids = array_values(array_unique([...$ids, ...$page['ids']]));
            if (count($ids) > 1) {
                throw new \DomainException('Several provider payments match this attempt.');
            }
            $cursor = $page['cursor'];
            if ($cursor === null) {
                return $ids[0] ?? null;
            }
        }
        throw new \DomainException('Provider search did not finish.');
    }

    /** A rejected repeat says nothing about the first request when its result is unknown. */
    public static function rejectionIsFinal(Connection $db, PaymentProviderGateway $gateway, ProviderAccount $account, string $attemptId): bool
    {
        $attempt = $db->fetchAssociative("SELECT reconciliation_status, created_at FROM commercial.payment_attempts WHERE id=? AND status='pending' AND provider_payment_id IS NULL AND observed_provider_payment_id IS NULL", [$attemptId]);
        if ($attempt === false) {
            return false;
        }
        if ($attempt['reconciliation_status'] === null) {
            return true;
        }
        try {
            return self::search($gateway, $account, $attemptId, (string) $attempt['created_at'], self::INLINE_SEARCH_PAGES) === null;
        } catch (PaymentProviderException|\DomainException) {
            return false;
        }
    }

    public static function lookupFailed(Connection $db, string $id, PaymentProviderException|\DomainException $error, string $createdAt, ?string $observedReference = null): void
    {
        // A temporary failure says nothing about the payment, however old the attempt is.
        if ($error instanceof \DomainException || (!$error->retryable && ProviderRequestWindow::expired($createdAt))) {
            self::review($db, $id, $observedReference);
        }
    }

    private static function review(Connection $db, string $id, ?string $observedReference = null): void
    {
        // A late page must not suppress a newer reference verified by a webhook.
        $db->executeStatement("UPDATE commercial.payment_attempts SET reconciliation_status='manual_review',lookup_cursor=NULL,lookup_match=NULL
            WHERE id=? AND status='pending' AND provider_payment_id IS NULL
              AND observed_provider_payment_id IS NOT DISTINCT FROM CAST(? AS text)", [$id, $observedReference]);
    }
}
