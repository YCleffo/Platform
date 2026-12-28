<?php

declare(strict_types=1);

namespace ControlPlane\Refund\Application;

use ControlPlane\Billing\Authorization\FinancialOperator;
use ControlPlane\Fiscalization\Application\SubmitReceipt;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderAccount;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Payment\Provider\ProviderRequestWindow;
use ControlPlane\Payment\Provider\RefundLookup;
use ControlPlane\Payment\Provider\RefundProviderGateway;
use ControlPlane\Payment\Provider\RefundProviderRequest;
use ControlPlane\Shared\Domain\IdentifierPolicy;
use Doctrine\DBAL\Connection;
use Doctrine\DBAL\ParameterType;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class SubmitRefund
{
    public function __construct(private Connection $connection, private RefundSnapshot $snapshots, private RefundProviderGateway $gateway, private ApplyAuthoritativeRefund $applier, private SubmitReceipt $receipts)
    {
    }

    public function submit(string $refundId, string $correlationId): bool
    {
        // A second worker must not conclude that a refund is absent while a POST is in flight.
        // A session lock leaves the payment and refund available for authoritative webhooks.
        $key = 'refund-submission:' . Uuid::fromString($refundId)->toRfc4122();
        if (!in_array($this->connection->fetchOne('SELECT pg_try_advisory_lock(hashtextextended(?, 0))', [$key]), [true, 't', '1', 1], true)) {
            return false;
        }
        try {
            return $this->submitLocked($refundId, $correlationId);
        } finally {
            $this->connection->fetchOne('SELECT pg_advisory_unlock(hashtextextended(?, 0))', [$key]);
        }
    }

    private function submitLocked(string $refundId, string $correlationId): bool
    {
        [$row, $account, $request] = $this->snapshots->load($this->connection, $refundId);
        if ($row['status'] !== 'pending' || $row['last_error_code'] === 'refund_manual_review') {
            return false;
        }
        $reference = $row['provider_refund_id'];
        $originalReference = $reference;
        // Approval is the earliest possible POST for a customer request. Automatic compensations
        // can be submitted immediately. The last error timestamp must never extend this window.
        $windowStart = (string) ($row['reviewed_at'] ?? $row['created_at']);
        $create = $reference === null && !ProviderRequestWindow::expired($windowStart);
        $first = false;
        $dispatchPending = $create;
        try {
            if ($create) {
                if ($this->connection->fetchOne('SELECT 1 FROM commercial.refunds WHERE payment_id=? AND last_error_code=? LIMIT 1',
                    [$row['payment_id'], RefundHistory::MISSING]) !== false) {
                    // A late result for a released reservation must not become a second payout.
                    $history = RefundHistory::read($this->gateway, $account, $request, (int) $row['merchant_revision']);
                    $conflict = $this->checkClosedRefunds($account, (string) $row['payment_id'], $history->entries, $correlationId);
                    $accepted = $history->accepted();
                    if ($accepted !== null) {
                        // Recover an existing provider operation even if an earlier payout is disputed.
                        return $this->settle($accepted, $request, $correlationId);
                    }
                    if ($conflict !== null) throw $conflict;
                    $history->assertAbsent($this->connection, (string) $row['payment_id']);
                }
                // Recheck after the transaction as even its commit can cross the deadline.
                $dispatch = $this->recordDispatch($refundId);
                if ($dispatch === false || ProviderRequestWindow::expired($windowStart, new \DateTimeImmutable())) {
                    return false;
                }
                $dispatchPending = false;
                $first = (bool) $dispatch['first_dispatch'];
                $provider = $this->gateway->createRefund($account, $request);
            } else {
                $lookup = $reference === null;
                $searched = $lookup && $this->gateway instanceof RefundLookup;
                if ($searched) {
                    $reference = $this->gateway->findRefund($account, $request);
                }
                if (!is_string($reference)) {
                    $this->recordError($refundId, 'refund_manual_review', $originalReference, $searched ? $correlationId : null);
                    return false;
                }
                $provider = $this->verifiedRefund($account, $request, $reference, $lookup);
            }
            return $this->settle($provider, $request, $correlationId);
        } catch (PaymentProviderException $exception) {
            if ($first && !$exception->retryable) {
                $this->cancelDefinitive($refundId, $exception->errorCode, $correlationId);
            } else {
                // A rejection on GET or a replay cannot prove that the original refund failed.
                $this->recordError($refundId, $exception->retryable ? $exception->errorCode : 'refund_manual_review', $originalReference, dispatchPending: $dispatchPending);
            }
            throw $exception;
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->recordError($refundId, 'refund_manual_review', $originalReference, dispatchPending: $dispatchPending);
            throw $exception;
        }
    }

    /** @return array{id:string,status:string} */
    public function review(string $actorId, string $refundId, string $reference, string $correlationId): array
    {
        if (!Uuid::isValid($refundId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid refund review identifier.');
        }
        if (!FinancialOperator::isAuthorized($this->connection, $actorId)) {
            throw new AccessDeniedException('Active financial operator authorization required.');
        }
        $reference = IdentifierPolicy::opaqueKey($reference);
        [$row, $account, $request] = $this->snapshots->load($this->connection, $refundId);
        if ($row['provider_refund_id'] !== null && $row['provider_refund_id'] !== $reference) {
            throw new \DomainException('Provider refund reference does not match local state.');
        }
        if ($row['last_error_code'] !== 'refund_manual_review') {
            if ($row['provider_refund_id'] === $reference) {
                return ['id' => $request->refundId, 'status' => (string) $row['status']];
            }
            throw new \DomainException('Refund is not awaiting reconciliation.');
        }
        $provider = $this->verifiedRefund($account, $request, $reference, $row['provider_refund_id'] === null);
        $this->settle($provider, $request, $correlationId, $actorId);
        return ['id' => $request->refundId, 'status' => $provider->status];
    }

    /** @return array{id:string,status:string} */
    public function closeMissing(string $actorId, string $refundId, string $correlationId): array
    {
        if (!Uuid::isValid($actorId) || !Uuid::isValid($refundId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid refund review identifier.');
        }
        $snapshot = $this->connection->transactional(function (Connection $db) use ($actorId, $refundId, $correlationId): ?array {
            $snapshot = $this->missingCandidate($db, $actorId, $refundId);
            if ($snapshot !== null) {
                $db->executeStatement("INSERT INTO commercial.audit_events
                    (actor_type,actor_id,commercial_account_id,action,resource_type,resource_id,correlation_id,outcome)
                    VALUES ('control_user',?,?,'refund.absence_check_requested','refund',?,?,'success')",
                    [$actorId, $snapshot[0]['commercial_account_id'], $refundId, $correlationId]);
            }
            return $snapshot;
        });
        $result = ['id' => strtolower($refundId), 'status' => 'canceled'];
        if ($snapshot === null) {
            return $result;
        }

        // Never hold the payment, refund or grant locks across the provider request.
        [$row] = $snapshot;
        $history = $this->checkHistory($snapshot, $correlationId);
        $this->connection->transactional(function (Connection $db) use ($actorId, $refundId, $correlationId, $row, $history): void {
            $history->lockPayment($db, (string) $row['commercial_account_id'], (string) $row['payment_id']);
            $db->executeQuery('SELECT id FROM commercial.refunds WHERE id=? FOR UPDATE', [$refundId]);
            $current = $this->missingCandidate($db, $actorId, $refundId);
            if ($current === null) {
                return;
            }
            $history->assertCurrent($current[1], $current[2], (int) $current[0]['merchant_revision']);
            $history->assertAbsent($db, (string) $row['payment_id']);
            $this->cancelDefinitive($refundId, RefundHistory::MISSING, $correlationId, $actorId);
        });
        return $result;
    }

    /** Read outside the attestation transaction so newly discovered payouts survive a refused decision. */
    public function compensationHistory(string $changeId, string $correlationId): ?RefundHistory
    {
        $id = $this->canceledCompensation($this->connection, $changeId);
        return $id === null ? null : $this->checkHistory($this->snapshots->load($this->connection, $id), $correlationId);
    }

    /** The caller holds the change and payment locks. A new or changed reservation requires another check. */
    public function assertCompensationHistory(Connection $db, string $changeId, string $accountId, string $paymentId, ?RefundHistory $history): void
    {
        $id = $this->canceledCompensation($db, $changeId);
        if ($id === null && $history === null) return;
        if ($id === null || $history === null) {
            throw new \DomainException('Provider compensation history requires a fresh check.');
        }
        $history->lockPayment($db, $accountId, $paymentId);
        [$row, $merchant, $request] = $this->snapshots->load($db, $id);
        $history->assertCurrent($merchant, $request, (int) $row['merchant_revision']);
        $history->assertComplete($db, $paymentId);
    }

    private function canceledCompensation(Connection $db, string $changeId): ?string
    {
        $planChange = ReserveUnappliedPlanChangeRefund::PLAN_CHANGE_ID;
        $ids = $db->fetchFirstColumn(<<<SQL
SELECT r.id FROM commercial.subscription_plan_changes change
JOIN commercial.payments payment ON payment.invoice_id=change.invoice_id
JOIN commercial.refunds r ON r.payment_id=payment.id
WHERE change.id=? AND change.status='paid_unapplied' AND change.compensation_status='recovery_required'
  AND r.status='canceled' AND $planChange=change.id
SQL, [$changeId]);
        if (count($ids) > 1) throw new \DomainException('Several provider compensations match the plan change.');
        return $ids[0] ?? null;
    }

    /** @param array{array<string,mixed>,ProviderAccount,RefundProviderRequest} $snapshot */
    private function checkHistory(array $snapshot, string $correlationId): RefundHistory
    {
        [$row, $account, $request] = $snapshot;
        $history = RefundHistory::read($this->gateway, $account, $request, (int) $row['merchant_revision']);
        $conflict = $this->checkClosedRefunds($account, (string) $row['payment_id'], $history->entries, $correlationId);
        if ($conflict !== null) throw $conflict;
        return $history;
    }

    /** @param list<ProviderRefund> $history */
    private function checkClosedRefunds(ProviderAccount $merchant, string $paymentId, array $history, string $correlationId): ?LateRefundConflict
    {
        if ($history === []) return null;
        $conflict = null;
        $closed = [];
        foreach ($this->connection->fetchAllAssociative(<<<'SQL'
SELECT r.id, e.provider_refund_id AS observed, s.provider_refund_id AS settled
FROM commercial.refunds r LEFT JOIN commercial.refund_late_conflicts e ON e.refund_id=r.id
LEFT JOIN commercial.refunds s ON s.settles_refund_id=r.id
WHERE r.payment_id=? AND r.status='canceled' AND r.last_error_code=?
SQL, [$paymentId, RefundHistory::MISSING]) as $row) {
            $closed[$row['id']][(string) $row['observed']] = true;
            $closed[$row['id']][(string) $row['settled']] = true;
        }
        foreach ($history as $item) {
            if ($item->status !== 'succeeded' || !isset($closed[$item->localRefundId]) || isset($closed[$item->localRefundId][$item->id])) {
                continue;
            }
            // A missing webhook must not leave the operator with only an unexplained list mismatch.
            $confirmed = $this->gateway->getRefund($merchant, $item->id);
            if ($confirmed != $item) {
                throw new \DomainException('The provider refund list and the individual refund do not match.');
            }
            try {
                $this->processAuthoritative($merchant, $confirmed, $correlationId);
            } catch (LateRefundConflict $recorded) {
                // Finish observing the list. The operator needs every disputed marker, even without webhooks.
                $conflict = $recorded;
            }
        }
        return $conflict;
    }

    /** @return array{id:string,status:string} */
    public function resolveLate(string $actorId, string $refundId, string $correlationId): array
    {
        if (!Uuid::isValid($actorId) || !Uuid::isValid($refundId) || !Uuid::isValid($correlationId)) {
            throw new \InvalidArgumentException('Invalid refund review identifier.');
        }
        [$row, $account, $request] = $this->independentReview($this->connection, $actorId, $refundId, false);
        if (is_string($row['late_settlement']) && !$row['late_provider_conflict']) {
            return ['id' => $row['late_settlement'], 'status' => 'succeeded'];
        }
        if (!$row['late_provider_conflict'] || $row['late_settlement'] !== null) {
            throw new \DomainException('Refund is not awaiting a late settlement.');
        }

        // The list proves completeness. A fresh GET must independently confirm the exact item.
        $history = RefundHistory::read($this->gateway, $account, $request, (int) $row['merchant_revision']);
        $conflict = $this->checkClosedRefunds($account, (string) $row['payment_id'], $history->otherRefunds(), $correlationId);
        if ($conflict !== null) throw $conflict;
        $accepted = $history->accepted();
        if ($accepted === null || $accepted->status !== 'succeeded' || $accepted->completedAt === null
            || $accepted != $this->verifiedRefund($account, $request, $accepted->id, true)) {
            throw new \DomainException('No unique confirmed provider settlement.');
        }
        $id = $this->connection->transactional(function (Connection $db) use ($actorId, $refundId, $correlationId, $row, $request, $accepted, $history): string {
            $payment = $history->lockPayment($db, (string) $row['commercial_account_id'], (string) $row['payment_id']);
            $db->executeQuery('SELECT id FROM commercial.refunds WHERE id=? FOR UPDATE', [$refundId]);
            [$current, $merchant, $snapshot] = $this->independentReview($db, $actorId, $refundId, true);
            if (is_string($current['late_settlement']) && !$current['late_provider_conflict']) {
                return $current['late_settlement'];
            }
            $history->assertCurrent($merchant, $snapshot, (int) $current['merchant_revision']);
            if (!$current['late_provider_conflict'] || $current['late_settlement'] !== null
                || $db->fetchOne('SELECT 1 FROM commercial.refund_late_conflicts WHERE refund_id=? AND provider_refund_id<>?', [$refundId, $accepted->id]) !== false) {
                throw new \DomainException('The original merchant or provider evidence does not match.');
            }
            $history->assertOthersMatch($db, (string) $payment['id']);
            RefundAvailability::assertLateSettlement($db, $payment, $refundId, $request->amountMinor);
            return $this->applier->recordLateSettlement($request, $accepted, $actorId, $correlationId);
        });
        return ['id' => $id, 'status' => 'succeeded'];
    }

    /** @return array{array<string,mixed>,ProviderAccount,RefundProviderRequest} */
    private function independentReview(Connection $db, string $actorId, string $refundId, bool $lock): array
    {
        if (!FinancialOperator::isAuthorized($db, $actorId, lock: $lock)) {
            throw new AccessDeniedException('Active financial operator authorization required.');
        }
        $snapshot = $this->snapshots->load($db, $refundId);
        $row = $snapshot[0];
        if ($row['requested_by'] === strtolower($actorId)) {
            throw new AccessDeniedException('Independent financial review required.');
        }
        return $snapshot;
    }

    /** @return array{array<string,mixed>,ProviderAccount,RefundProviderRequest}|null Null on an idempotent replay. */
    private function missingCandidate(Connection $db, string $actorId, string $refundId): ?array
    {
        $snapshot = $this->independentReview($db, $actorId, $refundId, true);
        $row = $snapshot[0];
        if ($row['status'] === 'canceled' && $row['last_error_code'] === RefundHistory::MISSING) {
            return null;
        }
        if ($row['status'] !== 'pending' || !ReviewRefund::canCloseMissing($row, $actorId)) {
            throw new \DomainException('Refund is not eligible for an absence check.');
        }
        return $snapshot;
    }

    private function verifiedRefund(ProviderAccount $account, RefundProviderRequest $request, string $reference, bool $requireMarker): ProviderRefund
    {
        $provider = $this->gateway->getRefund($account, $reference);
        if ($provider->id !== $reference || ($requireMarker && $provider->localRefundId !== $request->refundId)) {
            throw new \DomainException('Provider refund reference does not match the local request.');
        }
        return $provider;
    }

    public function processAuthoritative(ProviderAccount $merchant, ProviderRefund $provider, string $correlationId): bool
    {
        $refundId = $provider->localRefundId ?? RefundSnapshot::boundId($this->connection, $merchant->id, $provider->id);
        if ($refundId === null) {
            throw new \DomainException('Provider refund cannot be linked to local state.');
        }
        [, $original, $request] = $this->snapshots->load($this->connection, $refundId);
        if ($original->id !== $merchant->id) {
            throw new \DomainException('Provider refund does not match the original merchant.');
        }
        return $this->settle($provider, $request, $correlationId);
    }

    private function settle(ProviderRefund $provider, RefundProviderRequest $request, string $correlationId, ?string $reviewer = null): bool
    {
        $refundId = $request->refundId;
        if ($provider->localRefundId !== null && strtolower($provider->localRefundId) !== strtolower($refundId)) {
            throw new \DomainException('Provider refund metadata does not match local state.');
        }
        $changed = $this->applier->apply($refundId, $provider, $request, $correlationId, $reviewer);
        if ($provider->status === 'succeeded') {
            try {
                $this->receipts->submitForRefund($refundId, $correlationId);
            } catch (PaymentProviderException|\DomainException) {
                // Refund settlement is already committed.
            }
        }

        return $changed;
    }

    /** @return array<string,mixed>|false */
    private function recordDispatch(string $refundId): array|false
    {
        return $this->connection->transactional(static function (Connection $db) use ($refundId): array|false {
            RefundAvailability::lockPayment($db, $refundId);
            $row = $db->fetchAssociative(<<<'SQL'
SELECT payment_id, COALESCE(reviewed_at, created_at) AS window_start, last_attempted_at IS NULL AS first_dispatch
FROM commercial.refunds WHERE id=? AND status='pending' AND provider_refund_id IS NULL
    AND last_error_code IS DISTINCT FROM 'refund_manual_review' FOR UPDATE
SQL, [$refundId]);
            if ($row === false || ProviderRequestWindow::expired((string) $row['window_start'])) {
                return false;
            }
            if (ReviewRefund::hasOpenConflict($db, (string) $row['payment_id'])) {
                throw new \DomainException('The payment has an unresolved late refund.');
            }
            // Commit the latest dispatch before the POST, including a crash before any response.
            $db->executeStatement(<<<'SQL'
WITH dispatch AS (SELECT clock_timestamp() AS sent_at)
UPDATE commercial.refunds SET last_attempted_at=sent_at,
    missing_check_after=GREATEST(missing_check_after, sent_at + ? * interval '1 second')
FROM dispatch WHERE id=?
SQL, [ProviderRequestWindow::SECONDS, $refundId], [ParameterType::INTEGER]);
            return $row;
        });
    }

    private function recordError(string $refundId, string $code, ?string $originalReference, ?string $completedLookup = null, bool $dispatchPending = false): void
    {
        // The provider may have answered a webhook or a review while the list was being read.
        // Attach evidence only to the exact transition that still owns the original reference.
        // A failed check before the POST must not be mistaken for a dispatched refund.
        // Queue progress uses wall time even when multiple batches share a transaction.
        $this->connection->transactional(static function (Connection $db) use ($refundId, $code, $originalReference, $completedLookup, $dispatchPending): void {
            RefundAvailability::lockPayment($db, $refundId);
            $db->executeStatement(<<<'SQL'
WITH held AS (
    UPDATE commercial.refunds SET last_attempted_at = CASE WHEN ? THEN last_attempted_at ELSE clock_timestamp() END,
        last_error_code = ?, updated_at = clock_timestamp()
    WHERE id = ? AND status = 'pending' AND provider_refund_id IS NOT DISTINCT FROM ?
      AND last_error_code IS DISTINCT FROM 'refund_manual_review'
    RETURNING id, commercial_account_id, last_attempted_at, ?::uuid AS lookup_id
)
INSERT INTO commercial.audit_events
    (occurred_at, actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome)
SELECT last_attempted_at, 'system', commercial_account_id, 'refund.lookup.marker_not_found', 'refund', id, lookup_id, 'success'
FROM held WHERE lookup_id IS NOT NULL
SQL, [$dispatchPending, $code, $refundId, $originalReference, $completedLookup], [ParameterType::BOOLEAN]);
        });
    }

    private function cancelDefinitive(string $refundId, string $code, string $correlationId, ?string $actorId = null): void
    {
        $this->connection->transactional(function (Connection $connection) use ($refundId, $code, $correlationId, $actorId): void {
            RefundAvailability::lockPayment($connection, $refundId);
            $row = $connection->fetchAssociative('SELECT id, payment_id, commercial_account_id, status, provider_refund_id FROM commercial.refunds WHERE id = ? FOR UPDATE', [$refundId]);
            if ($row === false || $row['status'] !== 'pending' || $row['provider_refund_id'] !== null) {
                return;
            }
            $connection->executeStatement("UPDATE commercial.refunds SET status = 'canceled', completed_at = now(), last_attempted_at = clock_timestamp(), last_error_code = ?, updated_at = now() WHERE id = ?", [$code, $refundId]);
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, actor_id, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome, metadata) VALUES (?, ?, ?, 'refund.canceled', 'refund', ?, ?, ?, jsonb_build_object('failure_code', ?::text))", [$actorId === null ? 'system' : 'control_user', $actorId, $row['commercial_account_id'], $refundId, $correlationId, $actorId === null ? 'failure' : 'success', $code]);
            $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('refund.canceled', 'refund', ?, jsonb_build_object('refund_id', ?::text, 'payment_id', ?::text, 'status', 'canceled'))", [$refundId, $refundId, $row['payment_id']]);
        });
    }
}
