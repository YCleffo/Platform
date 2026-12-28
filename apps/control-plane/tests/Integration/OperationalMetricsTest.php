<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Infrastructure\Console\OutboxStatusCommand;
use ControlPlane\Infrastructure\Http\MetricsController;
use ControlPlane\Infrastructure\Scheduler\OperationalStatus;
use ControlPlane\Payment\Provider\ProviderRefund;
use ControlPlane\Tests\Support\FakeRefundProviderGateway;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

final class OperationalMetricsTest extends RefundTestCase
{
    public function testLateSuccessCountsOnlyMatchingRefundsOnceAndKeepsEvidencePrivate(): void
    {
        $status = new OperationalStatus($this->connection);
        $initial = $status->financialBacklog();
        $metric = 'platform_financial_backlog_items{plane="commercial",kind="late_refund_conflict"} ';
        [$owner, $account, $payment, , $line, , $reference] = $this->succeededRefundablePayment('late-metrics');
        $id = $this->refundCreator()->create($owner, $account, $payment, [
            ['invoice_line_id' => $line, 'quantity' => 1, 'unit_amount_minor' => 1000],
        ], 'late-metrics', $this->uuid())['id'];
        $actor = $this->integrationOperator('payment')->id();
        $this->connection->executeStatement("UPDATE commercial.refunds SET review_status='approved', reviewed_by=?,
            reviewed_at=now()-interval '25 hours', last_error_code='refund_manual_review' WHERE id=?", [$actor, $id]);
        $service = $this->refundSubmission(new FakeRefundProviderGateway());
        $service->closeMissing($actor, $id, $this->uuid());
        $record = fn (string $tenant, string $resource, string $outcome) => $this->connection->executeStatement(
            "INSERT INTO commercial.audit_events (actor_type, commercial_account_id, action, resource_type, resource_id, outcome)
             VALUES ('system', ?, 'refund.late_provider_conflict', 'refund', ?, ?)",
            [$tenant, $resource, $outcome],
        );
        self::assertArrayHasKey('lateRefundConflictCount', $initial);
        $before = $initial['lateRefundConflictCount'];
        $this->connection->beginTransaction();
        try {
            $record($this->account('other-metrics'), $id, 'failure');
            $record($account, 'unrelated-resource', 'failure');
            $record($account, $id, 'denied');
            self::assertStringContainsString($metric . $before . "\n", $this->metrics());

            // Durable evidence survives audit retention. A legacy record and a fresh observation
            // of the same refund must still produce a single actionable discrepancy.
            $this->connection->executeStatement("INSERT INTO commercial.refund_late_conflicts (refund_id, provider_refund_id)
                VALUES (?, NULL), (?, 'late-success')", [$id, $id]);
            self::assertStringContainsString($metric . ($before + 1) . "\n", $this->metrics());
        } finally {
            $this->connection->rollBack();
        }

        $success = new ProviderRefund('late-success', $reference, 'succeeded', 1000, 'RUB', new \DateTimeImmutable(), $id);
        try {
            $service->processAuthoritative($this->refundMerchant($id), $success, $this->uuid());
            self::fail('A late refund must remain disputed.');
        } catch (\DomainException) {
            self::assertSame($before + 1, $status->financialBacklog()['lateRefundConflictCount']);
        }
        $record($account, $id, 'failure');
        $metrics = $this->metrics();
        self::assertStringContainsString($metric . ($before + 1) . "\n", $metrics);
        self::assertSame($initial['refundReviewCount'], $status->financialBacklog()['refundReviewCount']);
        foreach ([$account, $payment, $reference, $id, $actor, 'late-success'] as $private) {
            self::assertStringNotContainsString($private, $metrics);
        }
    }

    public function testTheIndexForDeadEventsExcludesPublishedHistory(): void
    {
        $predicate = $this->connection->fetchOne(<<<'SQL'
SELECT pg_get_expr(indpred, indrelid)
FROM pg_index
WHERE indrelid='commercial.outbox_events'::regclass
  AND indexrelid=to_regclass('commercial.outbox_dead_idx') AND indisvalid AND indisready
SQL);
        self::assertIsString($predicate);
        self::assertMatchesRegularExpression("/status.*= 'dead'/", $predicate);
        self::assertStringNotContainsString('published', $predicate);
    }

    public function testDeadMailIsVisibleSeparatelyUntilExplicitlyRequeued(): void
    {
        $status = new OperationalStatus($this->connection);
        $before = $status->outboxBacklog();
        $existing = (int) $this->connection->fetchOne("SELECT count(*) FROM commercial.outbox_events WHERE status='dead'");
        $subject = $this->uuid();
        $recipient = 'private-recipient@example.test';
        $insert = fn (string $state, ?string $reason, int $attempts) => $this->connection->fetchOne(<<<'SQL'
INSERT INTO commercial.outbox_events
    (event_type, aggregate_type, aggregate_id, payload, status, last_error, attempts, published_at, locked_at, lock_token)
VALUES ('refund.review_notification_requested', 'refund', ?, ?::jsonb, ?, ?, ?,
    CASE WHEN ?='published' THEN now() END, CASE WHEN ?='processing' THEN now() END,
    CASE WHEN ?='processing' THEN uuidv7() END)
RETURNING id
SQL, [$subject, json_encode(['private' => $recipient], JSON_THROW_ON_ERROR), $state, $reason, $attempts, $state, $state, $state]);
        $insert('pending', null, 0);
        $insert('failed', 'transport_failure', 1);
        $insert('published', null, 1);
        $insert('processing', null, 1);
        $permanent = $insert('dead', 'invalid_event', 1);
        $exhausted = $insert('dead', 'attempts_exhausted', 5);

        $metrics = $this->metrics();
        $dead = 'platform_outbox_dead{plane="commercial",queue="all"} ';
        $pending = 'platform_outbox_pending{plane="commercial",queue="all"} ';
        self::assertStringContainsString('# TYPE platform_outbox_dead gauge', $metrics);
        self::assertStringContainsString($dead . ($existing + 2) . "\n", $metrics);
        self::assertStringContainsString($pending . ($before['pendingOutboxCount'] + 2) . "\n", $metrics);
        foreach ([$subject, $recipient, 'attempts_exhausted', 'invalid_event', 'refund.review_notification_requested'] as $private) {
            self::assertStringNotContainsString($private, $metrics);
        }
        foreach ([$permanent, $exhausted] as $i => $id) {
            $command = new CommandTester(new OutboxStatusCommand($this->connection));
            self::assertSame(0, $command->execute(['--requeue' => (string) $id]));
            $metrics = $this->metrics();
            self::assertStringContainsString($dead . ($existing + 1 - $i) . "\n", $metrics);
            self::assertStringContainsString($pending . ($before['pendingOutboxCount'] + 3 + $i) . "\n", $metrics);
        }
    }

    private function metrics(): string
    {
        $previous = getenv('METRICS_TOKEN');
        $token = bin2hex(random_bytes(32));
        putenv('METRICS_TOKEN=' . $token);
        try {
            $controller = new MetricsController();
            $status = new OperationalStatus($this->connection);
            $request = Request::create('/metrics');
            self::assertSame(404, $controller($request, $status, $this->connection)->getStatusCode());
            $request->headers->set('Authorization', 'Bearer ' . $token);
            $response = $controller($request, $status, $this->connection);
            self::assertSame(200, $response->getStatusCode());
            $text = $response->getContent();
            self::assertIsString($text);
            self::assertStringContainsString('# HELP platform_dependency_up ', $text);
            self::assertStringContainsString('# TYPE platform_dependency_up gauge', $text);
            self::assertStringNotContainsString($token, $text);
            self::assertStringNotContainsString('platform_metrics_error', $text);

            return $text;
        } finally {
            putenv($previous === false ? 'METRICS_TOKEN' : 'METRICS_TOKEN=' . $previous);
        }
    }
}
