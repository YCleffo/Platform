<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Bounded, idempotent cleanup of notification transport metadata.
 *
 * User-visible notification history is intentionally never removed here.
 */
final readonly class NotificationMaintenanceService
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return array{deliveries:int, subscriptions:int} */
    public function cleanup(int $limit = 5000): array
    {
        $limit = max(1, min(20000, $limit));
        $deliveries = $this->db->createCommand(
            'DELETE FROM notifications.push_deliveries
             WHERE ctid IN (
                 SELECT ctid FROM notifications.push_deliveries
                 WHERE closed_at IS NOT NULL AND closed_at < now() - interval \'90 days\'
                 LIMIT :limit
             )',
            [':limit' => $limit],
        )->execute();
        $subscriptions = $this->db->createCommand(
            'DELETE FROM notifications.push_subscriptions
             WHERE ctid IN (
                 SELECT ctid FROM notifications.push_subscriptions
                 WHERE revoked_at IS NOT NULL AND revoked_at < now() - interval \'90 days\'
                 LIMIT :limit
             )',
            [':limit' => $limit],
        )->execute();
        return ['deliveries' => $deliveries, 'subscriptions' => $subscriptions];
    }
}
