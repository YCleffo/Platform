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
use Symfony\Component\Security\Core\Exception\AccessDeniedException;
use Symfony\Component\Uid\Uuid;

final readonly class SubmitRefund
{
    public function __construct(private Connection $connection, private RefundSnapshot $snapshots, private RefundProviderGateway $gateway, private ApplyAuthoritativeRefund $applier, private SubmitReceipt $receipts)
    {
    }

    public function submit(string $refundId, string $correlationId): bool
    {
        [$row, $account, $request] = $this->snapshots->load($this->connection, $refundId);
        if ($row['status'] !== 'pending' || $row['last_error_code'] === 'refund_manual_review') {
            return false;
        }
        $reference = $row['provider_refund_id'];
        $originalReference = $reference;
        // Approval is the earliest possible POST for a customer request. Automatic compensations
        // can be submitted immediately. The last error timestamp must never extend this window.
        $create = $reference === null && !ProviderRequestWindow::expired((string) ($row['reviewed_at'] ?? $row['created_at']));
        $first = false;
        try {
            if ($create) {
                // Record the first dispatch before the provider call, including crash-before-response.
                $first = $this->connection->executeStatement("UPDATE commercial.refunds SET last_attempted_at=clock_timestamp()
                    WHERE id=? AND status='pending' AND last_attempted_at IS NULL AND provider_refund_id IS NULL", [$refundId]) === 1;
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
                $this->recordError($refundId, $exception->retryable ? $exception->errorCode : 'refund_manual_review', $originalReference);
            }
            throw $exception;
        } catch (\DomainException|\InvalidArgumentException $exception) {
            $this->recordError($refundId, 'refund_manual_review', $originalReference);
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

    private function verifiedRefund(ProviderAccount $account, RefundProviderRequest $request, string $reference, bool $requireMarker): ProviderRefund
    {
        $provider = $this->gateway->getRefund($account, $reference);
        if ($provider->id !== $reference || ($requireMarker && $provider->localRefundId !== $request->refundId)) {
            throw new \DomainException('Provider refund reference does not match the local request.');
        }
        return $provider;
    }

    public function processAuthoritative(string $refundId, ProviderRefund $provider, string $correlationId): bool
    {
        [, , $request] = $this->snapshots->load($this->connection, $refundId);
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

    private function recordError(string $refundId, string $code, ?string $originalReference, ?string $completedLookup = null): void
    {
        // The provider may have answered a webhook or a review while the list was being read.
        // Attach evidence only to the exact transition that still owns the original reference.
        $this->connection->executeStatement(<<<'SQL'
WITH held AS (
    UPDATE commercial.refunds SET last_attempted_at = clock_timestamp(), last_error_code = ?, updated_at = now()
    WHERE id = ? AND status = 'pending' AND provider_refund_id IS NOT DISTINCT FROM ?
      AND last_error_code IS DISTINCT FROM 'refund_manual_review'
    RETURNING id, commercial_account_id, last_attempted_at, ?::uuid AS lookup_id
)
INSERT INTO commercial.audit_events
    (occurred_at, actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome)
SELECT last_attempted_at, 'system', commercial_account_id, 'refund.lookup.marker_not_found', 'refund', id, lookup_id, 'success'
FROM held WHERE lookup_id IS NOT NULL
SQL, [$code, $refundId, $originalReference, $completedLookup]);
    }

    private function cancelDefinitive(string $refundId, string $code, string $correlationId): void
    {
        $this->connection->transactional(function (Connection $connection) use ($refundId, $code, $correlationId): void {
            $row = $connection->fetchAssociative('SELECT id, payment_id, commercial_account_id, status, provider_refund_id FROM commercial.refunds WHERE id = ? FOR UPDATE', [$refundId]);
            if ($row === false || $row['status'] !== 'pending' || $row['provider_refund_id'] !== null) {
                return;
            }
            $connection->executeStatement("UPDATE commercial.refunds SET status = 'canceled', completed_at = now(), last_attempted_at = clock_timestamp(), last_error_code = ?, updated_at = now() WHERE id = ?", [$code, $refundId]);
            $connection->executeStatement("INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, correlation_id, outcome, metadata) VALUES ('system', ?, 'refund.canceled', 'refund', ?, ?, 'failure', jsonb_build_object('failure_code', ?::text))", [$row['commercial_account_id'], $refundId, $correlationId, $code]);
            $connection->executeStatement("INSERT INTO commercial.outbox_events (event_type, aggregate_type, aggregate_id, payload) VALUES ('refund.canceled', 'refund', ?, jsonb_build_object('refund_id', ?::text, 'payment_id', ?::text, 'status', 'canceled'))", [$refundId, $refundId, $row['payment_id']]);
        });
    }
}
