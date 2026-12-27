<?php

declare(strict_types=1);

namespace App\Core\Messaging\Application;

use App\Core\Communication\Application\EmailEventType;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Aggregate event counts and age, independent of worker leases and retry schedules. */
final readonly class OutboxStatus
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return array{pending:int,dead:int,oldestPendingAgeSeconds:?int}|null */
    public function backlog(): ?array
    {
        $row = $this->db->createCommand(<<<'SQL'
            SELECT count(*) FILTER (WHERE status IN ('pending','failed','processing'))::integer AS pending,
                   count(*) FILTER (WHERE status = 'dead')::integer AS dead,
                   EXTRACT(EPOCH FROM (clock_timestamp() - min(occurred_at)
                       FILTER (WHERE status IN ('pending','failed','processing'))))::integer AS oldest_age
            FROM core.outbox_events
            SQL)->queryOne();
        if (!is_array($row)) {
            return null;
        }
        return [
            'pending' => (int) ($row['pending'] ?? 0),
            'dead' => (int) ($row['dead'] ?? 0),
            'oldestPendingAgeSeconds' => isset($row['oldest_age']) ? (int) $row['oldest_age'] : null,
        ];
    }

    /** @return array{pendingEmailCount:int,oldestPendingAgeSeconds:?int} */
    public function emailBacklog(): array
    {
        // The email queue reports only waiting work, excluding deliveries in progress.
        $row = $this->db->createCommand(<<<'SQL'
            SELECT count(*)::integer AS pending_email_count,
                   EXTRACT(EPOCH FROM (clock_timestamp() - min(occurred_at)))::integer AS oldest_age
            FROM core.outbox_events WHERE status IN ('pending','failed')
              AND event_type IN (SELECT jsonb_array_elements_text(CAST(:types AS jsonb)))
            SQL, [':types' => json_encode(EmailEventType::supported(), JSON_THROW_ON_ERROR)])->queryOne();
        /** @var array{pending_email_count: int|string, oldest_age: int|string|null} $row */
        return [
            'pendingEmailCount' => (int) $row['pending_email_count'],
            'oldestPendingAgeSeconds' => $row['oldest_age'] === null ? null : (int) $row['oldest_age'],
        ];
    }
}
