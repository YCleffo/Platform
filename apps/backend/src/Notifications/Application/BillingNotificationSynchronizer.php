<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class BillingNotificationSynchronizer
{
    public function __construct(
        private BillingNotificationService $inbox,
        private ConnectionInterface $db,
        private BillingNotificationRecipientPolicy $recipients,
    ) {}

    public function configured(): bool
    {
        return $this->recipients->configured();
    }

    public function sync(int $limit = 100): int
    {
        if (!$this->configured()) {
            throw new DomainException('Billing notification sync is not configured.');
        }
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Invalid billing notification batch limit.');
        }
        if (!$this->inbox->enabled()) {
            return 0;
        }
        $binding = $this->recipients->current();
        if ($binding === null) {
            return 0;
        }
        $cursor = $this->cursor($binding);
        $page = $this->recipients->pull($cursor, $limit);
        if (!array_key_exists('recipient', $page)) {
            throw new DomainException('Missing billing recipient from the event page.');
        }
        if (BillingNotificationBinding::fromFeed($page['recipient']) != $binding) {
            // A link changed between reading the cursor and pulling. The next cycle starts on its own cursor.
            return 0;
        }
        $events = $page['events'] ?? null;
        if (!is_array($events)) {
            throw new DomainException('Invalid billing event response.');
        }
        $processed = 0;
        $lastCursor = $cursor;
        foreach ($events as $item) {
            if (!is_array($item)) {
                throw new DomainException('Invalid billing event entry.');
            }
            /** @var array<string, mixed> $item */
            $event = BillingNotificationEvent::tryFromFeed($item);
            if ($event === null) {
                throw new DomainException('Billing event violates the canonical contract.');
            }
            if ($event->cursor <= $lastCursor) {
                continue;
            }
            $this->db->transaction(function () use ($event, $binding): void {
                $this->inbox->ingest($binding, $event);
                $this->advanceCursor($binding, $event->cursor);
            });
            $lastCursor = $event->cursor;
            ++$processed;
        }
        return $processed;
    }

    private function cursor(BillingNotificationBinding $binding): int
    {
        $value = $this->db->createCommand(
            'SELECT last_cursor FROM notifications.billing_feed_cursor WHERE installation_id = CAST(:id AS uuid) AND binding_id = CAST(:binding AS uuid)',
            [':id' => $binding->installationId, ':binding' => $binding->id],
        )->queryScalar();
        return is_numeric($value) ? max($binding->startCursor, (int) $value) : $binding->startCursor;
    }

    private function advanceCursor(BillingNotificationBinding $binding, int $cursor): void
    {
        $this->db->createCommand(
            'INSERT INTO notifications.billing_feed_cursor (installation_id, last_cursor, binding_id)
             VALUES (CAST(:id AS uuid), :cursor, CAST(:binding AS uuid))
             ON CONFLICT (installation_id) DO UPDATE
             SET last_cursor = CASE WHEN notifications.billing_feed_cursor.binding_id = EXCLUDED.binding_id
                 THEN GREATEST(notifications.billing_feed_cursor.last_cursor, EXCLUDED.last_cursor) ELSE EXCLUDED.last_cursor END,
                 binding_id = EXCLUDED.binding_id,
                 updated_at = now()',
            [':id' => $binding->installationId, ':binding' => $binding->id, ':cursor' => $cursor],
        )->execute();
    }
}
