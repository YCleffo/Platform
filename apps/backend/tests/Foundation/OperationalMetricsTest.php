<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Api\MetricsAction;
use App\PlatformRuntime\Scheduler\OperationalStatus;
use HttpSoft\Message\ServerRequest;
use Yiisoft\Injector\Injector;

require_once __DIR__ . '/HomeworkFixture.php';

final class OperationalMetricsTest extends HomeworkFixture
{
    private string|false $token;

    protected function setUp(): void
    {
        parent::setUp();
        $this->token = getenv('METRICS_TOKEN');
        putenv('METRICS_TOKEN=' . str_repeat('m', 32));
    }

    protected function tearDown(): void
    {
        putenv($this->token === false ? 'METRICS_TOKEN' : 'METRICS_TOKEN=' . $this->token);
        parent::tearDown();
    }

    public function testOutboxMetricsIncludeProcessingOnlyInTheGlobalQueueAndAgeFromOccurrence(): void
    {
        // Other fixtures may have queued work. This transaction is rolled back by HomeworkFixture.
        $this->db->createCommand("UPDATE core.outbox_events SET status='published', published_at=now()
            WHERE status IN ('pending','failed','processing')")->execute();
        $status = $this->container->get(OperationalStatus::class);
        $empty = $this->scrape();
        $all = 'platform_outbox_pending{plane="core",queue="all"}';
        $email = 'platform_outbox_pending{plane="core",queue="email"}';
        $dead = 'platform_outbox_dead{plane="core",queue="all"}';
        $oldest = 'platform_outbox_oldest_age_seconds{plane="core",queue="all"}';
        $oldestEmail = 'platform_outbox_oldest_age_seconds{plane="core",queue="email"}';
        self::assertSame(0, $empty[$all]);
        self::assertSame(0, $empty[$email]);
        self::assertArrayNotHasKey($oldest, $empty);
        self::assertArrayNotHasKey($oldestEmail, $empty);
        self::assertSame(['pendingEmailCount' => 0, 'oldestPendingAgeSeconds' => null], $status->emailBacklog());

        $this->db->createCommand(<<<'SQL'
            INSERT INTO core.outbox_events (producer_module, event_type, payload, status, occurred_at, available_at, locked_until)
            SELECT 'test', event_type, '{}', state::core.outbox_status, clock_timestamp() - age,
                clock_timestamp() + interval '1 day',
                CASE WHEN state='processing' THEN clock_timestamp() + interval '1 hour' END
            FROM (VALUES
                ('auth.account.created', 'processing', interval '4 hours'),
                ('auth.account.created', 'dead', interval '5 hours'),
                ('auth.email.verification.requested', 'published', interval '6 hours'),
                ('other.event', 'failed', interval '3 hours'),
                ('other.event', 'pending', interval '2 hours'),
                ('communication.email.requested', 'failed', interval '1 hour'),
                ('auth.password.reset.requested', 'pending', interval '45 minutes'),
                ('auth.email.verification.requested', 'pending', interval '30 minutes'),
                ('auth.account.created', 'pending', interval '15 minutes')
            ) AS events(event_type, state, age)
            SQL)->execute();
        $metrics = $this->scrape();
        self::assertSame(7, $metrics[$all]);
        self::assertSame(4, $metrics[$email]);
        self::assertSame($empty[$dead] + 1, $metrics[$dead]);
        self::assertEqualsWithDelta(14400, $metrics[$oldest], 10);
        self::assertEqualsWithDelta(3600, $metrics[$oldestEmail], 10);
        $backlog = $status->emailBacklog();
        self::assertSame(4, $backlog['pendingEmailCount']);
        self::assertEqualsWithDelta(3600, $backlog['oldestPendingAgeSeconds'], 10);
        self::assertSame($empty['platform_ready{plane="core"}'], $metrics['platform_ready{plane="core"}']);
        self::assertArrayNotHasKey('platform_metrics_error{plane="core",section="outbox"}', $metrics);
    }

    public function testPushDeliveriesAndSubscriptionsAreCountedByState(): void
    {
        $before = $this->scrape();
        $deliveries = [
            [], ['attempts' => 2, 'available_at' => gmdate(DATE_ATOM, time() - 900_000_000)],
            ['outcome' => 'sent', 'closed_at' => '2026-01-01T00:00:00Z'],
            ['outcome' => 'failed', 'closed_at' => '2026-01-01T00:00:00Z'],
            ['outcome' => 'skipped', 'closed_at' => '2026-01-01T00:00:00Z'],
            ['outcome' => 'expired', 'closed_at' => '2026-01-01T00:00:00Z'],
        ];
        // A new notification queues itself for every known device, so all notifications come first.
        $notifications = array_map(fn(): string => $this->notification($this->learner), $deliveries);
        $this->subscription($this->peer, ['revoked_at' => '2026-01-01T00:00:00Z']);
        foreach ($deliveries as $index => $columns) {
            $this->db->createCommand()->insert('notifications.push_deliveries', [
                'notification_id' => $notifications[$index], 'subscription_id' => $this->subscription($this->learner), ...$columns,
            ])->execute();
        }
        $after = $this->scrape();

        foreach ([
            'platform_notification_push_pending{plane="core"}' => 2,
            'platform_notification_push_attempts{plane="core"}' => 2,
            'platform_notification_push_delivery{plane="core",outcome="accepted"}' => 1,
            'platform_notification_push_delivery{plane="core",outcome="failed"}' => 1,
            'platform_notification_push_delivery{plane="core",outcome="skipped"}' => 1,
            'platform_notification_push_delivery{plane="core",outcome="expired"}' => 1,
            'platform_notification_push_subscriptions{plane="core",state="active"}' => 6,
            'platform_notification_push_subscriptions{plane="core",state="revoked"}' => 1,
        ] as $metric => $added) {
            self::assertArrayHasKey($metric, $before);
            self::assertSame($before[$metric] + $added, $after[$metric], $metric);
        }
        self::assertEqualsWithDelta(900_000_000, $after['platform_notification_push_oldest_age_seconds{plane="core"}'], 60);
        self::assertSame([], array_filter(array_keys($after), static fn(string $name): bool => str_starts_with($name, 'platform_metrics_error')));
    }

    public function testMetricsStayHiddenWithoutTheConfiguredToken(): void
    {
        $injector = $this->container->get(Injector::class);
        $action = $this->container->get(MetricsAction::class);
        foreach ([[], ['Authorization' => 'Bearer ' . str_repeat('x', 32)]] as $headers) {
            $response = $injector->invoke($action, ['request' => new ServerRequest(headers: $headers)]);
            self::assertSame(404, $response->getStatusCode());
        }
    }

    /** @return array<string, int> */
    private function scrape(): array
    {
        $response = $this->container->get(Injector::class)->invoke($this->container->get(MetricsAction::class), [
            'request' => new ServerRequest(headers: ['Authorization' => 'Bearer ' . str_repeat('m', 32)]),
        ]);
        self::assertSame(200, $response->getStatusCode());
        $metrics = [];
        foreach (explode("\n", trim((string) $response->getBody())) as $line) {
            if (!str_starts_with($line, '#')) {
                $separator = strrpos($line, ' ');
                $metrics[substr($line, 0, $separator)] = (int) substr($line, $separator + 1);
            }
        }
        return $metrics;
    }

    private function notification(array $person): string
    {
        $id = $this->id();
        $this->db->createCommand()->insert('notifications.items', [
            'id' => $id, 'organization_id' => $this->teacher->organizationId, 'person_id' => $person['personId'],
            'category' => 'system', 'kind' => 'metrics_fixture',
        ])->execute();
        return $id;
    }

    /** @param array<string, string> $columns */
    private function subscription(array $person, array $columns = []): string
    {
        $id = $this->id();
        $this->db->createCommand()->insert('notifications.push_subscriptions', [
            'id' => $id, 'account_id' => $person['accountId'], 'person_id' => $person['personId'],
            'organization_id' => $this->teacher->organizationId, 'endpoint' => 'https://push.example.test/' . $id, ...$columns,
        ])->execute();
        return $id;
    }
}
