<?php

declare(strict_types=1);

namespace ControlPlane\Tests\Integration;

use ControlPlane\Infrastructure\Console\OutboxStatusCommand;
use ControlPlane\Infrastructure\Http\MetricsController;
use ControlPlane\Infrastructure\Scheduler\OperationalStatus;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;

final class OperationalMetricsTest extends DatabaseTestCase
{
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
            self::assertStringNotContainsString($token, $text);
            self::assertStringNotContainsString('platform_metrics_error', $text);

            return $text;
        } finally {
            putenv($previous === false ? 'METRICS_TOKEN' : 'METRICS_TOKEN=' . $previous);
        }
    }
}
