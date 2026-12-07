<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class BillingNotificationService
{
    public function __construct(
        private ConnectionInterface $db,
        private NotificationDeliveryService $delivery,
    ) {}

    public function ingest(BillingNotificationEvent $event): int
    {
        $recipients = $this->administrators();
        $count = 0;
        foreach ($recipients as $organizationId => $personIds) {
            $publish = $this->delivery->notifyBatch(
                $organizationId,
                $personIds,
                'billing',
                $event->kind(),
                $event->title(),
                $event->body(),
                priority: $event->priority(),
                payload: $event->payload(),
                eventKey: 'billing:' . $event->eventId,
                resourceType: 'billing',
                resourceId: $event->eventId,
                groupKey: 'billing',
            );
            $count += count($publish);
        }
        return $count;
    }

    /** @return array<string, list<string>> */
    private function administrators(): array
    {
        $rows = $this->db->createCommand(
            "SELECT m.organization_id::text AS \"organizationId\",
                    a.person_id::text AS \"personId\"
             FROM core.organizations o
             JOIN core.organization_memberships m
               ON m.organization_id = o.id AND m.status = 'active' AND m.left_at IS NULL
             JOIN core.persons p ON p.id = m.person_id AND p.status = 'active'
             JOIN core.accounts a ON a.person_id = p.id AND a.status = 'active'
               AND a.disabled_at IS NULL AND a.archived_at IS NULL
             JOIN core.account_roles ar ON ar.account_id = a.id
             JOIN core.roles r ON r.id = ar.role_id AND r.code IN ('core.admin', 'core.superadmin')
             WHERE o.status = 'active'
             GROUP BY m.organization_id, a.person_id
             ORDER BY m.organization_id, a.person_id",
        )->queryAll();
        $groups = [];
        foreach ($rows as $row) {
            $org = (string) ($row['organizationId'] ?? '');
            $person = (string) ($row['personId'] ?? '');
            if ($org === '' || $person === '') {
                continue;
            }
            $groups[$org][] = $person;
        }
        return $groups;
    }
}
