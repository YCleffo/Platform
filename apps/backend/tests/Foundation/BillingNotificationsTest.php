<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Account\Application\AccountPreferencesRepository;
use App\Core\Auth\Application\AuthIdentifierNormalizer;
use App\Core\Auth\Application\IdentifierRepository;
use App\Core\Auth\Application\AuthenticationPayloadCipher;
use App\Core\Communication\Application\EmailOutboxPolicy;
use App\Core\Communication\Application\EmailOutboxProcessor;
use App\Core\Communication\Application\EmailSenderInterface;
use App\Core\Communication\Application\TemplateRendererInterface;
use App\Core\Communication\Domain\EmailDeliveryResult;
use App\Core\Communication\Domain\EmailMessage;
use App\Core\Internationalization\Application\SupportedLocales;
use App\Core\Messaging\Application\OutboxPublisher;
use App\Core\Module\Application\ModuleRepository;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Notifications\Application\BillingNotificationBinding;
use App\Notifications\Application\BillingNotificationEvent;
use App\Notifications\Application\BillingNotificationFeedClient;
use App\Notifications\Application\BillingNotificationService;
use App\Notifications\Application\BillingNotificationSynchronizer;
use App\Notifications\Application\BillingNotificationRecipientPolicy;
use App\Notifications\Application\NotificationsService;
use App\Notifications\Application\NotificationContent;
use App\Notifications\Application\NotificationEmailGuard;
use App\Notifications\Application\NotificationAccess;
use App\Notifications\Application\WebPushDelivery;
use App\PlatformRuntime\RuntimeSecretResolver;
use Minishlink\WebPush\VAPID;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class BillingNotificationsTest extends ManagedInstallationFixture
{
    private string $orgId;
    private string $adminPersonId;
    private string $adminAccountId;
    private string $neighborOrgId;
    private string $neighborPersonId;
    private string $neighborAccountId;
    private PermissionService $permissions;
    private NotificationsService $notifications;
    /** @var array<string, string> */
    private array $binding;

    protected function setUp(): void
    {
        parent::setUp();
        $this->applyEntitlements(['module.notifications' => true]);
        $this->permissions = $this->container->get(PermissionService::class);
        $this->notifications = $this->container->get(NotificationsService::class);

        [$this->orgId, $this->adminPersonId, $this->adminAccountId] = $this->admin();
        [$this->neighborOrgId, $this->neighborPersonId, $this->neighborAccountId] = $this->admin();
        $this->binding = [
            'binding_id' => '018f2892-aaaa-7aaa-8aaa-111111111111',
            'deployment_id' => '018f2892-aaaa-7aaa-8aaa-222222222222',
            'installation_id' => $this->installations->localId(),
            'organization_id' => $this->orgId,
            'account_id' => $this->adminAccountId,
            'start_cursor' => '9',
        ];
        $this->db->createCommand(<<<'SQL'
INSERT INTO notifications.billing_recipient_consents (binding_id, installation_id, organization_id, account_id)
VALUES (CAST(:binding_id AS uuid), CAST(:installation_id AS uuid), CAST(:organization_id AS uuid), CAST(:account_id AS uuid))
SQL, [':binding_id' => $this->binding['binding_id'], ':installation_id' => $this->binding['installation_id'],
            ':organization_id' => $this->orgId, ':account_id' => $this->adminAccountId])->execute();
    }

    protected function tearDown(): void
    {
        putenv('TEST_BILLING_NOTIFICATION_CREDENTIAL');
        parent::tearDown();
    }

    public function testBillingRecipientRequiresTheCurrentHumanAccountMemberAndPermission(): void
    {
        $policy = $this->policy($this->feed([]));
        $person = fn(): ?string => $policy->person($this->orgId, $this->adminAccountId);
        self::assertSame($this->adminPersonId, $person());
        self::assertNull($policy->person($this->neighborOrgId, $this->adminAccountId));
        self::assertNull($policy->person($this->orgId, $this->neighborAccountId));
        self::assertNull($policy->person($this->orgId, 'bad'));
        $this->db->createCommand("UPDATE core.accounts SET locked_until=now()+interval '1 hour' WHERE id=:account", [
            ':account' => $this->adminAccountId,
        ])->execute();
        // A temporary login lock is distinct from a disabled account.
        self::assertSame($this->adminPersonId, $person());
        foreach ([
            ['UPDATE core.accounts SET disabled_at=now() WHERE id=:id', $this->adminAccountId],
            ['UPDATE core.accounts SET archived_at=now() WHERE id=:id', $this->adminAccountId],
            ["UPDATE core.accounts SET status='disabled' WHERE id=:id", $this->adminAccountId],
            ["UPDATE core.persons SET status='archived', archived_at=now() WHERE id=:id", $this->adminPersonId],
            ["UPDATE core.organization_memberships SET status='left', left_at=now() WHERE person_id=:id", $this->adminPersonId],
            ["UPDATE core.organizations SET status='archived', archived_at=now() WHERE id=:id", $this->orgId],
            ['DELETE FROM core.account_roles WHERE account_id=:id', $this->adminAccountId],
        ] as [$sql, $id]) {
            $tx = $this->db->beginTransaction();
            try {
                self::assertSame(1, $this->db->createCommand($sql, [':id' => $id])->execute());
                self::assertNull($person(), $sql);
            } finally {
                $tx->rollBack();
            }
            self::assertSame($this->adminPersonId, $person());
        }
    }

    public function testAddressDiscoveryIsPersonalAndRemoteConfirmationAloneCannotEnableDelivery(): void
    {
        $feed = $this->feed([]);
        $policy = $this->policy($feed);
        $id = $this->binding['binding_id'];
        self::assertNull($policy->status($this->neighborOrgId, $this->adminAccountId));
        self::assertSame([
            'address' => implode(':', [$this->installations->localId(), $this->neighborOrgId, $this->neighborAccountId]),
            'bindingId' => null,
            'status' => 'none',
        ], $policy->status($this->neighborOrgId, $this->neighborAccountId));
        $status = fn() => $policy->status($this->orgId, $this->adminAccountId);
        self::assertSame('confirmed', $status()['status']);
        self::assertSame($id, $status()['bindingId']);
        $this->db->createCommand('DELETE FROM notifications.billing_recipient_consents WHERE binding_id = CAST(:id AS uuid)', [':id' => $id])->execute();
        self::assertSame('pending', $status()['status']);
        self::assertNull($policy->current());
        self::assertFalse($policy->change($id, $this->neighborOrgId, $this->neighborAccountId, false));
        self::assertTrue($policy->change($id, $this->orgId, $this->adminAccountId, false));
        self::assertSame('confirmed', $status()['status']);
        $this->db->createCommand('UPDATE notifications.billing_recipient_consents SET revoked_at = now() WHERE binding_id = CAST(:id AS uuid)', [':id' => $id])->execute();
        self::assertSame('revoking', $status()['status']);
        self::assertNull($policy->current());
        self::assertTrue($policy->change($id, $this->orgId, $this->adminAccountId, true));
        self::assertSame('none', $status()['status']);
    }

    public function testBillingEventIsDeliveredOnlyToTheConfirmedAccountAndIsIdempotent(): void
    {
        $event = BillingNotificationEvent::tryFromFeed($this->item(10, 'invoice.created', [
            'invoice_id' => '018f2892-bbbb-7bbb-8bbb-222222222222',
            'currency' => 'RUB',
            'total_minor' => 12345,
        ]));
        self::assertNotNull($event);
        $policy = $this->policy($this->feed([]));
        $inbox = new BillingNotificationService($policy, $this->notifications);
        $binding = BillingNotificationBinding::fromFeed($this->binding);
        self::assertNotNull($binding);
        self::assertSame(1, $inbox->ingest($binding, $event));
        self::assertSame(0, $inbox->ingest($binding, $event));
        $rows = $this->db->createCommand(
            "SELECT category, kind, priority, event_key, title, body, account_id::text, organization_id::text FROM notifications.items
             WHERE event_key = :key",
            [':key' => 'billing:' . $event->eventId],
        )->queryAll();
        self::assertCount(1, $rows);
        self::assertSame('billing', $rows[0]['category']);
        self::assertSame('billing.invoice.created', $rows[0]['kind']);
        self::assertSame('normal', $rows[0]['priority']);
        self::assertStringContainsString('123.45 RUB', (string) $rows[0]['body']);
        self::assertStringNotContainsString('secret', (string) $rows[0]['body']);
        self::assertSame($this->adminAccountId, $rows[0]['account_id']);
        self::assertSame($this->orgId, $rows[0]['organization_id']);
    }

    public function testSynchronizerAdvancesCursorAndDeduplicatesRepeatedEvents(): void
    {
        $eventA = $this->item(101, 'payment.succeeded', ['amount_minor' => 500, 'currency' => 'RUB']);
        $eventB = $this->item(102, 'payment.failed', ['amount_minor' => 500, 'currency' => 'RUB']);
        $feed = $this->feed([$eventA, $eventB]);
        $policy = $this->policy($feed);
        $sync = new BillingNotificationSynchronizer(new BillingNotificationService($policy, $this->notifications), $this->db, $policy);
        self::assertTrue($sync->configured());
        $modules = $this->container->get(ModuleRepository::class);
        $modules->setEnabled('notifications', false);
        self::assertSame(0, $sync->sync(100));
        self::assertSame([], $feed->calls);
        $modules->setEnabled('notifications', true);
        self::assertSame(2, $sync->sync(100));
        self::assertSame(0, $sync->sync(100));
        self::assertSame([9, 102], $feed->calls);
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
    }

    public function testMissingConsentAndRevocationFailClosed(): void
    {
        $event = $this->item(105, 'invoice.created', ['amount_minor' => 500, 'currency' => 'RUB']);
        $feed = $this->feed([$event]);
        $policy = $this->policy($feed);
        $sync = new BillingNotificationSynchronizer(new BillingNotificationService($policy, $this->notifications), $this->db, $policy);
        self::assertSame(1, $sync->sync());
        self::assertTrue($policy->noticeAllowed($this->binding['binding_id'], $this->orgId, $this->adminAccountId));
        self::assertFalse($policy->noticeAllowed($this->binding['binding_id'], $this->neighborOrgId, $this->neighborAccountId));
        $feed->binding = null;
        self::assertSame(0, $sync->sync());
        self::assertFalse($policy->noticeAllowed($this->binding['binding_id'], $this->orgId, $this->adminAccountId));
        self::assertNull($policy->visibleBinding($this->orgId, $this->adminAccountId));
        $feed->binding = $this->binding;
        $this->db->createCommand('UPDATE notifications.billing_recipient_consents SET revoked_at = now()')->execute();
        self::assertSame(0, $sync->sync());
        self::assertNull($policy->visibleBinding($this->orgId, $this->adminAccountId));
    }

    public function testActiveCommercialBindingStillRequiresLocalRecipientConsent(): void
    {
        $this->db->createCommand(
            'DELETE FROM notifications.billing_recipient_consents WHERE binding_id = CAST(:id AS uuid)',
            [':id' => $this->binding['binding_id']],
        )->execute();
        $policy = $this->policy($this->feed([]));
        self::assertNull($policy->current());
        self::assertFalse($policy->change($this->binding['binding_id'], $this->neighborOrgId, $this->neighborAccountId, false));
        self::assertNull($policy->current());
        self::assertTrue($policy->change($this->binding['binding_id'], $this->orgId, $this->adminAccountId, false));
        self::assertSame($this->binding['binding_id'], $policy->current()?->id);
        self::assertTrue($policy->change($this->binding['binding_id'], $this->orgId, $this->adminAccountId, true));
        self::assertNull($policy->current());
    }

    public function testFailureBeforeCursorCommitDoesNotLeaveInboxOrCursor(): void
    {
        $event = $this->item(106, 'invoice.created', ['amount_minor' => 500, 'currency' => 'RUB']);
        $feed = $this->feed([$event]);
        $policy = $this->policy($feed);
        $sync = new BillingNotificationSynchronizer(new BillingNotificationService($policy, $this->notifications), $this->db, $policy);
        $this->db->createCommand('ALTER TABLE notifications.billing_feed_cursor ADD CONSTRAINT billing_test_failure CHECK (last_cursor <> 106)')->execute();
        try {
            $sync->sync();
            self::fail('Expected cursor write to fail');
        } catch (\Yiisoft\Db\Exception\Exception) {
            self::assertSame(0, (int) $this->db->createCommand(
                'SELECT count(*) FROM notifications.items WHERE event_key = :key',
                [':key' => 'billing:' . $event['event_id']],
            )->queryScalar());
        } finally {
            $this->db->createCommand('ALTER TABLE notifications.billing_feed_cursor DROP CONSTRAINT billing_test_failure')->execute();
        }
        self::assertSame(1, $sync->sync());
        self::assertSame([9, 9], $feed->calls);
    }

    public function testPendingEmailAndPushAreSkippedAfterRevocationAndNeverAddressNeighbor(): void
    {
        $keys = VAPID::createVapidKeys();
        $environment = [
            'NOTIFICATIONS_EMAIL_LINK_BASE' => 'https://platform.test',
            'WEB_PUSH_ENABLED' => '1',
            'WEB_PUSH_ALLOWED_HOSTS' => 'push.example.test',
            'WEB_PUSH_VAPID_SUBJECT' => 'mailto:notifications@example.test',
            'WEB_PUSH_VAPID_PUBLIC_KEY' => $keys['publicKey'],
            'WEB_PUSH_VAPID_PRIVATE_KEY' => $keys['privateKey'],
        ];
        $original = [];
        foreach ($environment as $key => $value) {
            $original[$key] = getenv($key);
            putenv($key . '=' . $value);
        }
        try {
            foreach ([
                [$this->adminAccountId, $this->adminPersonId, $this->orgId, 'bound@example.test'],
                [$this->neighborAccountId, $this->neighborPersonId, $this->neighborOrgId, 'neighbor@example.test'],
            ] as [$account, $person, $organization, $address]) {
                $this->db->createCommand(<<<'SQL'
INSERT INTO core.auth_identifiers (account_id, identifier_type, value, normalized_value, is_primary, verified_at)
VALUES (CAST(:account AS uuid), 'email', :address, :address, true, now())
SQL, [':account' => $account, ':address' => $address])->execute();
                $this->db->createCommand(<<<'SQL'
INSERT INTO notifications.preferences (account_id, organization_id, category, in_app, realtime, web_push, email, sound)
VALUES (CAST(:account AS uuid), CAST(:org AS uuid), 'billing', true, true, true, true, false)
SQL, [':account' => $account, ':org' => $organization])->execute();
                $this->db->createCommand(<<<'SQL'
INSERT INTO notifications.push_subscriptions (account_id, person_id, organization_id, endpoint)
VALUES (CAST(:account AS uuid), CAST(:person AS uuid), CAST(:org AS uuid), :endpoint)
SQL, [':account' => $account, ':person' => $person, ':org' => $organization, ':endpoint' => 'https://push.example.test/' . $account])->execute();
            }
            $event = $this->item(109, 'invoice.created', ['amount_minor' => 500, 'currency' => 'RUB']);
            $feed = $this->feed([$event]);
            $policy = $this->policy($feed);
            $sync = new BillingNotificationSynchronizer(new BillingNotificationService($policy, $this->notifications), $this->db, $policy);
            self::assertSame(1, $sync->sync());
            $noticeId = $this->db->createCommand(
                'SELECT id::text FROM notifications.items WHERE event_key = :key',
                [':key' => 'billing:' . $event['event_id']],
            )->queryScalar();
            self::assertIsString($noticeId);
            $queuedEmails = $this->db->createCommand(<<<'SQL'
SELECT payload->'recipient'->>'address' FROM core.outbox_events
WHERE producer_module = 'core.notifications' AND aggregate_id = :id
SQL, [':id' => $noticeId])->queryColumn();
            self::assertSame(['bound@example.test'], $queuedEmails);
            $pushAccounts = $this->db->createCommand(<<<'SQL'
SELECT s.account_id::text FROM notifications.push_deliveries d JOIN notifications.push_subscriptions s ON s.id = d.subscription_id
WHERE d.notification_id = CAST(:id AS uuid)
SQL, [':id' => $noticeId])->queryColumn();
            self::assertSame([$this->adminAccountId], $pushAccounts);

            $feed->binding = null;
            $sender = new class implements EmailSenderInterface {
                public int $calls = 0;
                public function send(EmailMessage $message): EmailDeliveryResult
                {
                    ++$this->calls;
                    return EmailDeliveryResult::success();
                }
            };
            $emails = new EmailOutboxProcessor(
                $this->container->get(OutboxPublisher::class),
                $this->container->get(TemplateRendererInterface::class),
                $sender,
                $this->container->get(EmailOutboxPolicy::class),
                $this->container->get(SupportedLocales::class),
                $this->container->get(AuthenticationPayloadCipher::class),
                new NotificationEmailGuard(
                    $this->db,
                    $policy,
                    $this->container->get(IdentifierRepository::class),
                    $this->container->get(AuthIdentifierNormalizer::class),
                    $this->container->get(NotificationAccess::class),
                ),
            );
            self::assertSame(1, $emails->process('billing-recipient-test', 1)->dead);
            self::assertSame(0, $sender->calls);
            self::assertTrue(WebPushDelivery::available());
            self::assertSame(1, (new WebPushDelivery(
                $this->db,
                $this->container->get(NotificationAccess::class),
                $policy,
                $this->container->get(AccountPreferencesRepository::class),
                $this->container->get(NotificationContent::class),
            ))->process(1));
            self::assertSame('skipped', $this->db->createCommand(
                'SELECT outcome FROM notifications.push_deliveries WHERE notification_id = CAST(:id AS uuid)',
                [':id' => $noticeId],
            )->queryScalar());
        } finally {
            foreach ($original as $key => $value) {
                putenv($value === false ? $key : $key . '=' . $value);
            }
        }
    }

    private function feed(array $events): BillingNotificationFeedClient
    {
        return new class ($this->binding, $events) implements BillingNotificationFeedClient {
            /** @var list<int> */
            public array $calls = [];
            public function __construct(public ?array $binding, private array $events) {}
            public function recipient(string $controlPlaneUrl, string $authorization): ?BillingNotificationBinding
            {
                return BillingNotificationBinding::fromFeed($this->binding);
            }
            public function proposal(string $controlPlaneUrl, string $authorization, array $identity): ?array
            {
                if ($this->binding === null || $identity != array_intersect_key($this->binding, $identity)) {
                    return null;
                }
                return ['binding_id' => $this->binding['binding_id'], 'confirmed' => true];
            }
            public function changeRecipient(string $controlPlaneUrl, string $authorization, array $identity, bool $revoke): bool
            {
                if ($this->binding === null || $identity != array_intersect_key($this->binding, $identity)) {
                    return false;
                }
                if ($revoke) {
                    $this->binding = null;
                }
                return true;
            }
            public function pull(string $controlPlaneUrl, string $authorization, int $after, int $limit): array
            {
                $this->calls[] = $after;
                return ['events' => $this->events, 'next_cursor' => '102', 'recipient' => $this->binding];
            }
        };
    }

    private function policy(BillingNotificationFeedClient $feed): BillingNotificationRecipientPolicy
    {
        putenv('TEST_BILLING_NOTIFICATION_CREDENTIAL=' . '018f2892-aaaa-7aaa-8aaa-111111111111.' . str_repeat('A', 43));
        return new BillingNotificationRecipientPolicy(
            $this->db,
            $this->container->get(OrganizationRepository::class),
            $this->permissions,
            $this->installations,
            new RuntimeSecretResolver(),
            $feed,
            'https://control.example.test',
            'env:TEST_BILLING_NOTIFICATION_CREDENTIAL',
        );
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
