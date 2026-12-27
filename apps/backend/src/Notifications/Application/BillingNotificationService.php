<?php

declare(strict_types=1);

namespace App\Notifications\Application;

final readonly class BillingNotificationService
{
    public function __construct(
        private BillingNotificationRecipientPolicy $recipients,
        private NotificationsService $delivery,
    ) {}

    public function enabled(): bool
    {
        return $this->delivery->enabled();
    }

    public function ingest(BillingNotificationBinding $binding, BillingNotificationEvent $event): int
    {
        $person = $this->recipients->person($binding->organizationId, $binding->accountId);
        if ($person === null || $event->cursor <= $binding->startCursor || !$this->recipients->consented($binding)) {
            return 0;
        }
        return count($this->delivery->notifyBatch(
            $binding->organizationId,
            [$person],
            new NotificationRequest(
                'billing',
                $event->kind(),
                $event->title(),
                $event->body(),
                priority: $event->priority(),
                payload: ['billingBindingId' => $binding->id] + $event->payload(),
                eventKey: 'billing:' . $event->eventId,
                resourceType: 'billing',
                resourceId: $event->eventId,
                accountId: $binding->accountId,
                groupKey: 'billing',
            ),
        ));
    }
}
