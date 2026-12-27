<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure;

use App\Core\Privacy\Application\PersonalDataErasureHandler;
use App\Media\Application\DriveFolderPrivacy;
use App\Realtime\Application\RealtimeService;
use DomainException;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Erases subject-owned Workspace data and explicit Drive folders once per authorized item.
 */
final readonly class WorkspaceErasureHandler implements PersonalDataErasureHandler
{
    public function __construct(
        private ConnectionInterface $db,
        private DriveFolderPrivacy $folders,
    ) {}

    public function code(): string
    {
        return 'workspace.erasure';
    }

    public function resourceType(): string
    {
        return 'workspace.account';
    }

    public function supportsAction(string $action): bool
    {
        return $action === 'delete';
    }

    public function owns(string $subjectPersonId, string $resourceId): bool
    {
        return $resourceId === $subjectPersonId
            && $this->db->createCommand(
                'SELECT 1 FROM core.persons WHERE id = CAST(:subject AS uuid)',
                [':subject' => $subjectPersonId],
            )->queryScalar() !== false;
    }

    public function reconcile(string $itemId): ?string
    {
        $result = $this->db->createCommand(
            'SELECT result FROM workspace.privacy_receipts WHERE item_id = CAST(:item AS uuid)',
            [':item' => $itemId],
        )->queryScalar();
        return is_string($result) ? $result : null;
    }

    public function execute(string $subjectPersonId, string $resourceId, string $action, string $itemId): string
    {
        $subject = RealtimeService::assertUuid($subjectPersonId, 'subjectPersonId');
        $item = RealtimeService::assertUuid($itemId, 'itemId');
        if ($action !== 'delete' || strcasecmp($resourceId, $subject) !== 0) {
            throw new DomainException('Unsupported workspace erasure item.');
        }

        $existing = $this->reconcile($item);
        if ($existing !== null) {
            return $existing;
        }

        return $this->db->transaction(function () use ($subject, $item): string {
            $this->db->createCommand(
                'SELECT pg_advisory_xact_lock(hashtextextended(:item, 0))',
                [':item' => 'workspace.erasure.' . $item],
            )->queryScalar();
            $again = $this->reconcile($item);
            if ($again !== null) {
                return $again;
            }
            if (!$this->owns($subject, $subject)) {
                throw new DomainException('Workspace erasure subject unavailable.');
            }

            // The module decides whether the content may be destroyed. Keep only its cleanup handle.
            $rows = $this->db->createCommand(
                "SELECT id::text, payload = '{}'::jsonb AS incomplete, payload->>'trashScope' AS scope
                 FROM workspace.trash_items
                 WHERE restore_status = 'trashed' AND (deleted_by_person_id = CAST(:subject AS uuid)
                    OR deleted_by_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid)))
                 ORDER BY id FOR UPDATE",
                [':subject' => $subject],
            )->queryAll();
            foreach ($rows as $row) {
                if (in_array($row['incomplete'], [true, 't', 1, '1'], true)) {
                    throw new DomainException('Missing provider data requires reconciliation before detaching trash.');
                }
                $clear = $row['scope'] === 'organization' ? '' : ", title='', subtitle='', metadata='{}', payload='{}'";
                $this->db->createCommand(
                    'UPDATE workspace.trash_items SET deleted_by_account_id=NULL, deleted_by_person_id=NULL'
                    . $clear . ' WHERE id=CAST(:id AS uuid)',
                    [':id' => $row['id']],
                )->execute();
            }
            $this->folders->erase($subject);
            $this->db->createCommand(
                'DELETE FROM workspace.preferences
                 WHERE account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))',
                [':subject' => $subject],
            )->execute();

            $this->db->createCommand(
                'DELETE FROM workspace.operations
                 WHERE person_id = CAST(:subject AS uuid)
                    OR account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))',
                [':subject' => $subject],
            )->execute();

            $this->db->createCommand(
                'DELETE FROM workspace.trash_items
                 WHERE restore_status <> \'trashed\' AND (deleted_by_person_id = CAST(:subject AS uuid)
                    OR deleted_by_account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid)))',
                [':subject' => $subject],
            )->execute();

            $this->db->createCommand(
                'DELETE FROM notifications.items WHERE person_id = CAST(:subject AS uuid)',
                [':subject' => $subject],
            )->execute();
            $this->db->createCommand(
                'DELETE FROM notifications.preferences
                 WHERE account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))',
                [':subject' => $subject],
            )->execute();
            $this->db->createCommand(
                'DELETE FROM notifications.delivery_settings
                 WHERE account_id IN (SELECT id FROM core.accounts WHERE person_id = CAST(:subject AS uuid))',
                [':subject' => $subject],
            )->execute();
            $this->db->createCommand(
                'DELETE FROM notifications.push_subscriptions WHERE person_id = CAST(:subject AS uuid)',
                [':subject' => $subject],
            )->execute();

            $this->db->createCommand(
                "INSERT INTO workspace.privacy_receipts(item_id, result)
                 VALUES (CAST(:item AS uuid), 'deleted')
                 ON CONFLICT (item_id) DO NOTHING",
                [':item' => $item],
            )->execute();

            return 'deleted';
        });
    }
}
