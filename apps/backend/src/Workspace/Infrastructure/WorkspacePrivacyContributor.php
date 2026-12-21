<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure;

use App\Core\Privacy\Application\ModulePersonalDataContributor;
use App\Core\Privacy\Application\PagedPersonalDataContributor;
use App\Core\Privacy\Application\PersonalDataExportContext;
use App\Core\Privacy\Application\PersonalDataSection;
use App\Media\Application\DriveFolderPrivacy;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspacePrivacyContributor implements PagedPersonalDataContributor, ModulePersonalDataContributor
{
    public function __construct(
        private ConnectionInterface $db,
        private DriveFolderPrivacy $folders,
    ) {}

    public function isInstalled(): bool
    {
        $schema = $this->db->createCommand("SELECT to_regnamespace('workspace')::text")->queryScalar();
        return $schema === 'workspace';
    }

    public function code(): string
    {
        return 'workspace.export';
    }

    public function categories(): array
    {
        return ['workspace'];
    }

    public function collect(PersonalDataExportContext $context): PersonalDataSection
    {
        $records = [];
        foreach ($this->pages($context) as $page) {
            foreach ($page->records as $record) {
                $records[] = $record;
            }
        }
        return new PersonalDataSection($this->code(), $this->categories(), $records);
    }

    public function pages(PersonalDataExportContext $context): iterable
    {
        $queries = [
            'preference' => <<<'SQL'
                SELECT p.id::text, p.account_id::text AS "accountId", p.organization_id::text AS "organizationId",
                       p.key, p.value::text AS "valueJson", p.updated_at::text AS "updatedAt"
                FROM workspace.preferences p
                WHERE p.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                SQL,
            'operation' => <<<'SQL'
                SELECT o.id::text, o.organization_id::text AS "organizationId", o.account_id::text AS "accountId",
                       o.action_key AS "actionKey", o.entity_type AS "entityType", o.entity_id::text AS "entityId",
                       o.mode, o.status, o.revision, o.created_at::text AS "createdAt", o.finalized_at::text AS "finalizedAt"
                FROM workspace.operations o
                WHERE o.person_id = CAST(:subject AS uuid)
                   OR o.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                SQL,
            'trash_item' => <<<'SQL'
                SELECT t.id::text, t.organization_id::text AS "organizationId", t.entity_type AS "entityType",
                       t.entity_id::text AS "entityId", t.module_code AS "moduleCode", t.title,
                       t.restore_status AS "restoreStatus", t.deleted_at::text AS "deletedAt",
                       t.restored_at::text AS "restoredAt", t.purged_at::text AS "purgedAt"
                FROM workspace.trash_items t
                WHERE t.deleted_by_person_id = CAST(:subject AS uuid)
                   OR t.deleted_by_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                SQL,
            'notification' => <<<'SQL'
                SELECT n.id::text, n.organization_id::text AS "organizationId", n.category, n.kind,
                       n.room_id::text AS "roomId", n.message_id::text AS "messageId",
                       n.resource_type AS "resourceType", n.resource_id::text AS "resourceId",
                       n.created_at::text AS "createdAt", n.read_at::text AS "readAt", n.archived_at::text AS "archivedAt"
                FROM notifications.items n WHERE n.person_id = CAST(:subject AS uuid)
                SQL,
            'notification_preference' => <<<'SQL'
                SELECT p.account_id::text AS "accountId", p.organization_id::text AS "organizationId", p.category,
                       p.in_app AS "inApp", p.realtime, p.web_push AS "webPush", p.email, p.sound,
                       p.updated_at::text AS "updatedAt"
                FROM notifications.preferences p
                WHERE p.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                SQL,
            'notification_delivery_settings' => <<<'SQL'
                SELECT d.account_id::text AS "accountId", d.organization_id::text AS "organizationId",
                       d.quiet_start::text AS "quietStart", d.quiet_end::text AS "quietEnd",
                       d.timezone, d.display_toasts AS "displayToasts", d.vibrate, d.updated_at::text AS "updatedAt"
                FROM notifications.delivery_settings d
                WHERE d.account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))
                SQL,
            'notification_device' => <<<'SQL'
                SELECT s.id::text, s.account_id::text AS "accountId", s.organization_id::text AS "organizationId",
                       s.device_label AS "deviceLabel", s.created_at::text AS "createdAt",
                       s.last_used_at::text AS "lastUsedAt", s.revoked_at::text AS "revokedAt"
                FROM notifications.push_subscriptions s WHERE s.person_id = CAST(:subject AS uuid)
                SQL,
        ];

        $anyYielded = false;
        foreach ($queries as $type => $sql) {
            $offset = 0;
            do {
                $rows = $this->db->createCommand(
                    $sql . "\nORDER BY 1 LIMIT 200 OFFSET :offset",
                    [':subject' => $context->subjectPersonId, ':offset' => $offset],
                )->queryAll();
                if ($rows === []) {
                    break;
                }
                $records = [];
                /** @var array<string, mixed> $row */
                foreach ($rows as $row) {
                    if (isset($row['valueJson']) && is_string($row['valueJson']) && strlen($row['valueJson']) > 2048) {
                        $row['valueJson'] = substr($row['valueJson'], 0, 2048);
                    }
                    $records[] = ['type' => $type, ...$row];
                }
                $anyYielded = true;
                yield new PersonalDataSection($this->code(), $this->categories(), $records);
                $offset += count($rows);
            } while (count($rows) === 200);
        }

        foreach ($this->folders->pages($context->subjectPersonId) as $page) {
            $anyYielded = true;
            $records = array_map(static fn(array $row): array => ['type' => 'drive_folder', ...$row], $page);
            yield new PersonalDataSection($this->code(), $this->categories(), $records);
        }

        if (!$anyYielded) {
            yield new PersonalDataSection($this->code(), $this->categories(), []);
        }
    }
}
