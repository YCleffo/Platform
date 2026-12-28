<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Audit\Application\ListAccountAuditEvents;
use ControlPlane\Infrastructure\Scheduler\OperationalStatus;
use ControlPlane\Payment\Application\ReceiveYooKassaWebhook;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderAccountLocator;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Refund\Application\ReconcileRefunds;
use ControlPlane\Refund\Application\ReviewRefund;
use ControlPlane\Tests\Support\FakePaymentProviderGateway;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use PHPUnit\Framework\Attributes\DataProvider;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CloseMissingRefundTest extends RefundTestCase
{
    /** @return array{string,string,string,string,string,string,string} */
    private function request(bool $expired = true): array
    {
        [$owner, $account, $payment, , $line, , $reference] = $this->succeededRefundablePayment('missing');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'missing-refund', $this->uuid())['id'];
        $operator = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=clock_timestamp()-?::interval, last_error_code='refund_manual_review' WHERE id=?",
            [$operator, $expired ? '25 hours' : '23 hours', $id]);
        return [$id, $operator, $reference, $owner, $account, $payment, $line];
    }

    /** @return array{string,string,string,string,string,string,string} */
    private function conflict(FakeRefundProviderGateway $gateway): array
    {
        $fixture = $this->request();
        [$id, $actor, $reference] = $fixture;
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $verified = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $gateway->refunds['late'] = $verified;
        try {
            $service->processAuthoritative($this->refundMerchant($id), $verified, $this->uuid());
            self::fail('A late payment must remain disputed.');
        } catch (\DomainException) {
            self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM commercial.refund_late_conflicts WHERE refund_id=?', [$id]));
        }
        return $fixture;
    }

    public function testOperatorRecordsOneVerifiedLatePayoutWithoutRewritingTheOriginalOrPayingAgain(): void
    {
        $metrics = new OperationalStatus($this->connection);
        $before = $metrics->financialBacklog()['lateRefundConflictCount'];
        $gateway = new FakeRefundProviderGateway();
        [$id, $actor, , $owner, $account, $payment, $line] = $this->conflict($gateway);
        self::assertSame($before + 1, $metrics->financialBacklog()['lateRefundConflictCount']);
        $snapshot = fn () => $this->connection->fetchOne('SELECT to_jsonb(r)::text FROM commercial.refunds r WHERE r.id=?', [$id]);
        $original = $snapshot();
        self::assertIsString($original);
        $service = $this->refundSubmission($gateway);
        $concurrent = null;
        $gateway->duringList = function () use ($id, $actor, $gateway, &$concurrent): void {
            $gateway->duringList = null;
            $concurrent = $this->refundSubmission($gateway)->resolveLate($actor, $id, $this->uuid());
        };
        $settled = $service->resolveLate($actor, $id, $this->uuid());
        self::assertSame($concurrent, $settled);
        self::assertSame('succeeded', $settled['status']);
        self::assertNotSame($id, $settled['id']);
        self::assertSame($settled, $service->resolveLate($actor, $id, $this->uuid()));
        self::assertSame(3, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
        self::assertSame($before, $metrics->financialBacklog()['lateRefundConflictCount']);
        self::assertSame($original, $snapshot());
        self::assertSame(['settles_refund_id' => $id, 'settled_by' => $actor, 'provider_refund_id' => 'late'],
            $this->connection->fetchAssociative('SELECT settles_refund_id,settled_by,provider_refund_id FROM commercial.refunds WHERE id=?', [$settled['id']]));
        $this->connection->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
        $this->connection->executeStatement('SET CONSTRAINTS ALL DEFERRED');
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection),
            new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $service);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => 'late']], JSON_THROW_ON_ERROR);
        self::assertSame('processed', $webhook->receive($body, 'application/json', $this->uuid())['status']);
        self::assertSame(1, $this->connection->fetchOne('SELECT count(*) FROM commercial.receipts WHERE refund_id=?', [$settled['id']]));
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE event_type='refund.succeeded' AND aggregate_id=?", [$settled['id']]));
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events WHERE action='refund.late_reconciled' AND actor_id=? AND resource_id=?", [$actor, $id]));
        $audit = new ListAccountAuditEvents($this->connection, new AccountAuthorization($this->connection));
        self::assertSame([$settled['id']], array_column($audit->forUser($owner, $account, action: 'refund.succeeded')['items'], 'resource_id'));
        self::assertSame([], $audit->forUser($owner, $account, action: 'refund.late_')['items']);
        $balance = $this->paymentReader()->get($owner, $account, $payment);
        self::assertSame(1000, $balance['refunded_minor']);
        self::assertSame(1000, $balance['refundable_minor']);
        $next = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'after-late', $this->uuid())['id'];
        $this->approveRefund($next);
        self::assertFalse($service->submit($next, $this->uuid()));
        self::assertSame([$next], array_column(array_column($gateway->createCalls, 1), 'refundId'));
    }

    /** @return iterable<string,array{string}> */
    public static function lateRefusals(): iterable
    {
        foreach (['missing', 'ambiguous', 'currency', 'reference', 'not final', 'other refund', 'revoked', 'owner', 'requester', 'reserve'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('lateRefusals')]
    public function testUncertainOrUnauthorizedLateSettlementLeavesConflictOpen(string $case): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->conflict($gateway);
        if ($case === 'missing') $gateway->refunds = [];
        if ($case === 'currency') $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'succeeded', 1000, 'USD', new \DateTimeImmutable(), $id);
        if ($case === 'not final') $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'pending', 1000, 'RUB', null, $id);
        if ($case === 'reference') $gateway->refunds = ['wrong' => new ProviderRefund('wrong', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id)];
        if ($case === 'other refund' || $case === 'ambiguous') {
            $gateway->refunds['extra'] = new ProviderRefund('extra', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $case === 'ambiguous' ? $id : $this->uuid());
        }
        if ($case === 'revoked') $gateway->duringList = fn () => $this->connection->executeStatement(
            'UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$actor]);
        if ($case === 'requester') $this->connection->executeStatement("INSERT INTO commercial.financial_operators(control_user_id,authorization_reference) VALUES (?,'urn:independence')", [$owner]);
        if ($case === 'owner' || $case === 'requester') $actor = $owner;
        if ($case === 'reserve') $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 2, 'unit_amount_minor' => 1000],
        ], 'other-claim', $this->uuid());
        try {
            $this->refundSubmission($gateway)->resolveLate($actor, $id, $this->uuid());
            self::fail('An unresolved or unauthorized case cannot be closed.');
        } catch (AccessDeniedException|\DomainException $error) {
            if (in_array($case, ['owner', 'requester', 'revoked'], true)) self::assertInstanceOf(AccessDeniedException::class, $error);
        }
        $open = ReviewRefund::OPEN_LATE_CONFLICT;
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.refunds r WHERE r.id=? AND $open", [$id]));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM commercial.refunds WHERE settles_refund_id=?', [$id]));
        self::assertSame([], $gateway->createCalls);
    }

    public function testARecentPostDefersClosureEvenWhenApprovalHasExpiredAndTheLastLookupFailed(): void
    {
        [$id, $actor] = $this->request();
        $this->connection->executeStatement("UPDATE commercial.refunds SET last_attempted_at=clock_timestamp(),
            missing_check_after=clock_timestamp()+interval '23 hours' WHERE id=?", [$id]);
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        self::assertFalse($service->submit($id, $this->uuid()));
        try {
            $service->closeMissing($actor, $id, $this->uuid());
            self::fail('An expired approval must not shorten the waiting period after a later POST.');
        } catch (\DomainException) {
            self::assertSame('pending', $this->connection->fetchOne('SELECT status FROM commercial.refunds WHERE id=?', [$id]));
        }
        self::assertSame(0, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('UPDATE commercial.refunds SET missing_check_after=NULL WHERE id=?', [$id]));
    }

    public function testAReadOnlyLookupDoesNotRestartTheWaitAfterTheLastPost(): void
    {
        [$id, $actor] = $this->request();
        $deadline = $this->connection->fetchOne("UPDATE commercial.refunds SET last_attempted_at=clock_timestamp(),
            missing_check_after=clock_timestamp()-interval '1 second', last_error_code=NULL WHERE id=? RETURNING missing_check_after", [$id]);
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        self::assertFalse($service->submit($id, $this->uuid()));
        self::assertSame($deadline, $this->connection->fetchOne('SELECT missing_check_after FROM commercial.refunds WHERE id=?', [$id]));
        self::assertSame('canceled', $service->closeMissing($actor, $id, $this->uuid())['status']);
        self::assertSame(1, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
    }

    public function testAbsenceMustBeCheckedAgainAndOnlyTheOriginalReservationIsReleasedOnce(): void
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $other = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'different-refund', $this->uuid())['id'];
        $this->approveRefund($other);
        $completed = new ProviderRefund('other', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $other);
        $service->processAuthoritative($this->refundMerchant($other), $completed, $this->uuid());
        foreach ([
            [],
            [new ProviderRefund('other', $reference, 'succeeded', 500, 'RUB', new \DateTimeImmutable(), $other)],
            [new ProviderRefund('other', $reference, 'succeeded', 1000, 'USD', new \DateTimeImmutable(), $other)],
            [new ProviderRefund('other', $reference, 'pending', 1000, 'RUB', null, $other)],
            [$completed, new ProviderRefund('foreign', $reference, 'pending', 1000, 'RUB', null)],
            [$completed, new ProviderRefund('match', $reference, 'pending', 1000, 'RUB', null, $id)],
        ] as $history) {
            $gateway->refunds = array_column($history, null, 'id');
            try {
                $service->closeMissing($actor, $id, $this->uuid());
                self::fail('Discrepancies must preserve the reservation.');
            } catch (\DomainException) {
                self::assertSame(0, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
            }
        }
        $gateway->refunds = ['other' => $completed];
        $expected = ['id' => $id, 'status' => 'canceled'];
        self::assertSame($expected, $service->closeMissing($actor, $id, $this->uuid()));
        self::assertSame($expected, $this->refundSubmission($gateway)->closeMissing($actor, $id, $this->uuid()));
        self::assertSame(7, $gateway->listCalls);
        self::assertSame([], $gateway->createCalls);
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        self::assertSame('succeeded', $this->refundReader()->one($owner, $account, $other)['status']);
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events
            WHERE resource_id=? AND action='refund.canceled' AND actor_id=? AND metadata->>'failure_code'='provider_refund_not_found'", [$id, $actor]));
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events
            WHERE aggregate_id=? AND event_type='refund.canceled'", [$id]));
    }

    public function testConcurrentConfirmationClosesOnceAndNeverSubmitsTheReplacementItself(): void
    {
        [$id, $actor, , $owner, $account, $payment, $line] = $this->request();
        $first = new FakeRefundProviderGateway();
        $second = new FakeRefundProviderGateway();
        $first->duringList = fn() => $this->refundSubmission($second)->closeMissing($actor, $id, $this->uuid());
        self::assertSame(['id' => $id, 'status' => 'canceled'], $this->refundSubmission($first)->closeMissing($actor, $id, $this->uuid()));
        self::assertSame(1, $first->listCalls);
        self::assertSame(1, $second->listCalls);
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events
            WHERE aggregate_id=? AND event_type='refund.canceled'", [$id]));
        self::assertSame([], $first->createCalls);
        self::assertSame([], $second->createCalls);
        $new = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'explicit-new-request', $this->uuid())['id'];
        $this->approveRefund($new);
        $gateway = new FakeRefundProviderGateway();
        $this->refundSubmission($gateway)->submit($new, $this->uuid());
        self::assertSame(1, $gateway->listCalls);
        self::assertCount(1, $gateway->createCalls);
        self::assertSame($new, $gateway->createCalls[0][1]->refundId);
    }

    /** @return iterable<string,array{string}> */
    public static function refusals(): iterable
    {
        foreach (['requester', 'ordinary', 'too early', 'known reference', 'timeout', 'revoked during search', 'webhook during search'] as $case) {
            yield $case => [$case];
        }
    }

    #[DataProvider('refusals')]
    public function testUnsafeClosureIsRefused(string $case): void
    {
        [$id, $actor, $reference, $owner, $account, $payment] = $this->request($case !== 'too early');
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $provider = new ProviderRefund('bound', $reference, 'pending', 1000, 'RUB', null, $id);
        if ($case === 'requester') {
            $this->connection->executeStatement("INSERT INTO commercial.financial_operators (control_user_id,authorization_reference) VALUES (?, 'urn:test:also-operator')", [$owner]);
            $actor = $owner;
        } elseif ($case === 'ordinary') {
            $actor = $owner;
        } elseif ($case === 'known reference') {
            $this->connection->executeStatement("UPDATE commercial.refunds SET provider_refund_id='known' WHERE id=?", [$id]);
        } elseif ($case === 'timeout') {
            $gateway->lookupFailure = PaymentProviderException::uncertain();
        } elseif ($case === 'revoked during search') {
            $gateway->duringList = fn() => $this->connection->executeStatement('UPDATE commercial.financial_operators SET revoked_at=now() WHERE control_user_id=?', [$actor]);
        } elseif ($case === 'webhook during search') {
            $gateway->duringList = fn() => $service->processAuthoritative($this->refundMerchant($id), $provider, $this->uuid());
        }
        try {
            $service->closeMissing($actor, $id, $this->uuid());
            self::fail('An unverified refund must remain reserved.');
        } catch (AccessDeniedException|\DomainException|PaymentProviderException $error) {
            if (in_array($case, ['requester', 'ordinary', 'revoked during search'], true)) {
                self::assertInstanceOf(AccessDeniedException::class, $error);
            }
        }
        self::assertSame(in_array($case, ['timeout', 'revoked during search', 'webhook during search'], true) ? 1 : 0, $gateway->listCalls);
        self::assertSame('pending', $this->refundReader()->one($owner, $account, $id)['status']);
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testFullHistoryCanRevealALateSuccessWithoutAWebhookAndClearAnAbsentReplacement(): void
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $replacement = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 2, 'unit_amount_minor' => 1000],
        ], 'full-replacement', $this->uuid())['id'];
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '25 hours', last_error_code='refund_manual_review' WHERE id=?", [$actor, $replacement]);
        $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        try {
            $service->closeMissing($actor, $replacement, $this->uuid());
            self::fail('Discovery of a previously unknown payout must interrupt the first absence check.');
        } catch (\DomainException) {
            self::assertSame('pending', $this->refundReader()->one($owner, $account, $replacement)['status']);
        }
        self::assertCount(1, $gateway->getCalls);
        self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        try {
            $service->resolveLate($actor, $id, $this->uuid());
            self::fail('The unresolved full replacement still reserves the balance.');
        } catch (\DomainException) {
            self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        }
        self::assertSame('canceled', $service->closeMissing($actor, $replacement, $this->uuid())['status']);
        self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame('succeeded', $service->resolveLate($actor, $id, $this->uuid())['status']);
        self::assertFalse(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refunded_minor']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testAnAcceptedReplacementDoesNotHideTheOriginalLatePaymentOnTheSameList(): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$replacement, $owner, $account, $payment, $original, $reference, $actor] = $this->replacement($gateway);
        $gateway->refunds['accepted'] = new ProviderRefund('accepted', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $replacement);
        $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $original);
        $service = $this->refundSubmission($gateway);
        self::assertTrue($service->submit($replacement, $this->uuid()));
        self::assertSame('succeeded', $this->refundReader()->one($owner, $account, $replacement)['status']);
        self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame(['late'], array_column($gateway->getCalls, 1));
        self::assertSame('succeeded', $service->resolveLate($actor, $original, $this->uuid())['status']);
        self::assertFalse(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame(2000, $this->paymentReader()->get($owner, $account, $payment)['refunded_minor']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testExpiredReplacementRecoversItsOwnPaymentAndRecordsAnEarlierLatePayout(): void
    {
        [$original, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $original, $this->uuid());
        $replacement = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'expired-replacement', $this->uuid())['id'];
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved',
            reviewed_by=?, reviewed_at=now()-interval '25 hours' WHERE id=?", [$actor, $replacement]);
        $gateway->refunds['accepted'] = new ProviderRefund('accepted', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $replacement);
        $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $original);

        self::assertTrue($service->submit($replacement, $this->uuid()));
        self::assertSame('succeeded', $this->refundReader()->one($owner, $account, $replacement)['status']);
        self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame('late', $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refund_late_conflicts WHERE refund_id=?', [$original]));
        self::assertSame(['late', 'accepted'], array_column($gateway->getCalls, 1));
        self::assertSame([], $gateway->createCalls);
    }

    public function testImportedLateEvidenceCanBeReconciledWithoutSendingAnotherRefund(): void
    {
        [$id, $actor, $reference, , , $payment] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        // The migration can only recover the original local ID from older audit events.
        $this->connection->executeStatement('INSERT INTO commercial.refund_late_conflicts (refund_id) VALUES (?)', [$id]);
        $gateway->refunds['verified'] = new ProviderRefund('verified', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        try {
            $service->resolveLate($actor, $id, $this->uuid());
            self::fail('A newly identified provider payout requires a fresh check.');
        } catch (\DomainException) {
            self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
            self::assertSame('verified', $this->connection->fetchOne(
                'SELECT provider_refund_id FROM commercial.refund_late_conflicts WHERE refund_id=? AND provider_refund_id IS NOT NULL', [$id]));
        }
        $settled = $service->resolveLate($actor, $id, $this->uuid());
        self::assertSame('succeeded', $settled['status']);
        self::assertSame($settled, $service->resolveLate($actor, $id, $this->uuid()));
        self::assertFalse(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame([], $gateway->createCalls);
        $this->connection->executeStatement('SET CONSTRAINTS ALL IMMEDIATE');
    }

    public function testMultipleVerifiedPayoutsWithOneMarkerCannotBeForgottenOnTheNextLookup(): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$id, $actor, $reference, , , $payment] = $this->conflict($gateway);
        $service = $this->refundSubmission($gateway);
        $gateway->refunds['duplicate'] = new ProviderRefund('duplicate', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        foreach (['both', 'only-first'] as $visible) {
            if ($visible === 'only-first') unset($gateway->refunds['duplicate']);
            try {
                $service->resolveLate($actor, $id, $this->uuid());
                self::fail('A later list cannot erase a second payout verified in an earlier check.');
            } catch (\DomainException) {
                self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
            }
        }
        self::assertSame(['duplicate', 'late'], $this->connection->fetchFirstColumn(
            'SELECT provider_refund_id FROM commercial.refund_late_conflicts WHERE refund_id=? ORDER BY provider_refund_id', [$id]));
        self::assertSame(0, $this->connection->fetchOne('SELECT count(*) FROM commercial.refunds WHERE settles_refund_id=?', [$id]));
        self::assertSame([], $gateway->createCalls);
    }

    public function testResolvingOneLatePayoutDiscoversTheOtherEvenWithoutItsWebhook(): void
    {
        [$original, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $original, $this->uuid());
        $second = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'second-absent', $this->uuid())['id'];
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '25 hours', last_error_code='refund_manual_review' WHERE id=?", [$actor, $second]);
        $service->closeMissing($actor, $second, $this->uuid());
        $first = new ProviderRefund('late-first', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $original);
        $gateway->refunds['late-first'] = $first;
        $gateway->refunds['late-second'] = new ProviderRefund('late-second', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $second);
        try {
            $service->processAuthoritative($this->refundMerchant($original), $first, $this->uuid());
            self::fail('The first late success must be disputed.');
        } catch (\DomainException) {
            self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        }
        try {
            $service->resolveLate($actor, $original, $this->uuid());
            self::fail('A new discrepancy must interrupt this review.');
        } catch (\DomainException) {
            self::assertSame('late-second', $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refund_late_conflicts WHERE refund_id=?', [$second]));
            self::assertSame(0, $this->paymentReader()->get($owner, $account, $payment)['refunded_minor']);
        }
        self::assertSame('succeeded', $service->resolveLate($actor, $original, $this->uuid())['status']);
        self::assertTrue(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame('succeeded', $service->resolveLate($actor, $second, $this->uuid())['status']);
        self::assertFalse(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame(2000, $this->paymentReader()->get($owner, $account, $payment)['refunded_minor']);
        self::assertSame([], $gateway->createCalls);
    }

    public function testUnresolvedLateEvidenceSurvivesAnEmptyListAndPreventsAnotherDispatch(): void
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $replacement = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'replacement', $this->uuid())['id'];
        $this->approveRefund($replacement);
        $gateway->duringList = function () use ($id, $reference, $service): void {
            $success = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
            try {
                $service->processAuthoritative($this->refundMerchant($id), $success, $this->uuid());
                self::fail('An original cancellation cannot be overwritten by a late settlement.');
            } catch (\DomainException) {
                self::addToAssertionCount(1);
            }
        };
        try {
            $service->submit($replacement, $this->uuid());
            self::fail('A conflict appeared after the provider prepared its list.');
        } catch (\DomainException) {
            self::assertSame([], $gateway->createCalls);
        }
        $open = ReviewRefund::OPEN_LATE_CONFLICT;
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.refunds r WHERE r.id=? AND $open", [$id]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('DELETE FROM commercial.refund_late_conflicts WHERE refund_id=?', [$id]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement("UPDATE commercial.refund_late_conflicts SET provider_refund_id='fake' WHERE refund_id=?", [$id]));
        $this->expectDatabaseRejection(fn () => $this->connection->executeStatement('UPDATE commercial.refunds SET settles_refund_id=? WHERE id=?', [$id, $replacement]));
    }

    public function testLateVerifiedSuccessSurfacesAConflictAndBlocksASecondPayoutOnTheSamePayment(): void
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $gateway->refunds['late'] = new ProviderRefund('late', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection), new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $service);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => 'late']], JSON_THROW_ON_ERROR);
        for ($i = 0; $i < 2; ++$i) {
            try {
                $webhook->receive($body, 'application/json', $this->uuid());
                self::fail('The contradiction cannot be acknowledged as settled.');
            } catch (PaymentProviderException $failure) {
                self::assertSame('provider_state_mismatch', $failure->errorCode);
            }
        }
        self::assertSame(1, $this->connection->fetchOne("SELECT count(*) FROM commercial.audit_events
            WHERE resource_id=? AND action='refund.late_provider_conflict'", [$id]));
        self::assertSame('canceled', $this->refundReader()->one($owner, $account, $id)['status']);
        $next = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'new-request', $this->uuid())['id'];
        $this->approveRefund($next);
        try {
            $service->submit($next, $this->uuid());
            self::fail('A conflicting refund must prevent another payout.');
        } catch (\DomainException) {
            self::assertSame([], $gateway->createCalls);
            self::assertSame(2, $gateway->listCalls);
            self::assertSame(['last_attempted_at' => null, 'last_error_code' => 'refund_manual_review'],
                $this->connection->fetchAssociative('SELECT last_attempted_at, last_error_code FROM commercial.refunds WHERE id=?', [$next]));
        }
    }

    public function testConflictingMarkerOnABoundReplacementCannotInventAnIrreversibleLatePayout(): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$replacement, $owner, $account, $payment, $original, $reference] = $this->replacement($gateway);
        $service = $this->refundSubmission($gateway);
        self::assertFalse($service->submit($replacement, $this->uuid()));
        $bound = $this->refundReader()->one($owner, $account, $replacement)['provider_refund_id'];
        self::assertIsString($bound);
        $webhook = new ReceiveYooKassaWebhook($this->connection, new ProviderAccountLocator($this->connection),
            new FakePaymentProviderGateway(), $this->authoritativeProcessor(), $gateway, $service);
        $body = json_encode(['type' => 'notification', 'event' => 'refund.succeeded', 'object' => ['id' => $bound]], JSON_THROW_ON_ERROR);
        $gateway->refunds[$bound] = new ProviderRefund($bound, $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $original);
        try {
            $webhook->receive($body, 'application/json', $this->uuid());
            self::fail('The provider marker and the existing binding disagree.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_state_mismatch', $error->errorCode);
        }
        self::assertFalse(ReviewRefund::hasOpenConflict($this->connection, $payment));
        self::assertSame('pending', $this->refundReader()->one($owner, $account, $replacement)['status']);
        $gateway->refunds[$bound] = new ProviderRefund($bound, $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $replacement);
        self::assertSame('processed', $webhook->receive($body, 'application/json', $this->uuid())['status']);
        self::assertSame('canceled', $this->refundReader()->one($owner, $account, $original)['status']);
        self::assertSame('succeeded', $this->refundReader()->one($owner, $account, $replacement)['status']);
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refunded_minor']);
        self::assertCount(1, $gateway->createCalls);
    }

    public function testReplacementDoesNotSendIfWebhookBindsItDuringTheFreshCheck(): void
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $new = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'concurrent-new-request', $this->uuid())['id'];
        $this->approveRefund($new);
        $bound = new ProviderRefund('bound-during-check', $reference, 'pending', 1000, 'RUB', null, $new);
        $gateway->duringList = fn() => $service->processAuthoritative($this->refundMerchant($new), $bound, $this->uuid());
        self::assertFalse($service->submit($new, $this->uuid()));
        self::assertSame([], $gateway->createCalls);
        self::assertSame('bound-during-check', $this->connection->fetchOne('SELECT provider_refund_id FROM commercial.refunds WHERE id=?', [$new]));
    }

    public function testRejectionOfTheFirstPostReleasesTheReservationAfterAnInterruptedFreshCheck(): void
    {
        [$id, $actor, , $owner, $account, $payment, $line] = $this->request();
        $gateway = new FakeRefundProviderGateway();
        $service = $this->refundSubmission($gateway);
        $service->closeMissing($actor, $id, $this->uuid());
        $new = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'interrupted-new-request', $this->uuid())['id'];
        $this->approveRefund($new);
        $gateway->lookupFailure = PaymentProviderException::uncertain();
        try {
            $service->submit($new, $this->uuid());
            self::fail('An unavailable history must delay the payout.');
        } catch (PaymentProviderException) {
            self::assertSame([], $gateway->createCalls);
            self::assertNull($this->connection->fetchOne('SELECT last_attempted_at FROM commercial.refunds WHERE id=?', [$new]));
        }
        $gateway->lookupFailure = null;
        $gateway->createFailure = PaymentProviderException::definitive('refund_rejected');
        try {
            $service->submit($new, $this->uuid());
            self::fail('The provider rejection must be reported.');
        } catch (PaymentProviderException $failure) {
            self::assertSame('refund_rejected', $failure->errorCode);
        }
        self::assertCount(1, $gateway->createCalls);
        self::assertSame('canceled', $this->refundReader()->one($owner, $account, $new)['status']);
        self::assertSame(2000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
    }

    public function testInterruptedCheckYieldsTheNextSingleItemBatchEvenWithinOneTransaction(): void
    {
        // Defer independent committed fixtures left by concurrency tests inside this transaction.
        $this->connection->executeStatement("UPDATE commercial.refunds SET updated_at=now()+interval '1 day' WHERE status='pending'");
        $gateway = new FakeRefundProviderGateway();
        [$blocked] = $this->replacement($gateway);
        [$owner, $account, $payment, , $line] = $this->succeededRefundablePayment('queue-next');
        $next = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'queue-next', $this->uuid())['id'];
        $this->approveRefund($next);
        $gateway->lookupFailure = PaymentProviderException::uncertain('history_unavailable');
        $queue = new ReconcileRefunds($this->connection, $this->refundSubmission($gateway));
        self::assertSame(1, $queue->reconcile(1, $this->uuid())['failed']);
        self::assertSame([], $gateway->createCalls);
        self::assertSame(['last_attempted_at' => null, 'last_error_code' => 'history_unavailable'],
            $this->connection->fetchAssociative('SELECT last_attempted_at, last_error_code FROM commercial.refunds WHERE id=?', [$blocked]));
        self::assertSame(0, $queue->reconcile(1, $this->uuid())['failed']);
        self::assertSame([$next], array_column(array_column($gateway->createCalls, 1), 'refundId'));
        $gateway->lookupFailure = null;
        self::assertSame(0, $queue->reconcile(1, $this->uuid())['failed']);
        self::assertSame([$next, $blocked], array_column(array_column($gateway->createCalls, 1), 'refundId'));
    }

    public function testInterruptedCheckDoesNotEraseAnUncertainPostOrReleaseItsReservation(): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$id, $owner, $account, $payment] = $this->replacement($gateway);
        $gateway->createFailure = PaymentProviderException::uncertain('create_timeout');
        $attempt = null;
        $deadline = null;
        foreach (['create_timeout', 'history_unavailable', 'replay_rejected'] as $code) {
            $gateway->lookupFailure = $code === 'history_unavailable' ? PaymentProviderException::uncertain($code) : null;
            if ($code === 'replay_rejected') {
                $gateway->createFailure = PaymentProviderException::definitive($code);
                $this->connection->executeStatement("UPDATE commercial.refunds SET last_attempted_at=now()-interval '1 minute' WHERE id=?", [$id]);
                $gateway->duringCreate = function () use ($id): void {
                    self::assertTrue($this->connection->fetchOne('SELECT last_attempted_at >= now() FROM commercial.refunds WHERE id=?', [$id]),
                        'Record the latest POST before crossing the provider boundary, even if its answer is lost.');
                    self::assertTrue($this->connection->fetchOne("SELECT missing_check_after >= last_attempted_at + interval '24 hours'
                        FROM commercial.refunds WHERE id=?", [$id]));
                };
            }
            try {
                $this->refundSubmission($gateway)->submit($id, $this->uuid());
                self::fail('The scheduler must observe the provider failure.');
            } catch (PaymentProviderException $error) {
                self::assertSame($code, $error->errorCode);
            }
            $row = $this->refundReader()->one($owner, $account, $id);
            self::assertSame('pending', $row['status']);
            self::assertNotNull($row['last_attempted_at']);
            $current = $this->connection->fetchOne('SELECT missing_check_after FROM commercial.refunds WHERE id=?', [$id]);
            self::assertIsString($current);
            if ($code === 'history_unavailable') self::assertSame($deadline, $current);
            if ($code === 'replay_rejected') self::assertGreaterThan($deadline, $current);
            $deadline = $current;
            self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
            if ($code === 'history_unavailable') {
                self::assertSame($attempt, $row['last_attempted_at']);
                self::assertCount(1, $gateway->createCalls);
            }
            $attempt = $row['last_attempted_at'];
        }
        self::assertSame('refund_manual_review', $this->connection->fetchOne('SELECT last_error_code FROM commercial.refunds WHERE id=?', [$id]));
        self::assertFalse($this->refundSubmission($gateway)->submit($id, $this->uuid()));
        self::assertCount(2, $gateway->createCalls);
        self::assertEquals($gateway->createCalls[0][1], $gateway->createCalls[1][1]);
        self::assertSame(0, $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE aggregate_id=? AND event_type='refund.canceled'", [$id]));
    }

    #[\PHPUnit\Framework\Attributes\TestWith(['pending'])]
    #[\PHPUnit\Framework\Attributes\TestWith(['succeeded'])]
    public function testReplacementAcceptedByTheProviderIsRecoveredAfterALostResponse(string $status): void
    {
        $gateway = new FakeRefundProviderGateway();
        [$id, $owner, $account, $payment] = $this->replacement($gateway);
        $gateway->createFailure = PaymentProviderException::uncertain('create_timeout');
        $gateway->duringCreate = static function () use ($gateway, $status): void {
            $request = $gateway->createCalls[0][1];
            $gateway->refunds['accepted'] = new ProviderRefund('accepted', $request->providerPaymentId, $status, $request->amountMinor,
                $request->currency, $status === 'pending' ? null : new \DateTimeImmutable(), $request->refundId);
        };
        try {
            $this->refundSubmission($gateway)->submit($id, $this->uuid());
            self::fail('The lost response must reach the scheduler.');
        } catch (PaymentProviderException $error) {
            self::assertSame('create_timeout', $error->errorCode);
        }
        self::assertSame($status === 'succeeded', $this->refundSubmission($gateway)->submit($id, $this->uuid()));
        self::assertCount(1, $gateway->createCalls);
        self::assertSame(['status' => $status, 'provider_refund_id' => 'accepted', 'last_error_code' => null],
            $this->connection->fetchAssociative('SELECT status, provider_refund_id, last_error_code FROM commercial.refunds WHERE id=?', [$id]));
        self::assertSame(1000, $this->paymentReader()->get($owner, $account, $payment)['refundable_minor']);
    }

    /** @return array{string,string,string,string,string,string,string} */
    private function replacement(FakeRefundProviderGateway $gateway): array
    {
        [$id, $actor, $reference, $owner, $account, $payment, $line] = $this->request();
        $this->refundSubmission($gateway)->closeMissing($actor, $id, $this->uuid());
        $new = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'replacement-request', $this->uuid())['id'];
        $this->approveRefund($new);
        return [$new, $owner, $account, $payment, $id, $reference, $actor];
    }
}
