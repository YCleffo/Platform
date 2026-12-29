<?php

declare(strict_types=1);

namespace App\Workspace\Application;

use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Application\TranslationService;
use App\Media\Application\MediaService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Application\StorageError;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\WorkspaceStorageTrash;
use App\Workspace\Domain\WorkspaceAccess;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

final readonly class WorkspaceTrashService implements WorkspaceStorageTrash
{
    private const string ORGANIZATION_ITEM = "payload->>'trashScope' = 'organization'";

    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAccess $access,
        private TrashProviderRegistry $providers,
        private WorkspaceAudit $audit,
        private RealtimeService $realtime,
        private StorageCleanup $cleanup,
        private TranslationService $translations,
        private WorkspaceItemLabels $labels,
        private ?MediaService $media = null,
    ) {}

    public function trashStorageFile(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $spaceId,
        string $path,
        ?string $liveFileId,
        ?string $requestedFileId,
    ): ?string {
        if ($liveFileId !== null) {
            $item = $this->moveToTrash($identity, $organizationId, 'storage.file', $liveFileId);
            return (string) $item['id'];
        }
        $personId = $this->access->assertAccess($identity, $organizationId);
        $item = $this->findStorageTombstone(
            $organizationId,
            $spaceId,
            $path,
            $requestedFileId,
            $identity->accountId,
            $personId,
        );
        return $item['trashId'] ?? null;
    }

    public function storageTombstone(string $organizationId, string $spaceId, string $path): ?array
    {
        return $this->findStorageTombstone($organizationId, $spaceId, $path);
    }

    /** @return array{trashId:string,fileId:string}|null */
    private function findStorageTombstone(
        string $organizationId,
        string $spaceId,
        string $path,
        ?string $fileId = null,
        ?string $accountId = null,
        ?string $personId = null,
    ): ?array {
        $where = "organization_id=CAST(:org AS uuid) AND entity_type='storage.file'
                  AND restore_status='trashed' AND payload->>'spaceId'=:space AND payload->>'path'=:path";
        $params = [':org' => $organizationId, ':space' => $spaceId, ':path' => $path];
        if ($fileId !== null) {
            $where .= ' AND entity_id=CAST(:file AS uuid)';
            $params[':file'] = $fileId;
        }
        if ($accountId !== null) {
            $where .= ' AND (deleted_by_account_id=CAST(:account AS uuid) OR deleted_by_person_id=CAST(:person AS uuid))';
            $params[':account'] = $accountId;
            $params[':person'] = $personId;
        }
        $row = $this->db->createCommand(
            "SELECT id::text AS \"trashId\", entity_id::text AS \"fileId\"
             FROM workspace.trash_items WHERE {$where} ORDER BY deleted_at DESC, id DESC LIMIT 1",
            $params,
        )->queryOne();
        return is_array($row) ? ['trashId' => (string) $row['trashId'], 'fileId' => (string) $row['fileId']] : null;
    }

    /** @return array{string, array<non-empty-string, string>} */
    private function visibleTrash(AuthenticatedIdentity $identity, string $orgId, string $personId, bool $personalOnly = false): array
    {
        // Items of a disabled module wait untouched until the module can handle them again.
        $where = "organization_id = CAST(:org AS uuid) AND restore_status = 'trashed'
            AND entity_type = ANY(string_to_array(:types, ',')) AND (deleted_by_account_id IS NOT NULL OR payload->>'trashScope' = 'organization')";
        $params = [':org' => $orgId, ':types' => implode(',', $this->providers->entityTypes())];
        if ($personalOnly || !$this->access->isOrgAdmin($identity)) {
            $where .= ' AND (deleted_by_account_id = CAST(:account AS uuid) OR deleted_by_person_id = CAST(:person AS uuid))';
            $params[':account'] = $identity->accountId;
            $params[':person'] = $personId;
        }
        return [$where, $params];
    }

    /**
     * @param array<string, mixed> $query
     * @return array<string, mixed>
     */
    public function listTrash(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $query = [],
        ?LocaleContext $locale = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $limit = max(1, min(100, isset($query['limit']) && is_numeric($query['limit']) ? (int) $query['limit'] : 50));
        $offset = max(0, isset($query['offset']) && is_numeric($query['offset']) ? (int) $query['offset'] : 0);
        [$where, $params] = $this->visibleTrash($identity, $orgId, $personId);
        $category = $query['category'] ?? '';
        $entityType = $query['entityType'] ?? '';
        if (!is_string($category) || !is_string($entityType)) {
            return ['items' => [], 'total' => 0, 'hasMore' => false, 'offset' => $offset];
        }
        if ($category === 'files') {
            $where .= " AND entity_type IN ('storage.file', 'media.asset')";
        } elseif ($category !== '' && $category !== 'all') {
            $where .= ' AND entity_type = :category';
            $params[':category'] = match ($category) {
                'documents' => 'media.asset',
                'tests', 'activities', 'activity.item' => 'activity.definition',
                'homework' => 'education.homework',
                default => $category,
            };
        }
        if ($entityType !== '') {
            $where .= ' AND entity_type = :entityType';
            $params[':entityType'] = $entityType === 'activity.item' ? 'activity.definition' : $entityType;
        }
        foreach ([':category', ':entityType'] as $filter) {
            if (isset($params[$filter]) && !in_array($params[$filter], $this->providers->entityTypes(), true)) {
                return ['items' => [], 'total' => 0, 'hasMore' => false, 'offset' => $offset];
            }
        }

        $rows = $this->db->createCommand(
            "SELECT id::text, organization_id::text AS \"organizationId\",
                    deleted_by_account_id::text AS \"deletedByAccountId\",
                    deleted_by_person_id::text AS \"deletedByPersonId\",
                    entity_type AS \"entityType\", entity_id::text AS \"entityId\",
                    module_code AS \"moduleCode\", title, subtitle,
                    metadata::text AS \"metadataJson\", restore_status AS \"restoreStatus\",
                    expires_at::text AS \"expiresAt\", deleted_at::text AS \"deletedAt\"
             FROM workspace.trash_items
             WHERE {$where}
             ORDER BY deleted_at DESC, id DESC
             LIMIT :limit OFFSET :offset",
            $params + [':limit' => $limit + 1, ':offset' => $offset],
        )->queryAll();

        $hasMore = count($rows) > $limit;
        if ($hasMore) {
            array_pop($rows);
        }

        $mediaIds = [];
        foreach ($rows as $row) {
            if ($row['entityType'] === 'media.asset') {
                $mediaIds[] = (string) $row['entityId'];
            }
        }
        $thumbnails = $mediaIds !== [] && $this->access->isModuleEnabled('media')
            ? array_fill_keys($this->media?->availableTrashedThumbnails($orgId, $personId, $mediaIds) ?? [], true)
            : [];
        $items = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            $meta = json_decode((string) ($r['metadataJson'] ?? '{}'), true);
            $r['metadata'] = is_array($meta) ? $meta : [];
            $r['subtitle'] = $this->labels->trashSubtitle($r, $locale?->locale->tag ?? $identity->locale);
            $r['thumbnailAvailable'] = $r['entityType'] === 'media.asset' && isset($thumbnails[(string) $r['entityId']]);
            unset($r['metadataJson']);
            $items[] = $r;
        }

        $sharedCount = $this->access->canEmptyOrganizationTrash($identity)
            ? 'count(*) FILTER (WHERE ' . self::ORGANIZATION_ITEM . ')'
            : '0';
        $counts = $this->db->createCommand(
            "SELECT count(*) AS total, {$sharedCount} AS shared FROM workspace.trash_items WHERE {$where}",
            $params,
        )->queryOne();

        return [
            'items' => $items,
            'total' => (int) ($counts['total'] ?? 0),
            'canEmptyOrganizationTrash' => (int) ($counts['shared'] ?? 0) > 0,
            'hasMore' => $hasMore,
            'offset' => $offset,
        ];
    }

    /** @return array{stream:resource,mime:string,sizeBytes:int} */
    public function openThumbnail(AuthenticatedIdentity $identity, string $organizationId, string $trashId): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $tid = Uuid::assertAny($trashId, 'trashId');
        $item = $this->loadAuthorizedTrashItem($identity, $orgId, $personId, $tid, false);
        if ($item['restoreStatus'] !== 'trashed'
            || $item['entityType'] !== 'media.asset'
            || !$this->access->isModuleEnabled('media')) {
            throw new HttpError(404, 'not_found');
        }
        try {
            return $this->media?->openTrashedThumbnail($orgId, $personId, (string) $item['entityId'])
                ?? throw new HttpError(404, 'not_found');
        } catch (StorageError) {
            throw new HttpError(503, 'storage_unavailable');
        }
    }

    /** @return array<string, mixed> */
    public function moveToTrash(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $entityType,
        string $entityId,
        ?LocaleContext $locale = null,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $eid = Uuid::assertAny($entityId, 'entityId');

        [$row, $event] = $this->db->transaction(function () use ($identity, $orgId, $personId, $entityType, $eid): array {
            $row = $this->moveToTrashInTransaction($identity, $orgId, $personId, $entityType, $eid);
            $this->audit->record(
                action: 'workspace.trash.moved',
                actorAccountId: $identity->accountId,
                resourceType: $entityType,
                resourceId: $eid,
                metadata: [
                    'organizationId' => $orgId,
                    'entityType' => $entityType,
                    'entityId' => $eid,
                    'moduleCode' => (string) $row['moduleCode'],
                ],
            );
            $event = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $personId,
                eventType: 'workspace.trash.updated',
                payload: ['action' => 'moved', 'trashItem' => $row],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                targetPersonIds: [$personId],
                aggregateType: 'workspace_trash',
                aggregateId: (string) $row['id'],
            );
            return [$row, $event];
        });
        if ($this->db instanceof PdoConnectionInterface && !$this->db->getActivePdo()->inTransaction()) {
            $this->realtime->tryPushEvents([$event]);
        }

        $row['subtitle'] = $this->labels->trashSubtitle($row, $locale?->locale->tag ?? $identity->locale);
        return $row;
    }

    /**
     * Transactional core for moving an entity to Trash (shared with reversible `trash.move` action).
     *
     * @return array<string, mixed>
     */
    private function moveToTrashInTransaction(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $personId,
        string $entityType,
        string $entityId,
    ): array {
        $provider = $this->providers->get($entityType);
        $snapshot = $provider->trash($identity, $orgId, $entityId);

        $row = $this->db->createCommand(
            "INSERT INTO workspace.trash_items (
                organization_id, deleted_by_account_id, deleted_by_person_id,
                entity_type, entity_id, module_code, title, subtitle, metadata, payload, restore_status
            ) VALUES (
                CAST(:org AS uuid), CAST(:account AS uuid), CAST(:person AS uuid),
                :entityType, CAST(:entityId AS uuid), :moduleCode, :title, :subtitle,
                CAST(:metadata AS jsonb), CAST(:payload AS jsonb), 'trashed'
            )
            RETURNING id::text, organization_id::text AS \"organizationId\",
                      deleted_by_account_id::text AS \"deletedByAccountId\",
                      deleted_by_person_id::text AS \"deletedByPersonId\",
                      entity_type AS \"entityType\", entity_id::text AS \"entityId\",
                      module_code AS \"moduleCode\", title, subtitle,
                      metadata::text AS \"metadataJson\", payload::text AS \"payloadJson\",
                      restore_status AS \"restoreStatus\", expires_at::text AS \"expiresAt\",
                      deleted_at::text AS \"deletedAt\"",
            [
                ':org' => $orgId,
                ':account' => $identity->accountId,
                ':person' => $personId,
                ':entityType' => $entityType,
                ':entityId' => $entityId,
                ':moduleCode' => $provider->moduleCode(),
                ':title' => mb_substr($snapshot['title'], 0, 255),
                ':subtitle' => mb_substr($snapshot['subtitle'], 0, 255),
                ':metadata' => $snapshot['metadata'] === [] ? '{}' : json_encode($snapshot['metadata'], JSON_THROW_ON_ERROR),
                ':payload' => $snapshot['payload'] === [] ? '{}' : json_encode($snapshot['payload'], JSON_THROW_ON_ERROR),
            ],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(500, 'trash_insert_failed');
        }

        $row['metadata'] = $snapshot['metadata'];
        $row['payload'] = $snapshot['payload'];
        unset($row['metadataJson'], $row['payloadJson']);

        return $row;
    }

    /** @return array<string, mixed> */
    public function restore(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $trashId,
        bool $renameOnConflict = false,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $tid = Uuid::assertAny($trashId, 'trashId');

        [$result, $event] = $this->db->transaction(function () use ($identity, $orgId, $personId, $tid, $renameOnConflict): array {
            $result = $this->restoreInTransaction($identity, $orgId, $personId, $tid, $renameOnConflict);
            $this->audit->record(
                action: 'workspace.trash.restored',
                actorAccountId: $identity->accountId,
                resourceType: (string) $result['entityType'],
                resourceId: (string) $result['entityId'],
                metadata: [
                    'organizationId' => $orgId,
                    'entityType' => (string) $result['entityType'],
                    'entityId' => (string) $result['entityId'],
                    'renamed' => (bool) $result['renamed'],
                ],
            );
            $event = $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $personId,
                eventType: 'workspace.trash.updated',
                payload: ['action' => 'restored', 'trashId' => $tid, ...$result],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                targetPersonIds: [$personId],
                aggregateType: 'workspace_trash',
                aggregateId: $tid,
            );
            return [$result, $event];
        });
        if ($this->db instanceof PdoConnectionInterface && !$this->db->getActivePdo()->inTransaction()) {
            $this->realtime->tryPushEvents([$event]);
        }

        return $result;
    }

    /** @return array<string, mixed> */
    private function restoreInTransaction(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $personId,
        string $trashId,
        bool $renameOnConflict = false,
    ): array {
        $item = $this->loadAuthorizedTrashItem($identity, $orgId, $personId, $trashId, true);
        if ($item['restoreStatus'] !== 'trashed') {
            throw new HttpError(409, 'trash_item_not_restorable');
        }

        $provider = $this->providers->get((string) $item['entityType']);
        $names = new TrashRestoreName($this->translations, $identity->locale, $renameOnConflict);
        $restored = $provider->restore($orgId, $item, $names);

        $this->db->createCommand(
            "UPDATE workspace.trash_items
             SET restore_status = 'restored', restored_at = now()
             WHERE id = CAST(:id AS uuid)",
            [':id' => $trashId],
        )->execute();

        return [
            'id' => $trashId,
            'entityType' => (string) $item['entityType'],
            'entityId' => $restored['entityId'],
            'restoredTitle' => $restored['restoredTitle'],
            'renamed' => $restored['renamed'],
            'restoreStatus' => 'restored',
        ];
    }

    /** @return array<string, mixed> */
    public function deletePermanent(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $trashId,
    ): array {
        $personId = $this->access->assertAccess($identity, $organizationId);
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $tid = Uuid::assertAny($trashId, 'trashId');

        /** @var array{entityType: string, entityId: string, keys: list<string>} $purged */
        $purged = $this->db->transaction(function () use ($identity, $orgId, $personId, $tid): array {
            $item = $this->loadAuthorizedTrashItem($identity, $orgId, $personId, $tid, true);
            if ($item['restoreStatus'] !== 'trashed') {
                throw new HttpError(409, 'trash_item_already_finalized');
            }
            $result = $this->purgeItemInTransaction($orgId, $item);
            $this->cleanup->queue($result['keys']);
            return $result;
        });

        $purgedS3Keys = $this->cleanup->deleteQueued($purged['keys']);

        $this->audit->record(
            action: 'workspace.trash.purged',
            actorAccountId: $identity->accountId,
            resourceType: $purged['entityType'],
            resourceId: $purged['entityId'],
            metadata: [
                'organizationId' => $orgId,
                'entityType' => $purged['entityType'],
                'entityId' => $purged['entityId'],
            ],
        );

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'workspace.trash.updated',
            payload: ['action' => 'purged', 'trashId' => $tid, 'entityType' => $purged['entityType'], 'entityId' => $purged['entityId']],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'workspace_trash',
            aggregateId: $tid,
        );

        return [
            'id' => $tid,
            'entityType' => $purged['entityType'],
            'entityId' => $purged['entityId'],
            'purged' => true,
            'purgedStorageKeys' => $purgedS3Keys,
        ];
    }

    /** @return array{purgedCount: int, purgedStorageKeys: list<string>} */
    public function emptyTrash(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->purgeTrashScope($identity, $organizationId, false);
    }

    /** @return array{purgedCount: int, purgedStorageKeys: list<string>} */
    public function emptyOrganizationTrash(AuthenticatedIdentity $identity, string $organizationId, bool $confirmed): array
    {
        if (!$confirmed) {
            throw new HttpError(422, 'confirmation_required');
        }
        return $this->purgeTrashScope($identity, $organizationId, true);
    }

    /** @return array{purgedCount: int, purgedStorageKeys: list<string>} */
    private function purgeTrashScope(AuthenticatedIdentity $identity, string $organizationId, bool $shared): array
    {
        $orgId = Uuid::assertAny($organizationId, 'organizationId');

        /** @var array{count: int, keys: list<string>, personId: string} $result */
        $result = $this->db->transaction(function () use ($identity, $orgId, $shared): array {
            $personId = $this->access->assertAccess($identity, $orgId);
            if ($shared && !$this->access->canEmptyOrganizationTrash($identity)) {
                throw new HttpError(403, 'access_denied');
            }
            [$where, $params] = $this->visibleTrash($identity, $orgId, $personId, personalOnly: !$shared);
            // Only the provider's snapshot can mark a shared item. Legacy snapshots remain personal.
            $where .= $shared
                ? ' AND ' . self::ORGANIZATION_ITEM
                : " AND (NOT jsonb_exists(payload, 'trashScope') OR payload->>'trashScope' = 'personal')";
            $sql = "SELECT id::text, organization_id::text AS \"organizationId\",
                           deleted_by_account_id::text AS \"deletedByAccountId\",
                           deleted_by_person_id::text AS \"deletedByPersonId\",
                           entity_type AS \"entityType\", entity_id::text AS \"entityId\",
                           module_code AS \"moduleCode\", title, subtitle,
                           metadata::text AS \"metadataJson\", payload::text AS \"payloadJson\",
                           restore_status AS \"restoreStatus\"
                    FROM workspace.trash_items
                    WHERE {$where}";
            // A single cursor keeps the original selection, even if another user
            // trashes more items while a batch is being processed.
            $sql .= ' ORDER BY deleted_at ASC, id ASC FOR UPDATE';
            $this->db->createCommand('DECLARE workspace_empty_trash NO SCROLL CURSOR FOR ' . $sql, $params)->execute();
            $keys = [];
            $count = 0;
            do {
                $rows = $this->db->createCommand('FETCH FORWARD 200 FROM workspace_empty_trash')->queryAll();
                /** @var array<string, mixed> $row */
                foreach ($rows as $row) {
                    $purged = $this->purgeItemInTransaction($orgId, self::hydrateTrashRow($row));
                    ++$count;
                    foreach ($purged['keys'] as $k) {
                        $keys[] = $k;
                    }
                }
            } while (count($rows) === 200);
            $this->db->createCommand('CLOSE workspace_empty_trash')->execute();
            $this->cleanup->queue($keys);
            $this->audit->record(
                action: $shared ? 'workspace.trash.organization_emptied' : 'workspace.trash.emptied',
                actorAccountId: $identity->accountId,
                resourceType: 'workspace.trash',
                resourceId: $orgId,
                metadata: ['organizationId' => $orgId, 'count' => $count],
            );
            return ['count' => $count, 'keys' => array_values(array_unique($keys)), 'personId' => $personId];
        });

        $personId = $result['personId'];
        $purgedS3Keys = $this->cleanup->deleteQueued($result['keys']);

        $this->realtime->publish(
            organizationId: $orgId,
            channel: 'user:' . $personId,
            eventType: 'workspace.trash.updated',
            payload: ['action' => 'emptied', 'purgedCount' => $result['count']],
            actorAccountId: $identity->accountId,
            actorPersonId: $personId,
            targetPersonIds: [$personId],
            aggregateType: 'workspace_trash',
            aggregateId: $orgId,
        );

        return [
            'purgedCount' => $result['count'],
            'purgedStorageKeys' => $purgedS3Keys,
        ];
    }

    public function cleanupExpired(int $limit = 100): int
    {
        $limit = max(1, min(500, $limit));
        $failure = null;
        /** @var array{count: int, keys: list<string>} $result */
        $result = $this->db->transaction(function () use ($limit, &$failure): array {
            $rows = $this->db->createCommand(
                "SELECT id::text, organization_id::text AS \"organizationId\",
                        deleted_by_account_id::text AS \"deletedByAccountId\",
                        deleted_by_person_id::text AS \"deletedByPersonId\",
                        entity_type AS \"entityType\", entity_id::text AS \"entityId\",
                        module_code AS \"moduleCode\", title, subtitle,
                        metadata::text AS \"metadataJson\", payload::text AS \"payloadJson\",
                        restore_status AS \"restoreStatus\"
                 FROM workspace.trash_items
                 WHERE restore_status = 'trashed' AND expires_at <= now()
                   AND (purge_retry_at IS NULL OR purge_retry_at <= now())
                   AND entity_type = ANY(string_to_array(:types, ','))
                 ORDER BY expires_at ASC, id
                 LIMIT :limit
                 FOR UPDATE SKIP LOCKED",
                [':limit' => $limit, ':types' => implode(',', $this->providers->entityTypes())],
            )->queryAll();

            $count = 0;
            $keys = [];
            /** @var array<string, mixed> $row */
            foreach ($rows as $row) {
                try {
                    // The nested transaction is a savepoint, including the cleanup outbox.
                    $removed = $this->db->transaction(function () use ($row): array {
                        $item = self::hydrateTrashRow($row);
                        $purged = $this->purgeItemInTransaction((string) $item['organizationId'], $item);
                        $this->cleanup->queue($purged['keys']);
                        return $purged['keys'];
                    });
                    ++$count;
                    array_push($keys, ...$removed);
                } catch (\Throwable $error) {
                    $failure ??= $error;
                    // From one hour up to a day, so a lasting failure leaves room for the other items.
                    $this->db->createCommand(
                        "UPDATE workspace.trash_items SET purge_failures = purge_failures + 1,
                             purge_retry_at = now() + least(24, power(2, least(purge_failures, 5))) * interval '1 hour'
                         WHERE id = CAST(:id AS uuid)",
                        [':id' => $row['id']],
                    )->execute();
                }
            }
            return ['count' => $count, 'keys' => array_values(array_unique($keys))];
        });

        $this->cleanup->deleteQueued($result['keys']);
        if ($failure !== null) {
            throw $failure;
        }
        return $result['count'];
    }

    /**
     * @param array<string, mixed> $item
     * @return array{entityType: string, entityId: string, keys: list<string>}
     */
    private function purgeItemInTransaction(string $orgId, array $item): array
    {
        $entityType = (string) $item['entityType'];
        $entityId = (string) $item['entityId'];
        $provider = $this->providers->get($entityType);
        $keys = $provider->purge($orgId, $item);

        $this->db->createCommand(
            "UPDATE workspace.trash_items
             SET restore_status = 'purged', purged_at = now()
             WHERE id = CAST(:id AS uuid)",
            [':id' => $item['id']],
        )->execute();

        return ['entityType' => $entityType, 'entityId' => $entityId, 'keys' => $keys];
    }

    /** @return array<string, mixed> */
    private function loadAuthorizedTrashItem(
        AuthenticatedIdentity $identity,
        string $orgId,
        string $personId,
        string $trashId,
        bool $lock,
    ): array {
        $row = $this->db->createCommand(
            'SELECT id::text, organization_id::text AS "organizationId",
                    deleted_by_account_id::text AS "deletedByAccountId",
                    deleted_by_person_id::text AS "deletedByPersonId",
                    entity_type AS "entityType", entity_id::text AS "entityId",
                    module_code AS "moduleCode", title, subtitle,
                    metadata::text AS "metadataJson", payload::text AS "payloadJson",
                    restore_status AS "restoreStatus"
             FROM workspace.trash_items
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
               AND (deleted_by_account_id IS NOT NULL OR payload->>\'trashScope\' = \'organization\')' . ($lock ? ' FOR UPDATE' : ''),
            [':id' => $trashId, ':org' => $orgId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'trash_item_not_found');
        }
        if (!$this->access->isOrgAdmin($identity)
            && strcasecmp((string) $row['deletedByAccountId'], $identity->accountId) !== 0
            && strcasecmp((string) ($row['deletedByPersonId'] ?? ''), $personId) !== 0) {
            throw new HttpError(403, 'access_denied');
        }

        return self::hydrateTrashRow($row);
    }

    /**
     * @param array<string, mixed> $row
     * @return array<string, mixed>
     */
    private static function hydrateTrashRow(array $row): array
    {
        $meta = json_decode((string) ($row['metadataJson'] ?? '{}'), true);
        $payload = json_decode((string) ($row['payloadJson'] ?? '{}'), true);
        $row['metadata'] = is_array($meta) ? $meta : [];
        $row['payload'] = is_array($payload) ? $payload : [];
        unset($row['metadataJson'], $row['payloadJson']);
        return $row;
    }
}
