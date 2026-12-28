<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Refund\Application\ReconcileRefunds;
use ControlPlane\Refund\Application\ReviewRefund;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class RefundReviewTest extends RefundTestCase
{
    public function testOnlyAnExplicitPublicRejectionReasonCanReachTheRequester(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-reason');
        $items = [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]];
        $request = fn () => $this->refundCreator()->create($owner, $account, $payment, $items, 'review-reason', $this->uuid());
        $id = $request()['id'];
        $actor = $this->integrationOperator('payment')->id();
        $review = new ReviewRefund($this->connection);
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.refunds SET customer_rejection_reason='forged' WHERE id=?", [$id]));
        foreach ([[true, 'Reason'], [false, ' '], [false, "\u{00a0}"], [false, "A\nB"], [false, str_repeat('я', 501)]] as [$approve, $invalid]) {
            try {
                $review->decide($actor, $id, $approve, $this->uuid(), $invalid);
                self::fail('Only valid public explanations on rejections are allowed.');
            } catch (\InvalidArgumentException) {
                self::assertSame('requested', $request()['review_status']);
            }
        }
        $reason = 'Объяснение для клиента <b>тест</b>';
        $result = $review->decide($actor, $id, false, $this->uuid(), " $reason ");
        self::assertSame($result, $review->decide($actor, $id, false, $this->uuid(), $reason));
        foreach ([$request(), $this->refundReader()->one($owner, $account, $id), $this->refundReader()->forPayment($owner, $account, $payment)[0]] as $row) {
            self::assertSame($reason, $row['customer_rejection_reason']);
            self::assertArrayNotHasKey('last_error_code', $row);
            self::assertArrayNotHasKey('reviewed_by', $row);
        }
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action='refund.rejected' AND resource_id=?", [$id]));
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id=? AND payload::text LIKE ?", [$id, "%$reason%"]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('UPDATE commercial.refunds SET customer_rejection_reason=NULL WHERE id=?', [$id]));
        $this->expectException(\DomainException::class);
        $review->decide($actor, $id, false, $this->uuid(), 'Another reason');
    }

    public function testFullRequestCannotReachTheProviderOrSettleBeforeIndependentApproval(): void
    {
        [$owner, $account, $payment, , $line, , $reference] = $this->succeededRefundablePayment('review-approval');
        $items = [['invoice_line_id' => $line, 'quantity' => 2, 'unit_amount_minor' => 1000]];
        $request = $this->refundCreator()->create($owner, $account, $payment, $items, 'review-approval', $this->uuid());
        $id = $request['id'];
        $gateway = new FakeRefundProviderGateway();
        $worker = $this->refundSubmission($gateway);
        $queue = new ReconcileRefunds($this->connection, $worker);
        $queue->reconcile(1000, $this->uuid());
        self::assertNull($this->refundReader()->one($owner, $account, $id)['provider_refund_id']);
        self::assertSame('requested', $this->refundReader()->forPayment($owner, $account, $payment)[0]['review_status']);
        self::assertSame(0, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        $provider = new ProviderRefund('external', $reference, 'succeeded', 2000, 'RUB', new \DateTimeImmutable(), $id);
        foreach ([fn () => $worker->submit($id, $this->uuid()), fn () => $worker->processAuthoritative($this->refundMerchant($id), $provider, $this->uuid())] as $operation) {
            try {
                $operation();
                self::fail('An unapproved request cannot be submitted or settled.');
            } catch (\DomainException) {
                self::assertNull($this->refundReader()->one($owner, $account, $id)['provider_refund_id']);
            }
        }
        self::assertNotContains($id, array_column(array_column($gateway->createCalls, 1), 'refundId'));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.refunds SET provider_refund_id='invalid' WHERE id=?", [$id]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('UPDATE commercial.refunds SET review_status=NULL, requested_by=NULL WHERE id=?', [$id]));

        $review = new ReviewRefund($this->connection);
        $actor = $this->integrationOperator('payment')->id();
        $decision = $review->decide($actor, $id, true, $this->uuid());
        self::assertSame(['id' => $id, 'review_status' => 'approved'], $decision);
        self::assertSame($decision, $review->decide($actor, $id, true, $this->uuid()));
        self::assertSame('approved', $this->refundCreator()->create($owner, $account, $payment, $items, 'review-approval', $this->uuid())['review_status']);
        self::assertSame(1, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='refund.created' AND aggregate_id=?", [$id]));
        $queue->reconcile(1000, $this->uuid());
        $queue->reconcile(1000, $this->uuid());
        self::assertSame(1, array_count_values(array_column(array_column($gateway->createCalls, 1), 'refundId'))[$id]);
        $this->expectException(\DomainException::class);
        $review->decide($actor, $id, false, $this->uuid());
    }

    public function testRequesterAndRevokedOperatorCannotApproveAndRejectionReleasesTheBalance(): void
    {
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('review-rejection');
        $items = [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]];
        $id = $this->refundCreator()->create($owner, $account, $payment, $items, 'review-rejection', $this->uuid())['id'];
        $review = new ReviewRefund($this->connection);
        $revoked = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement("INSERT INTO commercial.financial_operators (control_user_id,authorization_reference) VALUES (?, 'urn:test:owner')", [$owner]);
        $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$revoked]);
        foreach ([$owner, $revoked, $this->user()] as $actor) {
            try {
                $review->decide($actor, $id, true, $this->uuid());
                self::fail('Missing independent finance authorization.');
            } catch (AccessDeniedException) {
                self::assertSame('requested', $this->refundReader()->one($owner, $account, $id)['review_status']);
            }
        }
        $operator = $this->integrationOperator('payment')->id();
        $decision = $review->decide($operator, $id, false, $this->uuid());
        self::assertSame(['id' => $id, 'review_status' => 'rejected'], $decision);
        self::assertSame($decision, $review->decide($operator, $id, false, $this->uuid()));
        self::assertSame('canceled', $this->refundReader()->one($owner, $account, $id)['status']);
        self::assertNull($this->refundReader()->one($owner, $account, $id)['customer_rejection_reason']);
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.refunds SET customer_rejection_reason='retroactive' WHERE id=?", [$id]));
        self::assertSame(2000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        self::assertSame(0, (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='refund.created' AND aggregate_id=?", [$id]));
    }
}
