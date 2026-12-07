<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Environment;
use App\Notifications\Application\BillingNotificationEvent;
use App\Notifications\Application\BillingNotificationFeedClient;
use App\Notifications\Application\BillingNotificationService;
use App\Notifications\Application\BillingNotificationSynchronizer;
use App\PlatformRuntime\InstallationRepository;
use App\PlatformRuntime\RuntimeSecretResolver;
use PHPUnit\Framework\TestCase;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Transaction\TransactionInterface;
use Yiisoft\Yii\Runner\Http\HttpApplicationRunner;

final class BillingNotificationsTest extends TestCase
{
    private ConnectionInterface $db;
    private TransactionInterface $transaction;
    private BillingNotificationService $inbox;
    private InstallationRepository $installations;
    private string $orgId;
    private string $adminPersonId;
    private string $adminAccountId;

    protected function setUp(): void
    {
        require_once dirname(__DIR__) . '/bootstrap.php';
        Environment::prepare();
        $container = (new HttpApplicationRunner(rootPath: dirname(__DIR__, 2), environment: Environment::appEnv()))
            ->getContainer();
        $this->db = $container->get(ConnectionInterface::class);
        $this->inbox = $container->get(BillingNotificationService::class);
        $this->installations = $container->get(InstallationRepository::class);
        $this->transaction = $this->db->beginTransaction();
        $this->db->createCommand(
            "INSERT INTO platform_runtime.installations
                (singleton_key, deployment_mode, environment, application_version, release_id, release_channel, status)
             VALUES (1, 'dedicated', 'test', '27.0.0-test', 'test-release', 'stable', 'provisioned')
             ON CONFLICT (singleton_key) DO NOTHING",
        )->execute();

        $this->orgId = (string) $this->db->createCommand(
            "INSERT INTO core.organizations (code, name) VALUES ('billing-notifications-" . bin2hex(random_bytes(4)) . "', 'Billing Notifications') RETURNING id::text",
        )->queryScalar();
        $this->adminPersonId = (string) $this->db->createCommand(
            "INSERT INTO core.persons (given_name, family_name, display_name) VALUES ('Billing', 'Admin', 'Billing Admin') RETURNING id::text",
        )->queryScalar();
        $this->adminAccountId = (string) $this->db->createCommand(
            "INSERT INTO core.accounts (person_id, account_type, status, label) VALUES (CAST(:person AS uuid), 'human', 'active', 'billing admin') RETURNING id::text",
            [':person' => $this->adminPersonId],
        )->queryScalar();
        $this->db->createCommand(
            "INSERT INTO core.account_roles (account_id, role_id) SELECT CAST(:account AS uuid), id FROM core.roles WHERE code = 'core.admin'",
            [':account' => $this->adminAccountId],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (CAST(:org AS uuid), CAST(:person AS uuid))',
            [':org' => $this->orgId, ':person' => $this->adminPersonId],
        )->execute();
    }

    protected function tearDown(): void
    {
        $this->transaction?->rollBack();
        parent::tearDown();
    }

    public function testBillingEventIsDeliveredOnlyToAdministratorsAndIsIdempotent(): void
    {
        $event = BillingNotificationEvent::tryFromFeed($this->item(10, 'invoice.created', [
            'invoice_id' => '018f2892-bbbb-7bbb-8bbb-222222222222',
            'currency' => 'RUB',
            'total_minor' => 12345,
        ]));
        self::assertNotNull($event);
        self::assertSame(1, $this->inbox->ingest($event));
        self::assertSame(0, $this->inbox->ingest($event));
        $rows = $this->db->createCommand(
            "SELECT category, kind, priority, event_key, title, body FROM notifications.items
             WHERE person_id = CAST(:person AS uuid) AND event_key = :key",
            [':person' => $this->adminPersonId, ':key' => 'billing:' . $event->eventId],
        )->queryAll();
        self::assertCount(1, $rows);
        self::assertSame('billing', $rows[0]['category']);
        self::assertSame('billing.invoice.created', $rows[0]['kind']);
        self::assertSame('normal', $rows[0]['priority']);
        self::assertStringContainsString('123.45 RUB', (string) $rows[0]['body']);
        self::assertStringNotContainsString('secret', (string) $rows[0]['body']);
    }

    public function testSynchronizerAdvancesCursorAndDeduplicatesRepeatedEvents(): void
    {
        $eventA = $this->item(101, 'payment.succeeded', ['amount_minor' => 500, 'currency' => 'RUB']);
        $eventB = $this->item(102, 'payment.failed', ['amount_minor' => 500, 'currency' => 'RUB']);
        $feed = new class ([$eventA, $eventB]) implements BillingNotificationFeedClient {
            /** @var list<int> */
            public array $calls = [];
            /** @param list<array<string, mixed>> $events */
            public function __construct(private array $events) {}
            public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array
            {
                $this->calls[] = $after;
                return ['events' => $this->events, 'next_cursor' => '102'];
            }
        };
        $secretRef = 'env:TEST_BILLING_NOTIFICATION_CREDENTIAL';
        putenv('TEST_BILLING_NOTIFICATION_CREDENTIAL=' . '018f2892-aaaa-7aaa-8aaa-111111111111.' . str_repeat('A', 43));
        try {
            $sync = new BillingNotificationSynchronizer(
                $feed,
                $this->inbox,
                $this->db,
                $this->installations,
                new RuntimeSecretResolver(),
                'https://control.example.test',
                $secretRef,
            );
            self::assertTrue($sync->configured());
            self::assertSame(2, $sync->sync(100));
            self::assertSame(0, $sync->sync(100));
            self::assertSame([0, 102], $feed->calls);
            $count = $this->db->createCommand(
                "SELECT count(*) FROM notifications.items WHERE person_id = CAST(:person AS uuid)
                   AND event_key IN (:a, :b)",
                [
                    ':person' => $this->adminPersonId,
                    ':a' => 'billing:' . $eventA['event_id'],
                    ':b' => 'billing:' . $eventB['event_id'],
                ],
            )->queryScalar();
            self::assertSame(2, (int) $count);
            $cursor = $this->db->createCommand(
                'SELECT last_cursor FROM notifications.billing_feed_cursor WHERE installation_id = CAST(:id AS uuid)',
                [':id' => $this->installations->localId()],
            )->queryScalar();
            self::assertSame(102, (int) $cursor);
        } finally {
            putenv('TEST_BILLING_NOTIFICATION_CREDENTIAL');
        }
    }

    /** @param array<string, mixed> $data
     *  @return array<string, mixed> */
    private function item(int $cursor, string $type, array $data): array
    {
        return [
            'cursor' => (string) $cursor,
            'event_id' => sprintf('018f2892-cccc-7ccc-8ccc-%012d', $cursor),
            'event_type' => $type,
            'occurred_at' => '2026-12-07T10:00:00Z',
            'data' => $data,
        ];
    }
}
