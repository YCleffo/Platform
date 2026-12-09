<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Communication\Application\ProductNotificationEmailGuard;
use App\Core\Messaging\Application\OutboxEvent;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class NotificationEmailGuard implements ProductNotificationEmailGuard
{
    public function __construct(private ConnectionInterface $db, private BillingNotificationRecipientPolicy $billing) {}

    public function allowed(OutboxEvent $event, string $recipient): bool
    {
        if ($event->aggregateType !== 'notification' || !BillingNotificationBinding::isUuid($event->aggregateId)) {
            return false;
        }
        $row = $this->db->createCommand(<<<'SQL'
SELECT n.category, n.organization_id::text AS org, n.account_id::text AS account, n.payload->>'billingBindingId' AS binding,
       EXISTS (SELECT 1 FROM core.auth_identifiers i WHERE i.account_id = n.account_id AND i.identifier_type = 'email'
               AND i.verified_at IS NOT NULL AND i.value = :recipient) AS recipient_still_verified
FROM notifications.items n WHERE n.id = CAST(:id AS uuid)
SQL, [':id' => $event->aggregateId, ':recipient' => $recipient])->queryOne();
        if (!is_array($row)) {
            return false;
        }
        if ($row['category'] !== 'billing') {
            return true;
        }
        return in_array($row['recipient_still_verified'], [true, 1, '1', 't'], true)
            && is_string($row['account'])
            && $this->billing->noticeAllowed($row['binding'], (string) $row['org'], $row['account']);
    }
}
