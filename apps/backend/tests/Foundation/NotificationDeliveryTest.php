<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Notifications\Application\NotificationAccess;
use App\Notifications\Application\NotificationEmailDelivery;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;

require_once __DIR__ . '/ManagedInstallationFixture.php';

final class NotificationDeliveryTest extends ManagedInstallationFixture
{
    private string|false $originalBase;
    private NotificationsService $notifications;

    protected function setUp(): void
    {
        parent::setUp();
        $this->applyEntitlements(['module.notifications' => true]);
        $this->notifications = $this->container->get(NotificationsService::class);
        $this->originalBase = getenv('NOTIFICATIONS_EMAIL_LINK_BASE');
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE=https://platform.test');
    }

    protected function tearDown(): void
    {
        if (isset($this->originalBase)) {
            putenv($this->originalBase === false ? 'NOTIFICATIONS_EMAIL_LINK_BASE' : 'NOTIFICATIONS_EMAIL_LINK_BASE=' . $this->originalBase);
        }
        parent::tearDown();
    }

    public function testBatchSelectsOneVerifiedAddressPerEligiblePersonWithLocalPreferencesAndNoReplay(): void
    {
        [$org, $first, $account] = $this->admin();
        [, $second, $other] = $this->admin();
        [, $outside, $foreign] = $this->admin();
        $this->db->createCommand(
            'INSERT INTO core.organization_memberships (organization_id, person_id) VALUES (:org, :second)',
            [':org' => $org, ':second' => $second],
        )->execute();
        $this->db->createCommand("UPDATE core.accounts SET locale='en-US' WHERE id=:id", [':id' => $account])->execute();
        $this->address($account, 'preferred@example.test', true, '2026-01-01');
        $this->address($account, 'newer@example.test', false, '2026-02-01');
        $this->address($other, 'unverified@example.test', true, null);
        $this->address($other, 'older@example.test', false, '2026-01-01');
        $this->address($other, 'recent@example.test', false, '2026-02-01');
        $this->address($foreign, 'outside@example.test', true, '2026-01-01');
        $this->preference($account, NotificationAccess::ZERO_ORG, false, false, false);
        $this->preference($account, $org, true, false, true);
        $this->preference($other, NotificationAccess::ZERO_ORG, true, true, true);
        $this->preference($foreign, NotificationAccess::ZERO_ORG, true, true, true);

        $request = new NotificationRequest('homework', 'homework_published', 'Homework', eventKey: 'delivery:test');
        $batch = fn(): array => $this->notifications->notifyBatch($org, [$first, $second, $first, $outside], $request);
        $events = $batch();
        self::assertCount(2, $events);
        self::assertSame([], $batch());
        $byPerson = [];
        foreach ($events as $event) {
            $byPerson[$event->targetPersonIds[0]] = $event;
        }
        self::assertFalse($byPerson[$first]->payload['present']);
        self::assertTrue($byPerson[$second]->payload['present']);
        self::assertSame([['address' => 'preferred@example.test', 'locale' => 'en-US']], $this->emails($byPerson[$first]->aggregateId));
        self::assertSame(['recent@example.test'], array_column($this->emails($byPerson[$second]->aggregateId), 'address'));

        $this->preference($other, $org, false, false, false);
        $targeted = new NotificationRequest('homework', 'homework_published', 'Scoped', accountId: $other);
        self::assertSame([], $this->notifications->notifyBatch($org, [$first, $second], $targeted));
    }

    public function testQueueRechecksMembershipAccountEmailAndPreferenceBeforeWritingToOutbox(): void
    {
        [$org, $person, $account] = $this->admin();
        $this->address($account, 'member@example.test', true, '2026-02-01');
        $this->preference($account, NotificationAccess::ZERO_ORG, true, true, true);
        $request = new NotificationRequest('homework', 'homework_published', 'Member', accountId: $account);
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE');
        $notice = $this->notifications->notify($org, $person, $request);
        self::assertIsArray($notice);
        $id = $notice['id'];
        self::assertSame([], $this->emails($id));
        putenv('NOTIFICATIONS_EMAIL_LINK_BASE=https://platform.test');
        $delivery = $this->container->get(NotificationEmailDelivery::class);
        foreach ([
            ["UPDATE core.organization_memberships SET status='left', left_at=now() WHERE person_id=:id", $person],
            ['UPDATE core.accounts SET disabled_at=now() WHERE id=:id', $account],
            ['UPDATE core.accounts SET archived_at=now() WHERE id=:id', $account],
            ['UPDATE core.auth_identifiers SET verified_at=NULL WHERE account_id=:id', $account],
            ['UPDATE notifications.preferences SET email=false WHERE account_id=:id', $account],
        ] as [$sql, $target]) {
            $tx = $this->db->beginTransaction();
            try {
                self::assertSame(1, $this->db->createCommand($sql, [':id' => $target])->execute());
                $delivery->queue($id, $org, $person, $request);
                self::assertSame([], $this->emails($id), $sql);
            } finally {
                $tx->rollBack();
            }
        }
        $delivery->queue($id, $org, $person, $request);
        self::assertSame(['member@example.test'], array_column($this->emails($id), 'address'));
    }

    private function address(string $account, string $value, bool $primary, ?string $verified): void
    {
        $this->db->createCommand(
            "INSERT INTO core.auth_identifiers (account_id, identifier_type, value, normalized_value, is_primary, verified_at)
             VALUES (:account, 'email', :value, :value, :primary, :verified)",
            [':account' => $account, ':value' => $value, ':primary' => $primary, ':verified' => $verified],
        )->execute();
    }

    private function preference(string $account, string $org, bool $inbox, bool $realtime, bool $email): void
    {
        $this->db->createCommand(
            "INSERT INTO notifications.preferences (account_id, organization_id, category, in_app, realtime, email)
             VALUES (:account, :org, 'homework', :inbox, :realtime, :email)",
            [':account' => $account, ':org' => $org, ':inbox' => $inbox, ':realtime' => $realtime, ':email' => $email],
        )->execute();
    }

    /** @return list<array{address: string, locale: string}> */
    private function emails(string $id): array
    {
        return $this->db->createCommand(
            "SELECT payload->'recipient'->>'address' AS address, payload->>'locale' AS locale
             FROM core.outbox_events WHERE aggregate_id=:id AND event_type='communication.email.requested'",
            [':id' => $id],
        )->queryAll();
    }
}
