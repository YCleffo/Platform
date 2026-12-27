<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use DateTimeImmutable;
use DateTimeZone;

final readonly class BillingNotificationEvent
{
    private const KINDS = [
        'invoice.created' => 'billing.invoice.created',
        'payment.pending' => 'billing.payment.pending',
        'payment.succeeded' => 'billing.payment.succeeded',
        'payment.failed' => 'billing.payment.failed',
        'payment.cancelled' => 'billing.payment.cancelled',
        'refund.initiated' => 'billing.refund.initiated',
        'refund.completed' => 'billing.refund.completed',
        'refund.cancelled' => 'billing.refund.cancelled',
        'subscription.activated' => 'billing.subscription.activated',
        'subscription.renewed' => 'billing.subscription.renewed',
        'subscription.grace_started' => 'billing.subscription.grace_started',
        'subscription.expired' => 'billing.subscription.expired',
        'subscription.cancelled' => 'billing.subscription.cancelled',
        'workspace.recovered' => 'billing.workspace.recovered',
    ];

    private const DATA_KEYS = [
        'invoice_id', 'payment_id', 'refund_id', 'subscription_id', 'deployment_id',
        'currency', 'total_minor', 'amount_minor', 'current_period_start', 'current_period_end',
        'past_due_since', 'grace_until', 'status', 'attempt_count',
    ];

    /** @param array<string, scalar|null> $data */
    private function __construct(
        public int $cursor,
        public string $eventId,
        public string $eventType,
        public string $occurredAt,
        public array $data,
    ) {}

    /** @param array<string, mixed> $item
     *  @return self|null Null when the event is outside the canonical contract.
     */
    public static function tryFromFeed(array $item): ?self
    {
        $cursor = $item['cursor'] ?? null;
        $eventId = $item['event_id'] ?? null;
        $eventType = $item['event_type'] ?? null;
        $occurredAt = $item['occurred_at'] ?? null;
        $data = $item['data'] ?? null;
        if (!is_string($cursor) || preg_match('/\A(?:0|[1-9][0-9]{0,17})\z/D', $cursor) !== 1
            || !is_string($eventId)
            || preg_match('/\A[0-9a-f]{8}(?:-[0-9a-f]{4}){3}-[0-9a-f]{12}\z/iD', $eventId) !== 1
            || !is_string($eventType) || !isset(self::KINDS[$eventType])
            || !is_string($occurredAt) || !is_array($data)) {
            return null;
        }
        try {
            $occurred = new DateTimeImmutable($occurredAt);
        } catch (\Exception) {
            return null;
        }
        $safe = [];
        foreach (self::DATA_KEYS as $key) {
            $value = $data[$key] ?? null;
            if (is_string($value) || is_int($value) || is_bool($value) || $value === null) {
                $safe[$key] = $value;
            } elseif (is_float($value)) {
                $safe[$key] = (string) $value;
            }
        }
        return new self(
            (int) $cursor,
            strtolower($eventId),
            $eventType,
            $occurred->setTimezone(new DateTimeZone('UTC'))->format(DATE_ATOM),
            $safe,
        );
    }

    public function kind(): string
    {
        return self::KINDS[$this->eventType];
    }

    public function priority(): string
    {
        return in_array($this->kind(), [
            'billing.payment.failed',
            'billing.subscription.expired',
            'billing.subscription.grace_started',
        ], true) ? 'high' : 'normal';
    }

    public function title(): string
    {
        return match ($this->eventType) {
            'invoice.created' => 'New invoice',
            'payment.pending' => 'Payment pending',
            'payment.succeeded' => 'Payment succeeded',
            'payment.failed' => 'Payment failed',
            'payment.cancelled' => 'Payment cancelled',
            'refund.initiated' => 'Refund initiated',
            'refund.completed' => 'Refund completed',
            'refund.cancelled' => 'Refund cancelled',
            'subscription.activated' => 'Subscription activated',
            'subscription.renewed' => 'Subscription renewed',
            'subscription.grace_started' => 'Payment grace period started',
            'subscription.expired' => 'Subscription expired',
            'subscription.cancelled' => 'Subscription cancelled',
            'workspace.recovered' => 'Workspace recovered',
            default => 'Billing update',
        };
    }

    public function body(): string
    {
        $amount = self::money($this->data);
        $period = self::period($this->data);
        $body = match ($this->eventType) {
            'invoice.created' => 'A new invoice is available' . ($amount !== null ? ' for ' . $amount : '') . '.',
            'payment.pending' => 'A payment' . ($amount !== null ? ' of ' . $amount : '') . ' is awaiting confirmation.',
            'payment.succeeded' => 'A payment' . ($amount !== null ? ' of ' . $amount : '') . ' was received.',
            'payment.failed' => 'A payment' . ($amount !== null ? ' of ' . $amount : '') . ' failed.',
            'payment.cancelled' => 'A payment' . ($amount !== null ? ' of ' . $amount : '') . ' was cancelled.',
            'refund.initiated' => 'A refund' . ($amount !== null ? ' of ' . $amount : '') . ' was initiated.',
            'refund.completed' => 'A refund' . ($amount !== null ? ' of ' . $amount : '') . ' was completed.',
            'refund.cancelled' => 'A refund' . ($amount !== null ? ' of ' . $amount : '') . ' was cancelled.',
            'subscription.activated' => 'The subscription is active' . ($period !== null ? ' until ' . $period : '') . '.',
            'subscription.renewed' => 'The subscription was renewed' . ($period !== null ? ' until ' . $period : '') . '.',
            'subscription.grace_started' => 'Payment is overdue' . ($period !== null ? '. Grace period ends ' . $period : '') . '.',
            'subscription.expired' => 'The subscription has expired.',
            'subscription.cancelled' => 'The subscription was cancelled.',
            'workspace.recovered' => 'Workspace access has been restored.',
            default => 'A billing update is available.',
        };
        return mb_substr($body, 0, 2000);
    }

    /** @return array<string, scalar|null> */
    public function payload(): array
    {
        return ['eventId' => $this->eventId, 'eventType' => $this->eventType, 'occurredAt' => $this->occurredAt] + $this->data;
    }

    /** @param array<string,mixed> $data */
    public static function money(array $data): ?string
    {
        $minor = $data['amount_minor'] ?? $data['total_minor'] ?? null;
        $currency = $data['currency'] ?? null;
        if (!is_int($minor) || $minor < 0 || !is_string($currency)
            || preg_match('/\A[A-Z]{3}\z/D', $currency) !== 1) {
            return null;
        }
        return intdiv($minor, 100) . '.' . str_pad((string) ($minor % 100), 2, '0', STR_PAD_LEFT) . ' ' . $currency;
    }

    /** @param array<string,mixed> $data */
    public static function period(array $data): ?string
    {
        $value = $data['current_period_end'] ?? $data['grace_until'] ?? null;
        if (!is_string($value)) {
            return null;
        }
        try {
            return (new DateTimeImmutable($value))
                ->setTimezone(new DateTimeZone('UTC'))
                ->format('Y-m-d');
        } catch (\Exception) {
            return null;
        }
    }
}
