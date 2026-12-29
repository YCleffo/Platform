<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Dashboard;

use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use App\Workspace\Application\WorkspaceOperationLog;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class WorkspaceOperationsDashboardProvider implements DashboardProviderInterface
{
    public function __construct(private ConnectionInterface $db) {}

    public function code(): string
    {
        return 'workspace';
    }

    public function moduleCode(): ?string
    {
        return 'workspace';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return $context->hasPermission('workspace.use');
    }

    public function provide(DashboardContext $context): array
    {
        $trashWhere = "organization_id = CAST(:org AS uuid) AND restore_status = 'trashed' AND (deleted_by_account_id IS NOT NULL OR payload->>'trashScope' = 'organization')";
        $trashParams = [':org' => $context->organizationId];
        if (!$context->isOrgAdmin) {
            $trashWhere .= ' AND (deleted_by_account_id = CAST(:account AS uuid) OR deleted_by_person_id = CAST(:person AS uuid))';
            $trashParams[':account'] = $context->accountId;
            $trashParams[':person'] = $context->personId;
        }
        $trashCount = (int) ($this->db->createCommand("SELECT count(*) FROM workspace.trash_items WHERE {$trashWhere}", $trashParams)->queryScalar() ?: 0);

        $operations = $this->db->createCommand(
            'SELECT id::text, action_key AS "actionKey", entity_type AS "entityType",
                    entity_id::text AS "entityId", mode, status, revision,
                    undo_deadline::text AS "undoDeadline", execute_at::text AS "executeAt",
                    created_at::text AS "createdAt", updated_at::text AS "updatedAt",
                    count(*) FILTER (WHERE ' . WorkspaceOperationLog::ACTIVE_CONDITION . ') OVER () AS "activeCount"
             FROM workspace.operations
             WHERE organization_id = CAST(:org AS uuid)
               AND account_id = CAST(:account AS uuid)
               AND person_id = CAST(:person AS uuid)
             ORDER BY created_at DESC, id DESC
             LIMIT 10',
            [':org' => $context->organizationId, ':account' => $context->accountId, ':person' => $context->personId],
        )->queryAll();

        $activeOpsCount = (int) ($operations[0]['activeCount'] ?? 0);
        $recentActivity = [];
        /** @var array<string, mixed> $op */
        foreach ($operations as $index => $op) {
            unset($operations[$index]['activeCount']);
            $recentActivity[] = [
                'type' => 'operation',
                'id' => (string) $op['id'],
                'title' => (string) $op['actionKey'],
                'status' => (string) $op['status'],
                'module' => 'workspace',
                'occurredAt' => (string) $op['updatedAt'],
                'route' => '/workspace?panel=operations',
            ];
        }

        return [
            'summary' => [
                'trashCount' => $trashCount,
                'activeOperations' => $activeOpsCount,
            ],
            'widgets' => [
                [
                    'id' => 'workspace.operations',
                    'module' => 'workspace',
                    'title' => $context->label('workspace.section.workspace.operations.title'),
                    'data' => [
                        'activeCount' => $activeOpsCount,
                        'items' => $operations,
                    ],
                ],
                [
                    'id' => 'workspace.trash',
                    'module' => 'workspace',
                    'title' => $context->label('workspace.section.workspace.trash.title'),
                    'data' => ['count' => $trashCount],
                ],
            ],
            'quickActions' => [[
                'key' => 'workspace.trash',
                'label' => $context->label('workspace.section.workspace.trash.title'),
                'route' => '/trash',
                'module' => 'workspace',
            ]],
            'recentActivity' => $recentActivity,
        ];
    }
}
