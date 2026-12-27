<?php

declare(strict_types=1);

namespace App\Notifications\Application;

use App\Core\Privacy\Application\SubjectExportRows;

/** The existing workspace.export records, without message bodies or push credentials. */
final readonly class NotificationExport
{
    public function __construct(private SubjectExportRows $rows) {}

    /** @return iterable<list<array<string, mixed>>> */
    public function pages(string $subjectPersonId): iterable
    {
        return $this->rows->pages($subjectPersonId, [
            'notification' => <<<'SQL'
                SELECT n.id::text, n.organization_id::text AS "organizationId", n.category, n.kind,
                       n.room_id::text AS "roomId", n.message_id::text AS "messageId",
                       n.resource_type AS "resourceType", n.resource_id::text AS "resourceId",
                       n.created_at::text AS "createdAt", n.read_at::text AS "readAt", n.archived_at::text AS "archivedAt"
                FROM notifications.items n WHERE n.person_id = CAST(:subject AS uuid)
                ORDER BY 1
                SQL,
            'notification_preference' => <<<'SQL'
                SELECT p.account_id::text AS "accountId", p.organization_id::text AS "organizationId", p.category,
                       p.in_app AS "inApp", p.realtime, p.web_push AS "webPush", p.email, p.sound,
                       p.updated_at::text AS "updatedAt"
                FROM notifications.preferences p
                WHERE p.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                ORDER BY p.account_id, p.organization_id, p.category
                SQL,
            'notification_delivery_settings' => <<<'SQL'
                SELECT d.account_id::text AS "accountId", d.organization_id::text AS "organizationId",
                       d.quiet_start::text AS "quietStart", d.quiet_end::text AS "quietEnd",
                       d.timezone, d.display_toasts AS "displayToasts", d.vibrate, d.updated_at::text AS "updatedAt"
                FROM notifications.delivery_settings d
                WHERE d.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                ORDER BY d.account_id, d.organization_id
                SQL,
            'notification_device' => <<<'SQL'
                SELECT s.id::text, s.account_id::text AS "accountId", s.organization_id::text AS "organizationId",
                       s.device_label AS "deviceLabel", s.created_at::text AS "createdAt",
                       s.last_used_at::text AS "lastUsedAt", s.revoked_at::text AS "revokedAt"
                FROM notifications.push_subscriptions s WHERE s.person_id = CAST(:subject AS uuid)
                ORDER BY 1
                SQL,
        ]);
    }
}
