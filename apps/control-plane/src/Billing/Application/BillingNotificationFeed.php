<?php

declare(strict_types=1);

namespace ControlPlane\Billing\Application;

use Doctrine\DBAL\Connection;

final readonly class BillingNotificationFeed
{
    private const EVENT_TYPES = [
        'invoice.issued' => 'invoice.created',
        'payment.created' => 'payment.pending',
        'payment.succeeded' => 'payment.succeeded',
        'payment.cancelled' => 'payment.cancelled',
        'refund.created' => 'refund.initiated',
        'refund.succeeded' => 'refund.completed',
        'refund.canceled' => 'refund.cancelled',
        'subscription.activated' => 'subscription.activated',
        'subscription.renewed' => 'subscription.renewed',
        'subscription.past_due' => 'subscription.grace_started',
        'subscription.payment_method_required' => 'payment.failed',
        'subscription.renewal_failed_or_expired' => 'payment.failed',
        'subscription.dunning_exhausted' => 'subscription.expired',
        'subscription.expired' => 'subscription.expired',
        'subscription.cancelled' => 'subscription.cancelled',
        'subscription.billing_recovered' => 'workspace.recovered',
    ];

    private const DATA_KEYS = [
        'invoice_id', 'payment_id', 'refund_id', 'subscription_id', 'deployment_id',
        'currency', 'total_minor', 'amount_minor', 'current_period_start', 'current_period_end',
        'past_due_since', 'grace_until', 'status', 'attempt_count',
    ];

    public function __construct(private Connection $connection, private BillingNotificationRecipient $recipients) {}

    /** @return array{events: list<array<string, mixed>>, next_cursor: string, recipient: array<string, mixed>|null} */
    public function page(string $deploymentId, int $after, int $limit): array
    {
        if ($after < 0 || $limit < 1 || $limit > 100) {
            throw new \InvalidArgumentException('Invalid billing event cursor or limit.');
        }
        return $this->connection->transactional(function (Connection $db) use ($deploymentId, $after, $limit): array {
            $recipient = $this->recipients->active($deploymentId);
            if ($recipient === null) {
                return ['events' => [], 'next_cursor' => (string) $after, 'recipient' => null];
            }
            BillingNotificationRecipient::lockOutbox($db);
            $recipient = $this->recipients->active($deploymentId);
            if ($recipient === null) {
                return ['events' => [], 'next_cursor' => (string) $after, 'recipient' => null];
            }
            $cursor = max($after, (int) $recipient['start_cursor']);
            $rows = $db->fetchAllAssociative(<<<'SQL'
            SELECT o.id, o.event_id::text AS event_id, o.event_type, o.created_at::text AS occurred_at,
                o.payload
            FROM commercial.outbox_events o
            JOIN commercial.deployments d ON d.id = ?
            WHERE o.id > ?
              AND o.event_type = ANY(CAST(? AS text[]))
              AND (o.payload->>'commercial_account_id' IS NULL OR o.payload->>'commercial_account_id' = d.commercial_account_id::text)
              AND (o.payload->>'deployment_id' IS NULL OR o.payload->>'deployment_id' = d.id::text)
              AND CASE o.aggregate_type
                        WHEN 'subscription' THEN (SELECT s.commercial_account_id FROM commercial.subscriptions s WHERE s.id = o.aggregate_id)
                        WHEN 'invoice' THEN (SELECT i.commercial_account_id FROM commercial.invoices i WHERE i.id = o.aggregate_id)
                        WHEN 'payment' THEN (SELECT p.commercial_account_id FROM commercial.payments p WHERE p.id = o.aggregate_id)
                        WHEN 'refund' THEN (SELECT r.commercial_account_id FROM commercial.refunds r WHERE r.id = o.aggregate_id)
                  END = d.commercial_account_id
            ORDER BY o.id
            LIMIT ?
            SQL, [$deploymentId, $cursor, self::pgArray(array_keys(self::EVENT_TYPES)), $limit]);

            $events = [];
            foreach ($rows as $row) {
                $cursor = (int) $row['id'];
                $payload = $row['payload'] ?? [];
                if (!is_array($payload)) {
                    $payload = json_decode((string) $payload, true, 32);
                }
                if (!is_array($payload)) {
                    throw new \RuntimeException('Billing event payload is invalid.');
                }
                $events[] = [
                    'cursor' => (string) $cursor,
                    'event_id' => (string) $row['event_id'],
                    'event_type' => self::EVENT_TYPES[(string) $row['event_type']],
                    'occurred_at' => (string) $row['occurred_at'],
                    'data' => self::safeData($payload),
                ];
            }
            return ['events' => $events, 'next_cursor' => (string) $cursor, 'recipient' => $recipient];
        });
    }

    /** @param array<string, mixed> $payload
     *  @return array<string, scalar|null>
     */
    private static function safeData(array $payload): array
    {
        $data = [];
        foreach (self::DATA_KEYS as $key) {
            $value = $payload[$key] ?? null;
            if (is_string($value) || is_int($value) || is_bool($value) || $value === null) {
                $data[$key] = $value;
            } elseif (is_float($value)) {
                $data[$key] = (string) $value;
            }
        }
        return $data;
    }

    /** @param list<string> $values */
    private static function pgArray(array $values): string
    {
        return '{' . implode(',', array_map(
            static fn(string $value): string => '"' . str_replace(['\\', '"'], ['\\\\', '\\"'], $value) . '"',
            $values,
        )) . '}';
    }
}
