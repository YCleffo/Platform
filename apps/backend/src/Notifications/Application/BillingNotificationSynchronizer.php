<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\PlatformRuntime\InstallationRepository;
use App\PlatformRuntime\RuntimeSecretResolver;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class BillingNotificationSynchronizer
{
    public function __construct(
        private BillingNotificationFeedClient $feed,
        private BillingNotificationService $inbox,
        private ConnectionInterface $db,
        private InstallationRepository $installations,
        private RuntimeSecretResolver $secrets,
        private string $controlPlaneUrl,
        private string $credentialReference,
    ) {}

    public function configured(): bool
    {
        return $this->controlPlaneUrl !== '' && $this->credentialReference !== '';
    }

    public function sync(int $limit = 100): int
    {
        if (!$this->configured()) {
            throw new DomainException('Billing notification sync is not configured.');
        }
        if ($limit < 1 || $limit > 100) {
            throw new DomainException('Invalid billing notification batch limit.');
        }
        $installationId = $this->installations->localId();
        $cursor = $this->cursor($installationId);
        $secret = $this->secrets->deploymentCredential($this->credentialReference);
        $page = $this->feed->pull($this->controlPlaneUrl, 'Service ' . $secret, $cursor, $limit);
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
            $this->db->transaction(function () use ($event, $installationId): void {
                $this->inbox->ingest($event);
                $this->advanceCursor($installationId, $event->cursor);
            });
            $lastCursor = $event->cursor;
            ++$processed;
        }
        return $processed;
    }

    private function cursor(string $installationId): int
    {
        $value = $this->db->createCommand(
            'SELECT last_cursor FROM notifications.billing_feed_cursor WHERE installation_id = CAST(:id AS uuid)',
            [':id' => $installationId],
        )->queryScalar();
        return is_numeric($value) ? max(0, (int) $value) : 0;
    }

    private function advanceCursor(string $installationId, int $cursor): void
    {
        $this->db->createCommand(
            'INSERT INTO notifications.billing_feed_cursor (installation_id, last_cursor)
             VALUES (CAST(:id AS uuid), :cursor)
             ON CONFLICT (installation_id) DO UPDATE
             SET last_cursor = GREATEST(notifications.billing_feed_cursor.last_cursor, EXCLUDED.last_cursor),
                 updated_at = now()',
            [':id' => $installationId, ':cursor' => $cursor],
        )->execute();
    }
}
