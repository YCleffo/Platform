<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Chat\Application\ChatService;
use App\Core\Account\Application\AccountRepository;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Media\Application\MediaError;
use App\Media\Application\MediaScope;
use App\Media\Application\MediaService;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Workspace\Domain\WorkspaceAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceOperationService
{
    private const ALLOWED_MODES = ['immediate', 'reversible', 'deferred', 'background', 'irreversible', 'confirmed'];
    private const UNDO_WINDOW_SECONDS = 10;

    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAccess $access,
        private WorkspaceTrashService $trash,
        private WorkspacePreferencesService $preferences,
        private WorkspaceOperationLog $log,
        private AccountRepository $accounts,
        private PermissionService $permissions,
        private MediaService $media,
        private NotificationsService $notifications,
        private ChatService $chat,
    ) {}

    /**
     * Executes a workspace action in one of the canonical modes:
     * immediate | reversible | deferred | background | irreversible | confirmed.
     *
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function execute(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $rawActionKey = $input['actionKey'] ?? $input['actionCode'] ?? null;
        $actionKey = is_string($rawActionKey) ? trim($rawActionKey) : '';
        if ($actionKey === '' || strlen($actionKey) > 120) {
            throw new HttpError(422, 'invalid_action_key');
        }

        $rawMode = $input['mode'] ?? null;
        $mode = is_string($rawMode) ? trim($rawMode) : 'immediate';
        if (!in_array($mode, self::ALLOWED_MODES, true)) {
            throw new HttpError(422, 'invalid_action_mode');
        }

        $rawEntityType = $input['entityType'] ?? $input['targetType'] ?? null;
        $entityType = is_string($rawEntityType) ? trim($rawEntityType) : '';
        $rawEntityId = $input['entityId'] ?? $input['targetId'] ?? null;
        $entityId = is_string($rawEntityId) && $rawEntityId !== ''
            ? RealtimeService::assertUuid($rawEntityId, 'entityId')
            : null;

        $fields = is_array($input['payload'] ?? null)
            ? $input['payload']
            : (is_array($input['params'] ?? null) ? $input['params'] : []);
        $payload = [];
        foreach ($fields as $key => $value) {
            if (!is_string($key)) {
                throw new HttpError(422, 'invalid_operation');
            }
            $payload[$key] = $value;
        }
        $confirmDangerous = ($input['confirmDangerous'] ?? $input['confirmed'] ?? false) === true;

        // Security, auth, finance, and destructive purge actions MUST NEVER be deferred or fake-undoable.
        $isHighRiskNonDeferrable = self::isHighRiskAction($actionKey);
        if ($isHighRiskNonDeferrable && in_array($mode, ['reversible', 'deferred'], true)) {
            throw new HttpError(422, 'action_mode_not_allowed');
        }

        if ((in_array($mode, ['irreversible', 'confirmed'], true) || $isHighRiskNonDeferrable) && !$confirmDangerous) {
            throw new HttpError(422, 'confirmation_required');
        }
        if (!in_array($actionKey, [...WorkspaceOperationLog::DEFERRABLE, 'trash.purge', 'trash.empty'], true)) {
            throw new HttpError(422, 'unsupported_action_key');
        }
        if (($rawEntityType !== null && !is_string($rawEntityType))
            || $entityType === 'workspace.upload' || strlen($entityType) > 80
            || ($entityType !== '' && preg_match('/\A[a-z0-9]+(?:[._-][a-z0-9]+)*\z/', $entityType) !== 1)) {
            throw new HttpError(422, 'invalid_operation');
        }

        $delaySeconds = 0;
        if ($mode === 'deferred') {
            $delaySeconds = isset($input['delaySeconds']) && is_numeric($input['delaySeconds'])
                ? (int) $input['delaySeconds']
                : 15;
            if ($delaySeconds < 1 || $delaySeconds > 86400) {
                throw new HttpError(422, 'invalid_delay_seconds');
            }
        }

        // The Trash owner commits the deletion before cleaning up external storage.
        $purgeResult = null;
        $isPurge = $actionKey === 'trash.purge';
        $isEmptyTrash = $actionKey === 'trash.empty';
        if ($isPurge || $isEmptyTrash) {
            if ($isPurge && $entityId === null) {
                throw new HttpError(422, 'trash_id_required');
            }
            $purgeResult = $isPurge
                ? $this->trash->deletePermanent($identity, $orgId, $entityId)
                : $this->trash->emptyTrash($identity, $orgId);
            $entityType = (string) ($purgeResult['entityType'] ?? 'workspace.trash');
            $payload = [];
        }

        return $this->log->change('workspace.action.executed', function () use (
            $identity,
            $orgId,
            $personId,
            $actionKey,
            $entityType,
            $entityId,
            $payload,
            $mode,
            $delaySeconds,
            $purgeResult,
        ): array {
            $result = $mode === 'deferred' ? [] : ($purgeResult ?? $this->applyEffect(
                $identity,
                $orgId,
                $actionKey,
                $entityType,
                $entityId,
                $payload,
            ));
            // A caller cannot leave a completed effect running via payload.initialStatus.
            $status = match ($mode) {
                'deferred' => 'pending',
                'reversible' => 'undoable',
                default => 'completed',
            };
            return $this->insertOperation(
                orgId: $orgId,
                accountId: $identity->accountId,
                personId: $personId,
                actionKey: $actionKey,
                entityType: $entityType,
                entityId: $entityId,
                payload: $payload,
                mode: $mode,
                status: $status,
                undoDeadlineSql: $status === 'undoable' ? sprintf("now() + interval '%d seconds'", self::UNDO_WINDOW_SECONDS) : null,
                executeDelaySeconds: $mode === 'deferred' ? $delaySeconds : null,
                result: $result,
                finalized: $status === 'completed',
            );
        });
    }

    /**
     * The client may save a private batch history entry or follow its own actual media upload.
     * Only the Media owner can attest a live asset's state.
     *
     * @param array<string,mixed> $input
     * @return array<string,mixed>
     */
    public function trackOperation(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        $rawId = $input['operationId'] ?? $input['id'] ?? null;
        $asset = $input['entityId'] ?? null;
        $status = $input['status'] ?? null;
        $entityType = $input['entityType'] ?? 'media.asset';
        if (($input['actionKey'] ?? 'media.upload') !== 'media.upload'
            || !in_array($entityType, ['workspace.upload', 'media.asset'], true)
            || ($rawId !== null && !is_string($rawId)) || ($asset !== null && !is_string($asset))
            || ($status !== null && !in_array($status, ['pending', 'running', 'completed', 'failed', 'cancelled'], true))) {
            throw new HttpError(422, 'invalid_operation');
        }
        $entityId = $asset !== null ? RealtimeService::assertUuid($asset, 'entityId') : null;
        if ($entityType === 'workspace.upload') {
            if ($rawId !== null || $entityId === null || $status !== 'completed') {
                throw new HttpError(422, 'invalid_operation');
            }
            return $this->saveUploadHistory($orgId, $identity->accountId, $personId, $entityId);
        }

        $opId = $rawId !== null ? RealtimeService::assertUuid($rawId, 'operationId') : null;
        if ($opId !== null) {
            $linked = $this->db->createCommand(
                "SELECT entity_id::text FROM workspace.operations
                 WHERE id=CAST(:op AS uuid) AND organization_id=CAST(:org AS uuid)
                   AND account_id=CAST(:account AS uuid) AND person_id=CAST(:person AS uuid)
                   AND action_key='media.upload' AND entity_type='media.asset' AND mode='background'",
                [':op' => $opId, ':org' => $orgId, ':account' => $identity->accountId, ':person' => $personId],
            )->queryScalar();
            if (!is_string($linked) || ($entityId !== null && strcasecmp($entityId, $linked) !== 0)) {
                throw new HttpError(404, 'operation_not_found');
            }
            $entityId = $linked;
        }
        if ($entityId === null) {
            throw new HttpError(422, 'invalid_operation');
        }

        return $this->db->transaction(function () use ($identity, $orgId, $personId, $entityId, $opId, $status): array {
            // Lock in the owner's order (asset, then operation). Concurrent tracking and
            // terminal callbacks cannot miss each other or create duplicate entries.
            $assetStatus = $this->media->ownedUploadStatus(new MediaScope($orgId, $identity), $entityId);
            if ($assetStatus === null) {
                throw new HttpError(404, 'not_found');
            }
            $actual = WorkspaceOperationLog::uploadStatus($assetStatus);
            if ($status !== null && $status !== $actual && !($status === 'pending' && $actual === 'running')) {
                throw new HttpError(409, 'operation_status_conflict');
            }
            if ($assetStatus->isTerminal()) {
                $this->log->settled($entityId, $orgId, $identity->accountId, $personId, $assetStatus);
            }
            $params = [':org' => $orgId, ':account' => $identity->accountId, ':person' => $personId, ':asset' => $entityId];
            if ($opId !== null) {
                $params[':op'] = $opId;
            }
            $row = $this->db->createCommand(
                'SELECT ' . WorkspaceOperationLog::SELECT_COLUMNS . " FROM workspace.operations
                 WHERE organization_id=CAST(:org AS uuid) AND account_id=CAST(:account AS uuid)
                   AND person_id=CAST(:person AS uuid) AND entity_type='media.asset'
                   AND entity_id=CAST(:asset AS uuid) AND action_key='media.upload' AND mode='background'"
                . ($opId === null ? '' : ' AND id=CAST(:op AS uuid)') . ' ORDER BY created_at DESC, id DESC LIMIT 1',
                $params,
            )->queryOne();
            if (is_array($row)) {
                return WorkspaceOperationLog::hydrate($row);
            }
            if ($opId !== null) {
                throw new HttpError(404, 'operation_not_found');
            }
            $op = $this->insertOperation(
                orgId: $orgId,
                accountId: $identity->accountId,
                personId: $personId,
                actionKey: 'media.upload',
                entityType: 'media.asset',
                entityId: $entityId,
                payload: [],
                mode: 'background',
                status: $actual,
                undoDeadlineSql: null,
                executeDelaySeconds: null,
                result: [],
                finalized: $assetStatus->isTerminal(),
            );
            $this->log->record($op);
            return $op;
        });
    }

    /** @return array<string, mixed> */
    private function saveUploadHistory(string $orgId, string $accountId, string $personId, string $batchId): array
    {
        return $this->db->transaction(function () use ($orgId, $accountId, $personId, $batchId): array {
            // Serialize a retry with the original request even if its HTTP response was lost.
            $this->db->createCommand('SELECT pg_advisory_xact_lock(hashtextextended(:key, 0))', [
                ':key' => strtolower("workspace.upload:$orgId:$accountId:$batchId"),
            ])->queryScalar();
            $existing = $this->db->createCommand(
                'SELECT ' . WorkspaceOperationLog::SELECT_COLUMNS . " FROM workspace.operations
                 WHERE organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid)
                   AND entity_type = 'workspace.upload' AND entity_id = CAST(:batch AS uuid)",
                [':org' => $orgId, ':account' => $accountId, ':batch' => $batchId],
            )->queryOne();
            if (is_array($existing)) {
                return WorkspaceOperationLog::hydrate($existing);
            }

            $op = $this->insertOperation(
                orgId: $orgId,
                accountId: $accountId,
                personId: $personId,
                actionKey: 'media.upload',
                entityType: 'workspace.upload',
                entityId: $batchId,
                payload: [],
                mode: 'background',
                status: 'completed',
                undoDeadlineSql: null,
                executeDelaySeconds: null,
                result: [],
                finalized: true,
            );
            $this->log->record($op);
            return $op;
        });
    }

    /**
     * Atomically undoes a reversible operation within its 10-second undo window using CAS.
     *
     * @return array<string, mixed>
     */
    public function undo(AuthenticatedIdentity $identity, string $organizationId, string $operationId): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $opId = RealtimeService::assertUuid($operationId, 'operationId');

        return $this->log->change('workspace.operation.undone', function () use ($identity, $orgId, $personId, $opId): array {
            $row = $this->db->createCommand(
                "UPDATE workspace.operations
                 SET status = 'undone',
                     revision = revision + 1,
                     finalized_at = NOW(),
                     updated_at = NOW()
                 WHERE id = CAST(:id AS uuid)
                   AND organization_id = CAST(:org AS uuid)
                   AND account_id = CAST(:account AS uuid) AND person_id=CAST(:person AS uuid)
                   AND status = 'undoable'
                   AND undo_deadline > NOW()
                   AND finalized_at IS NULL
                 RETURNING " . WorkspaceOperationLog::SELECT_COLUMNS,
                [
                    ':id' => $opId,
                    ':org' => $orgId,
                    ':account' => $identity->accountId, ':person' => $personId,
                ],
            )->queryOne();

            if (!is_array($row)) {
                $existing = $this->db->createCommand(
                    'SELECT account_id::text AS "accountId", status, undo_deadline::text AS "undoDeadline"
                     FROM workspace.operations
                     WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)',
                    [':id' => $opId, ':org' => $orgId],
                )->queryOne();

                if (!is_array($existing)) {
                    throw new HttpError(404, 'operation_not_found');
                }
                if (strcasecmp((string) $existing['accountId'], $identity->accountId) !== 0) {
                    throw new HttpError(403, 'access_denied');
                }
                if ($existing['status'] === 'undone') {
                    throw new HttpError(409, 'already_undone');
                }
                if (in_array($existing['status'], ['undoable', 'committed', 'completed'], true)) {
                    throw new HttpError(409, 'undo_window_expired');
                }
                throw new HttpError(409, 'operation_not_undoable');
            }

            $hydrated = WorkspaceOperationLog::hydrate($row);
            $this->reverseEffect($identity, $orgId, $hydrated);

            return $hydrated;
        });
    }

    /** @return array<string,mixed> */
    private function ownOperation(AuthenticatedIdentity $identity, string $orgId, string $opId, bool $lock = false): array
    {
        $row = $this->db->createCommand(
            'SELECT ' . WorkspaceOperationLog::SELECT_COLUMNS . '
             FROM workspace.operations WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)'
            . ($lock ? ' FOR UPDATE' : ''),
            [':id' => $opId, ':org' => $orgId],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(404, 'operation_not_found');
        }
        if (strcasecmp((string) $row['accountId'], $identity->accountId) !== 0
            || strcasecmp((string) $row['personId'], (string) $identity->personId) !== 0) {
            throw new HttpError(403, 'access_denied');
        }
        return WorkspaceOperationLog::hydrate($row);
    }

    /** @return array<string,mixed> */
    public function cancel(AuthenticatedIdentity $identity, string $organizationId, string $operationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $opId = RealtimeService::assertUuid($operationId, 'operationId');
        $operation = $this->ownOperation($identity, $orgId, $opId);
        if (!$operation['canCancel']) {
            throw new HttpError(409, 'operation_cannot_cancel');
        }
        if ($operation['mode'] === 'background') {
            $scope = new MediaScope($orgId, $identity);
            $assetId = (string) $operation['entityId'];
            if ($assetId === '' || $this->media->ownedUploadStatus($scope, $assetId) === null) {
                throw new HttpError(404, 'not_found');
            }
            try {
                $this->media->cancelUpload($scope, $assetId);
            } catch (MediaError $error) {
                throw new HttpError($error->status, $error->reason);
            }
            $cancelled = $this->ownOperation($identity, $orgId, $opId);
            if ($cancelled['status'] !== 'cancelled') {
                throw new HttpError(409, 'operation_cannot_cancel');
            }
            return $cancelled;
        }

        return $this->log->change('workspace.operation.cancelled', function () use ($identity, $orgId, $opId): array {
            $row = $this->db->createCommand(
                "UPDATE workspace.operations
                 SET status = 'cancelled', revision = revision + 1, finalized_at = NOW(), updated_at = NOW()
                 WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
                   AND account_id = CAST(:account AS uuid) AND person_id = CAST(:person AS uuid)
                   AND mode = 'deferred' AND status IN ('pending', 'running') AND finalized_at IS NULL
                 RETURNING " . WorkspaceOperationLog::SELECT_COLUMNS,
                [':id' => $opId, ':org' => $orgId, ':account' => $identity->accountId, ':person' => $identity->personId],
            )->queryOne();
            if (!is_array($row)) {
                throw new HttpError(409, 'operation_cannot_cancel');
            }
            return WorkspaceOperationLog::hydrate($row);
        });
    }

    /** @return array<string, mixed> */
    public function retry(AuthenticatedIdentity $identity, string $organizationId, string $operationId): array
    {
        $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $opId = RealtimeService::assertUuid($operationId, 'operationId');

        return $this->log->change('workspace.operation.retried', function () use ($identity, $orgId, $opId): array {
            $op = $this->ownOperation($identity, $orgId, $opId, true);
            if (!$op['canRetry']) {
                throw new HttpError(409, 'operation_cannot_retry');
            }
            return $this->finishDeferred($op, $this->executeDeferred($op, $identity, $orgId));
        });
    }

    /**
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, hasMore: bool, offset: int}
     */
    public function listOperations(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');

        // Lazily commit overdue undoable operations so status stays fresh on read
        $this->commitOverdueUndoable(50);

        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 30));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        $status = is_string($query['status'] ?? null) && $query['status'] !== '' ? $query['status'] : null;

        $where = 'organization_id = CAST(:org AS uuid) AND account_id = CAST(:account AS uuid) AND person_id = CAST(:person AS uuid)';
        $params = [
            ':org' => $orgId,
            ':account' => $identity->accountId, ':person' => $personId,
            ':limit' => $limit + 1,
            ':offset' => $offset,
        ];
        if ($status !== null) {
            $where .= ' AND status = :status';
            $params[':status'] = $status;
        }

        $rows = $this->db->createCommand(
            'SELECT ' . WorkspaceOperationLog::SELECT_COLUMNS . "
             FROM workspace.operations
             WHERE {$where}
             ORDER BY " . WorkspaceOperationLog::ACTIVE_CONDITION . " DESC NULLS LAST, created_at DESC, id DESC
             LIMIT :limit OFFSET :offset",
            $params,
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $items[] = WorkspaceOperationLog::hydrate($r);
        }

        return ['items' => $items, 'hasMore' => $hasMore, 'offset' => $offset];
    }

    /**
     * Atomically commits overdue undoable operations and executes due deferred operations.
     */
    public function processDue(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        $processed = $this->commitOverdueUndoable($limit);
        $processed += $this->executeDueDeferred($limit);
        return $processed;
    }

    public function commitOverdueUndoable(int $limit = 100): int
    {
        return $this->db->transaction(function () use ($limit): int {
            $rows = $this->db->createCommand(
                "WITH due AS (
                    SELECT id FROM workspace.operations
                    WHERE status = 'undoable' AND undo_deadline <= now() AND finalized_at IS NULL
                    ORDER BY undo_deadline, id
                    LIMIT :limit FOR UPDATE SKIP LOCKED
                )
                UPDATE workspace.operations SET status='committed', revision=revision+1, finalized_at=now(), updated_at=now()
                WHERE id IN (SELECT id FROM due) AND status='undoable' AND finalized_at IS NULL
                RETURNING " . WorkspaceOperationLog::SELECT_COLUMNS,
                [':limit' => max(1, min(500, $limit))],
            )->queryAll();
            /** @var array<string,mixed> $row */
            foreach ($rows as $row) {
                $this->log->record(WorkspaceOperationLog::hydrate($row), 'workspace.operation.committed');
            }
            return count($rows);
        });
    }

    private function executeDueDeferred(int $limit): int
    {
        $processed = 0;
        while ($processed < $limit) {
            // The row lock is the claim. It disappears on a crash, and the next
            // worker can also recover rows left running by the previous runner.
            $found = $this->db->transaction(function (): bool {
                $row = $this->db->createCommand(
                    'SELECT ' . WorkspaceOperationLog::SELECT_COLUMNS . "
                     FROM workspace.operations WHERE mode='deferred' AND status IN ('pending','running')
                       AND execute_at <= now() AND finalized_at IS NULL
                     ORDER BY execute_at, id LIMIT 1 FOR UPDATE SKIP LOCKED",
                )->queryOne();
                if (!is_array($row)) {
                    return false;
                }
                $operation = WorkspaceOperationLog::hydrate($row);
                try {
                    // A savepoint rolls back any partial domain writes on a business rejection.
                    $result = $this->db->transaction(function () use ($operation): array {
                        $identity = $this->loadIdentityForAccount((string) $operation['accountId'], (string) $operation['personId']);
                        $orgId = (string) $operation['organizationId'];
                        $this->access->assertAccess($identity, $orgId);
                        return $this->executeDeferred($operation, $identity, $orgId);
                    });
                } catch (HttpError $error) {
                    if ($error->status >= 500) {
                        throw $error;
                    }
                    $failed = $this->finishDeferred($operation, [], $error->reason);
                    $this->log->record($failed, 'workspace.operation.failed');
                    return true;
                }
                // Database, audit and outbox failures abort this whole transaction.
                $completed = $this->finishDeferred($operation, $result);
                $this->log->record($completed, 'workspace.action.executed');
                return true;
            });
            if (!$found) {
                break;
            }
            ++$processed;
        }
        return $processed;
    }

    /**
     * @param array<string,mixed> $op
     * @return array<string,mixed>
     */
    private function executeDeferred(array $op, AuthenticatedIdentity $identity, string $orgId): array
    {
        if (!in_array($op['actionKey'], WorkspaceOperationLog::DEFERRABLE, true)) {
            throw new HttpError(422, 'unsupported_action_key');
        }
        /** @var array<string,mixed> $payload */
        $payload = $op['payload'];
        return $this->applyEffect(
            $identity,
            $orgId,
            $op['actionKey'],
            (string) $op['entityType'],
            $op['entityId'] === null ? null : (string) $op['entityId'],
            $payload,
        );
    }

    /**
     * @param array<string,mixed> $op
     * @param array<string,mixed> $result
     * @return array<string,mixed>
     */
    private function finishDeferred(array $op, array $result, ?string $error = null): array
    {
        $row = $this->db->createCommand(
            "UPDATE workspace.operations
             SET status=:status, result=CAST(:result AS jsonb), error_code=:error, error_message=NULL,
                 revision=revision+1, finalized_at=now(), updated_at=now()
             WHERE id=CAST(:id AS uuid) AND revision=:revision AND mode='deferred'
             RETURNING " . WorkspaceOperationLog::SELECT_COLUMNS,
            [
                ':id' => $op['id'], ':revision' => $op['revision'],
                ':status' => $error === null ? 'completed' : 'failed',
                ':result' => $result === [] ? '{}' : json_encode($result, JSON_THROW_ON_ERROR),
                ':error' => $error === null ? null : substr($error, 0, 80),
            ],
        )->queryOne();
        if (!is_array($row)) {
            throw new HttpError(409, 'operation_state_conflict');
        }
        return WorkspaceOperationLog::hydrate($row);
    }

    /**
     * @param array<string, mixed> $payload
     * @return array<string, mixed>
     */
    private function applyEffect(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $actionKey,
        string $entityType,
        ?string $entityId,
        array $payload,
    ): array {
        /** @var array<string, mixed> */
        return match ($actionKey) {
            'workspace.preference.set' => $this->preferences->apply($identity, $orgId, $payload),
            'notifications.mark_read' => $this->applyNotificationAction($identity, $orgId, $entityId, $payload, false),
            'notifications.archive' => $this->applyNotificationAction($identity, $orgId, $entityId, $payload, true),
            'trash.move' => $this->applyTrashMove($identity, $orgId, $entityType, $entityId),
            'chat.pin' => $this->applyChatPin($identity, $orgId, $entityId, $payload),
            default => throw new HttpError(422, 'unsupported_action_key'),
        };
    }

    /** @param array<string, mixed> $op */
    private function reverseEffect(
        AuthenticatedIdentity $identity,
        string $orgId,
        array $op,
    ): void {
        $actionKey = (string) $op['actionKey'];
        /** @var array<string, mixed> $result */
        $result = is_array($op['result']) ? $op['result'] : [];

        match ($actionKey) {
            'workspace.preference.set' => $this->preferences->undo($identity, $orgId, $result),
            'notifications.mark_read' => $this->reverseNotifications($identity, $orgId, $result, false),
            'notifications.archive' => $this->reverseNotifications($identity, $orgId, $result, true),
            'trash.move' => $this->reverseTrashMove($identity, $orgId, $result),
            'chat.pin' => $this->reverseChatPin($identity, $orgId, $result),
            default => throw new HttpError(409, 'action_not_reversible'),
        };
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyNotificationAction(
        AuthenticatedIdentity $identity,
        string $orgId,
        ?string $entityId,
        array $payload,
        bool $archive,
    ): array {
        $ids = $this->collectNotificationIds($entityId, $payload);
        if ($ids === []) {
            throw new HttpError(422, 'notification_id_required');
        }
        $changed = $archive
            ? $this->notifications->bulkArchive($identity, $orgId, ['ids' => $ids])['ids']
            : $this->notifications->bulkRead($identity, $orgId, ['ids' => $ids])['ids'];
        if ($changed === []) {
            throw new HttpError(404, 'not_found');
        }
        return [$archive ? 'archivedIds' : 'markedReadIds' => $changed];
    }

    /** @param array<string,mixed> $result */
    private function reverseNotifications(AuthenticatedIdentity $identity, string $orgId, array $result, bool $archive): void
    {
        $ids = self::stringList($result[$archive ? 'archivedIds' : 'markedReadIds'] ?? null);
        $changed = $archive
            ? $this->notifications->bulkArchive($identity, $orgId, ['ids' => $ids, 'archived' => false])['ids']
            : $this->notifications->bulkRead($identity, $orgId, ['ids' => $ids, 'read' => false])['ids'];
        if ($ids === [] || count($ids) !== count($changed)) {
            // The outer transaction also rolls back the partial changes and their events.
            throw new HttpError(409, 'operation_conflict');
        }
    }

    /** @return list<string> */
    private static function stringList(mixed $raw): array
    {
        if (!is_array($raw)) {
            return [];
        }
        $out = [];
        foreach ($raw as $v) {
            if (is_string($v) && $v !== '') {
                $out[] = $v;
            }
        }
        return $out;
    }

    /** @return array<string, mixed> */
    private function applyTrashMove(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $entityType,
        ?string $entityId,
    ): array {
        if ($entityType === '' || $entityId === null) {
            throw new HttpError(422, 'entity_required');
        }
        $trashItem = $this->trash->moveToTrash($identity, $orgId, $entityType, $entityId);
        return [
            'trashId' => (string) $trashItem['id'],
            'entityType' => $entityType,
            'entityId' => $entityId,
            'title' => (string) $trashItem['title'],
        ];
    }

    /** @param array<string, mixed> $result */
    private function reverseTrashMove(
        AuthenticatedIdentity $identity,
        string $orgId,
        array $result,
    ): void {
        $trashId = (string) ($result['trashId'] ?? '');
        if ($trashId === '') {
            throw new HttpError(409, 'trash_item_missing');
        }
        $this->trash->restore($identity, $orgId, $trashId, true);
    }

    /** @param array<string, mixed> $payload @return array<string, mixed> */
    private function applyChatPin(AuthenticatedIdentity $identity, string $orgId, ?string $entityId, array $payload): array
    {
        $rawRoomId = $payload['roomId'] ?? null;
        $roomId = is_string($rawRoomId) && $rawRoomId !== ''
            ? $rawRoomId
            : ($entityId ?? throw new HttpError(422, 'room_id_required'));
        $messageId = $payload['messageId'] ?? null;
        return $this->chat->pinMessage($identity, $orgId, $roomId, is_string($messageId) ? $messageId : null);
    }

    /** @param array<string, mixed> $result */
    private function reverseChatPin(AuthenticatedIdentity $identity, string $orgId, array $result): void
    {
        $roomId = $result['roomId'] ?? null;
        if (is_string($roomId) && $roomId !== '') {
            $previous = $result['previousPinnedMessageId'] ?? null;
            $this->chat->pinMessage($identity, $orgId, $roomId, is_string($previous) ? $previous : null, $result);
        }
    }

    /**
     * @param array<string, mixed> $payload
     * @return list<string>
     */
    private function collectNotificationIds(?string $entityId, array $payload): array
    {
        $seen = [];
        $ids = [];
        if ($entityId !== null) {
            $seen[$entityId] = true;
            $ids[] = $entityId;
        }
        $rawIds = $payload['ids'] ?? null;
        if (is_array($rawIds)) {
            $count = 0;
            foreach ($rawIds as $raw) {
                if (++$count > 100) {
                    break;
                }
                if (is_string($raw) && $raw !== '') {
                    $uuid = RealtimeService::assertUuid($raw, 'ids');
                    if (!isset($seen[$uuid])) {
                        $seen[$uuid] = true;
                        $ids[] = $uuid;
                    }
                }
            }
        }
        return $ids;
    }

    /**
     * @param array<string, mixed> $payload
     * @param array<string, mixed> $result
     * @return array<string, mixed>
     */
    private function insertOperation(
        string $orgId,
        string $accountId,
        string $personId,
        string $actionKey,
        string $entityType,
        ?string $entityId,
        array $payload,
        string $mode,
        string $status,
        ?string $undoDeadlineSql,
        ?int $executeDelaySeconds,
        array $result,
        bool $finalized,
    ): array {
        $undoExpr = $undoDeadlineSql ?? 'NULL';
        $execExpr = $executeDelaySeconds !== null
            ? sprintf("now() + interval '%d seconds'", $executeDelaySeconds)
            : 'NULL';
        $finalizedExpr = $finalized ? 'now()' : 'NULL';

        $row = $this->db->createCommand(
            "INSERT INTO workspace.operations (
                organization_id, account_id, person_id, action_key, entity_type, entity_id,
                payload, mode, status, undo_deadline, execute_at, result, finalized_at
             ) VALUES (
                CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid), :actionKey, :entityType, CAST(:entityId AS uuid),
                CAST(:payload AS jsonb), :mode, :status, {$undoExpr}, {$execExpr}, CAST(:result AS jsonb), {$finalizedExpr}
             )
             RETURNING " . WorkspaceOperationLog::SELECT_COLUMNS,
            [
                ':org' => $orgId,
                ':account' => $accountId,
                ':person' => $personId !== '' ? $personId : null,
                ':actionKey' => $actionKey,
                ':entityType' => $entityType,
                ':entityId' => $entityId,
                ':payload' => $payload === [] ? '{}' : json_encode($payload, JSON_THROW_ON_ERROR),
                ':mode' => $mode,
                ':status' => $status,
                ':result' => $result === [] ? '{}' : json_encode($result, JSON_THROW_ON_ERROR),
            ],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(500, 'operation_insert_failed');
        }
        return WorkspaceOperationLog::hydrate($row);
    }

    private function loadIdentityForAccount(string $accountId, string $personId): AuthenticatedIdentity
    {
        $account = $this->accounts->findById($accountId);
        if ($account === null || $account->status !== 'active' || $account->disabledAt !== null
            || $account->archivedAt !== null || $personId === '' || $account->personId !== $personId) {
            throw new HttpError(403, 'access_denied');
        }
        // Scheduled work belongs to the account, not to a browser session.
        return new AuthenticatedIdentity(
            accountId: $accountId,
            personId: $personId,
            sessionId: '',
            roles: array_column($this->permissions->getRoles($accountId), 'code'),
            permissions: array_column($this->permissions->getPermissions($accountId), 'code'),
            locale: null,
            timezone: null,
        );
    }

    private static function isHighRiskAction(string $actionKey): bool
    {
        foreach (['auth.', 'security.', 'finance.', 'billing.', 'payment.', 'trash.purge', 'trash.empty'] as $prefix) {
            if ($actionKey === $prefix || str_starts_with($actionKey, $prefix)) {
                return true;
            }
        }
        return false;
    }
}
