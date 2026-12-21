<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Media\Application\MediaUploadObserver;
use App\Media\Domain\MediaStatus;
use App\Realtime\Application\RealtimeEvent;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

/** Workspace owns its operation history, audit records and transactional outbox events. */
final readonly class WorkspaceOperationLog implements MediaUploadObserver
{
    public const string ACTIVE_CONDITION = "(status IN ('pending', 'running') OR (status = 'undoable' AND undo_deadline > now()))";

    public const array DEFERRABLE = [
        'workspace.preference.set', 'notifications.mark_read', 'notifications.archive', 'trash.move', 'chat.pin',
    ];

    public const string SELECT_COLUMNS = 'id::text, organization_id::text AS "organizationId", account_id::text AS "accountId",
        person_id::text AS "personId", action_key AS "actionKey", entity_type AS "entityType",
        entity_id::text AS "entityId", payload::text AS "payloadJson", mode, status,
        undo_deadline::text AS "undoDeadline", execute_at::text AS "executeAt",
        revision, result::text AS "resultJson", error_code AS "errorCode", error_message AS "errorMessage",
        created_at::text AS "createdAt", updated_at::text AS "updatedAt", finalized_at::text AS "finalizedAt"';

    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAudit $audit,
        private RealtimeService $realtime,
    ) {}

    /**
     * @param callable():array<string,mixed> $change
     * @return array<string,mixed>
     */
    public function change(string $action, callable $change): array
    {
        [$operation, $event] = $this->db->transaction(function () use ($change, $action): array {
            $operation = $change();
            return [$operation, $this->record($operation, $action)];
        });
        if ($event !== null && $this->db instanceof PdoConnectionInterface && !$this->db->getActivePdo()->inTransaction()) {
            $this->realtime->tryPushEvents([$event]);
        }
        return $operation;
    }

    /** @param array<string,mixed> $op */
    public function record(array $op, ?string $action = null): ?RealtimeEvent
    {
        $orgId = (string) $op['organizationId'];
        $accountId = (string) $op['accountId'];
        $id = (string) $op['id'];
        if ($action !== null) {
            $this->audit->record(
                action: $action,
                actorAccountId: $accountId,
                resourceType: 'workspace.operation',
                resourceId: $id,
                metadata: [
                    'organizationId' => $orgId,
                    'actionKey' => (string) $op['actionKey'],
                    'mode' => (string) $op['mode'],
                    'status' => (string) $op['status'],
                    'entityType' => $op['entityType'] ?: null,
                    'entityId' => $op['entityId'],
                    'revision' => (int) $op['revision'],
                ],
                success: $op['status'] !== 'failed',
                errorCode: $op['status'] === 'failed' ? (string) $op['errorCode'] : null,
            );
        }
        $personId = $op['personId'] ?? null;
        if (!is_string($personId) || $personId === '') {
            return null;
        }
        return $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'workspace.operation.updated',
            payload: $op,
            actorAccountId: $accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'workspace_operation',
            aggregateId: $id,
        );
    }

    public static function uploadStatus(MediaStatus $status): string
    {
        return match ($status) {
            MediaStatus::Ready => 'completed',
            MediaStatus::Cancelled => 'cancelled',
            MediaStatus::Failed, MediaStatus::Expired, MediaStatus::Quarantined => 'failed',
            default => 'running',
        };
    }

    public function settled(string $assetId, string $organizationId, string $accountId, string $personId, MediaStatus $status): void
    {
        if (!$status->isTerminal()) {
            return;
        }
        $state = self::uploadStatus($status);
        $rows = $this->db->createCommand(
            "UPDATE workspace.operations
             SET status = :status, error_code = :error, error_message = NULL, finalized_at = now(),
                 updated_at = now(), revision = revision + 1
             WHERE organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid)
               AND person_id = CAST(:person AS uuid) AND entity_id = CAST(:asset AS uuid)
               AND action_key = 'media.upload' AND entity_type = 'media.asset' AND mode = 'background'
               AND status IN ('pending', 'running') AND finalized_at IS NULL
             RETURNING " . self::SELECT_COLUMNS,
            [
                ':status' => $state,
                ':error' => $state === 'completed' ? null : 'upload_' . strtolower($status->value),
                ':org' => $organizationId, ':account' => $accountId, ':person' => $personId, ':asset' => $assetId,
            ],
        )->queryAll();
        /** @var array<string,mixed> $row */
        foreach ($rows as $row) {
            $this->record(self::hydrate($row), 'workspace.operation.' . $state);
        }
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    public static function hydrate(array $row): array
    {
        $payload = json_decode((string) ($row['payloadJson'] ?? '{}'), true);
        $result = json_decode((string) ($row['resultJson'] ?? '{}'), true);
        $row['payload'] = is_array($payload) ? $payload : [];
        $row['result'] = is_array($result) ? $result : [];
        $row['revision'] = (int) ($row['revision'] ?? 1);
        unset($row['payloadJson'], $row['resultJson']);
        $deferred = $row['mode'] === 'deferred' && in_array($row['actionKey'], self::DEFERRABLE, true);
        $upload = $row['mode'] === 'background' && $row['actionKey'] === 'media.upload' && $row['entityType'] === 'media.asset';
        $row['canCancel'] = ($deferred || $upload) && in_array($row['status'], ['pending', 'running'], true)
            && $row['finalizedAt'] === null;
        $row['canRetry'] = $deferred && in_array($row['status'], ['failed', 'cancelled'], true);
        return $row;
    }
}
