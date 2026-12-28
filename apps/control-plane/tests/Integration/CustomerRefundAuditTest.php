<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Account\Authorization\AccountAuthorization;
use ControlPlane\Analytics\Application\GetAccountAnalytics;
use ControlPlane\Audit\Application\ListAccountAuditEvents;
use ControlPlane\Payment\Provider\PaymentProviderException;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Refund\Application\ReviewRefund;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use ControlPlane\Usage\Application\CurrentUsage;
use Symfony\Component\Security\Core\Exception\AccessDeniedException;

final class CustomerRefundAuditTest extends RefundTestCase
{
    public function testTheJournalPublishesOnlyCustomerFieldsAndPaginatesAfterFiltering(): void
    {
        [, $account, $id] = $this->request('journal-rejected');
        $admin = $this->member($account, 'admin');
        $actor = $this->integrationOperator('payment')->id();
        $correlation = $this->uuid();
        $reason = 'The invoice has already been adjusted.';
        (new ReviewRefund($this->connection))->decide($actor, $id, false, $correlation, $reason);
        $this->addInternalEvents($account, $id, $actor);
        $events = new ListAccountAuditEvents($this->connection, new AccountAuthorization($this->connection));

        $first = $events->forUser($admin, $account, 1, null, 'refund.');
        self::assertCount(1, $first['items']);
        self::assertNotNull($first['next_cursor']);
        $second = $events->forUser($admin, $account, 1, $first['next_cursor'], 'refund.');
        self::assertCount(1, $second['items']);
        self::assertNull($second['next_cursor']);
        $this->assertPublication($first['items'][0], $id, 'refund.rejected', $reason);
        $this->assertPublication($second['items'][0], $id, 'refund.requested');
        foreach (['refund.recon', 'receipt.refund', 'subscription.plan_change_refund', 'operator.note'] as $prefix) {
            self::assertSame(['items' => [], 'next_cursor' => null], $events->forUser($admin, $account, action: $prefix));
        }
        self::assertSame($actor, $this->connection->fetchOne(
            "SELECT actor_id FROM commercial.audit_events WHERE resource_id=? AND action='refund.rejected' AND correlation_id=?",
            [$id, $correlation],
        ));
        self::assertSame($actor, $this->connection->fetchOne(
            "SELECT actor_id FROM commercial.audit_events WHERE resource_id=? AND action='refund.reconciled'",
            [$id],
        ));
        $this->expectException(AccessDeniedException::class);
        $events->forUser($this->member($account, 'technical'), $account);
    }

    public function testHiddenAndMismatchedActionsDoNotContributeToAnyAnalyticsOrPage(): void
    {
        [$owner, $account, $id] = $this->request('journal-totals');
        [, , $foreign] = $this->request('journal-foreign');
        $reader = $this->member($account, 'technical');
        $auth = new AccountAuthorization($this->connection);
        $analytics = new GetAccountAnalytics($this->connection, $auth, new CurrentUsage($this->connection, $auth));
        $events = new ListAccountAuditEvents($this->connection, $auth);
        $before = $analytics->forUser($reader, $account)['audit'];
        $page = $events->forUser($owner, $account);
        self::assertContains('refund.requested', array_column($page['items'], 'action'));
        self::assertSame(count($page['items']), $before['events']);
        $this->addInternalEvents($account, $id, $this->integrationOperator('payment')->id());
        foreach ([[$foreign, 'success'], ['not-an-id', 'success'], [$id, 'denied'], [$id, 'failure']] as [$resource, $outcome]) {
            $this->connection->executeStatement(
                "INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, outcome)
                 VALUES ('system', ?, 'refund.requested', 'refund', ?, ?)",
                [$account, $resource, $outcome],
            );
        }
        self::assertEquals($before, $analytics->forUser($reader, $account)['audit']);
        self::assertEquals($page, $events->forUser($owner, $account));
        $this->expectException(AccessDeniedException::class);
        $analytics->forUser($this->user(), $account);
    }

    public function testProviderFailureIsPublishedAsCancellationWithoutTheInternalErrorCodeOrOutcome(): void
    {
        [$owner, $account, $id] = $this->request('journal-canceled');
        $this->approveRefund($id);
        $auth = new AccountAuthorization($this->connection);
        $analytics = new GetAccountAnalytics($this->connection, $auth, new CurrentUsage($this->connection, $auth));
        $before = $analytics->forUser($owner, $account)['audit'];
        $gateway = new FakeRefundProviderGateway();
        $gateway->createFailure = PaymentProviderException::definitive('provider_authentication_failed');
        try {
            $this->refundSubmission($gateway)->submit($id, $this->uuid());
            self::fail('A failed refund must remain observable internally.');
        } catch (PaymentProviderException $error) {
            self::assertSame('provider_authentication_failed', $error->errorCode);
        }
        self::assertSame('provider_authentication_failed', $this->connection->fetchOne(
            "SELECT metadata->>'failure_code' FROM commercial.audit_events WHERE resource_id=? AND action='refund.canceled' AND outcome='failure'",
            [$id],
        ));
        $events = new ListAccountAuditEvents($this->connection, $auth);
        self::assertSame([], $events->forUser($owner, $account, action: 'refund.', outcome: 'failure')['items']);
        $items = $events->forUser($owner, $account, action: 'refund.', outcome: 'success')['items'];
        self::assertCount(3, $items);
        $this->assertPublication($items[0], $id, 'refund.canceled');
        $this->assertPublication($items[1], $id, 'refund.approved');
        $after = $analytics->forUser($owner, $account)['audit'];
        self::assertSame($before['events'] + 1, $after['events']);
        self::assertSame($before['by_outcome']['success'] + 1, $after['by_outcome']['success']);
        self::assertSame($before['by_outcome']['failure'] ?? 0, $after['by_outcome']['failure'] ?? 0);
    }

    public function testSettlementExposesOneSuccessAndNoReceiptWorkflow(): void
    {
        [$owner, $account, $id, $payment] = $this->request('journal-succeeded');
        $this->approveRefund($id);
        $provider = new ProviderRefund('settled', $payment, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        $service = $this->refundSubmission(new FakeRefundProviderGateway());
        $service->processAuthoritative($this->refundMerchant($id), $provider, $this->uuid());
        $service->processAuthoritative($this->refundMerchant($id), $provider, $this->uuid());

        $events = new ListAccountAuditEvents($this->connection, new AccountAuthorization($this->connection));
        $items = $events->forUser($owner, $account, action: 'refund.succeeded')['items'];
        self::assertCount(1, $items);
        $this->assertPublication($items[0], $id, 'refund.succeeded');
        self::assertSame([], $events->forUser($owner, $account, action: 'receipt.refund')['items']);
    }

    /** @return array{string,string,string,string} */
    private function request(string $suffix): array
    {
        [$owner, $account, $payment, , $line, , $reference] = $this->succeededRefundablePayment($suffix);
        $items = [['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000]];
        $refund = $this->refundCreator()->create($owner, $account, $payment, $items, $suffix, $this->uuid());
        return [$owner, $account, $refund['id'], $reference];
    }

    private function member(string $account, string $role): string
    {
        $user = $this->user();
        $this->connection->executeStatement(
            'INSERT INTO commercial.commercial_account_memberships (control_user_id, commercial_account_id, role) VALUES (?, ?, ?)',
            [$user, $account, $role],
        );
        return $user;
    }

    private function addInternalEvents(string $account, string $id, string $operator): void
    {
        foreach ([
            ['refund.reconciled', 'refund'], ['refund.late_reconciled', 'refund'], ['refund.lookup.marker_not_found', 'refund'],
            ['refund.absence_check_requested', 'refund'], ['refund.late_provider_conflict', 'refund'],
            ['refund.plan_change_reserved', 'refund'], ['refund.future_action', 'payment'], ['operator.note', 'refund'],
            ['refund.approved', 'refund'], ['refund.succeeded', 'refund'], ['refund.requested', 'payment'],
            ['receipt.refund_created', 'receipt'], ['receipt.refund_succeeded', 'receipt'],
            ['subscription.plan_change_refund_required', 'subscription_plan_change'],
            ['subscription.plan_change_refunded', 'subscription_plan_change'],
            ['subscription.plan_change_recovery_required', 'subscription_plan_change'],
            ['subscription.external_compensation_proposed', 'external_compensation_attestation'],
            ['subscription.external_compensation_approved', 'external_compensation_attestation'],
            ['subscription.external_compensation_rejected', 'external_compensation_attestation'],
        ] as [$action, $resource]) {
            $this->connection->executeStatement(
                "INSERT INTO commercial.audit_events (actor_type, actor_id, commercial_account_id, action, resource_type, resource_id, outcome)
                 VALUES ('control_user', ?, ?, ?, ?, ?, 'success')",
                [$operator, $account, $action, $resource, $id],
            );
        }
    }

    /** @param array<string,mixed> $event */
    private function assertPublication(array $event, string $id, string $action, ?string $reason = null): void
    {
        self::assertNotEmpty($event['id']);
        self::assertNotEmpty($event['occurred_at']);
        $metadata = ['amount_minor' => 1000, 'currency' => 'RUB'];
        if ($reason !== null) {
            $metadata['customer_rejection_reason'] = $reason;
        }
        self::assertSame('system', $event['actor_type']);
        self::assertNull($event['actor_id']);
        self::assertNull($event['correlation_id']);
        self::assertSame('refund', $event['resource_type']);
        self::assertSame($id, $event['resource_id']);
        self::assertSame($action, $event['action']);
        self::assertSame('success', $event['outcome']);
        ksort($metadata);
        ksort($event['metadata']);
        self::assertSame($metadata, $event['metadata']);
    }
}
