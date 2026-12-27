<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/** Aggregate push transport state for operational metrics, without recipients or endpoints. */
final readonly class PushDeliveryStatus
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return array{pending:int, accepted:int, failed:int, expired:int, skipped:int, attempts:int, oldestPendingAgeSeconds:?int} */
    public function deliveries(): array
    {
        /** @var array<string, int|string|null> $row */
        $row = $this->db->createCommand(<<<'SQL'
            SELECT
                count(*) FILTER (WHERE outcome IS NULL AND closed_at IS NULL)::integer AS pending,
                count(*) FILTER (WHERE outcome = 'sent')::integer AS accepted,
                count(*) FILTER (WHERE outcome = 'failed')::integer AS failed,
                count(*) FILTER (WHERE outcome = 'expired')::integer AS expired,
                count(*) FILTER (WHERE outcome = 'skipped')::integer AS skipped,
                COALESCE(sum(attempts) FILTER (WHERE outcome IS NULL AND closed_at IS NULL), 0)::integer AS attempts,
                EXTRACT(EPOCH FROM (clock_timestamp() - min(available_at)
                    FILTER (WHERE outcome IS NULL AND closed_at IS NULL)))::integer AS oldest_age
            FROM notifications.push_deliveries
            SQL)->queryOne();
        return [
            'pending' => (int) $row['pending'],
            'accepted' => (int) $row['accepted'],
            'failed' => (int) $row['failed'],
            'expired' => (int) $row['expired'],
            'skipped' => (int) $row['skipped'],
            'attempts' => (int) $row['attempts'],
            'oldestPendingAgeSeconds' => $row['oldest_age'] === null ? null : (int) $row['oldest_age'],
        ];
    }

    /** @return array{active:int, revoked:int} */
    public function subscriptions(): array
    {
        /** @var array<string, int|string> $row */
        $row = $this->db->createCommand(<<<'SQL'
            SELECT count(*) FILTER (WHERE revoked_at IS NULL)::integer AS active,
                   count(*) FILTER (WHERE revoked_at IS NOT NULL)::integer AS revoked
            FROM notifications.push_subscriptions
            SQL)->queryOne();
        return ['active' => (int) $row['active'], 'revoked' => (int) $row['revoked']];
    }
}
