<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityPayload;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ActivityDashboardProvider implements DashboardProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
    ) {}

    public function code(): string
    {
        return 'activity';
    }

    public function moduleCode(): ?string
    {
        return 'activity';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return $context->isModuleEnabled('activity') && $context->hasPermission('activity.use');
    }

    public function provide(DashboardContext $context): array
    {
        $allowed = $this->access->availability->enabledCodes($context->organizationId, $context->accountId);
        $rows = $this->db->createCommand(
            "SELECT i.id::text, i.plugin_code AS \"pluginCode\", i.author_person_id::text AS \"authorPersonId\",
                    i.title, i.status, i.visibility, i.updated_at::text AS \"updatedAt\",
                    v.config::text AS \"configJson\"
             FROM activity.items i
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id
             WHERE i.organization_id = CAST(:org AS uuid)
               AND i.deleted_at IS NULL
               AND i.status <> 'ARCHIVED'
             ORDER BY i.updated_at DESC, i.id DESC",
            [':org' => $context->organizationId],
        )->query();

        $visibleActivities = [];
        /** @var array<string, mixed> $row */
        foreach ($rows as $row) {
            if (!in_array($row['pluginCode'], $allowed, true)) {
                continue;
            }
            $row['config'] = ActivityPayload::decodeObject((string) ($row['configJson'] ?? '{}'));
            if (!$this->access->policy()->canAccessActivity($context->identity, $context->organizationId, $row)) {
                continue;
            }
            unset($row['configJson'], $row['config']);
            $visibleActivities[] = $row;
            if (count($visibleActivities) >= 5) {
                break;
            }
        }

        /** @var iterable<array<string,mixed>> $assignmentRows */
        $assignmentRows = $this->db->createCommand(
            "SELECT a.id::text, a.activity_id::text AS \"activityId\", a.target_type AS \"targetType\",
                    a.target_id::text AS \"targetId\", a.assigned_by_person_id::text AS \"assignedByPersonId\",
                    a.due_at::text AS \"dueAt\", a.status, i.title AS \"activityTitle\",
                    i.author_person_id::text AS \"authorPersonId\", i.status AS \"activityStatus\",
                    i.visibility, i.plugin_code AS \"pluginCode\", v.config::text AS \"configJson\"
             FROM activity.assignments a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id
             WHERE a.organization_id = CAST(:org AS uuid)
               AND a.status = 'ACTIVE'
               AND a.revoked_at IS NULL
               AND i.deleted_at IS NULL
               AND i.status <> 'ARCHIVED'
             ORDER BY a.due_at ASC NULLS LAST, a.created_at DESC, a.id DESC",
            [':org' => $context->organizationId],
        )->query();

        $visibleAssignments = [];
        foreach ($this->access->viewableAssignments($context->identity, $context->organizationId, $assignmentRows) as $ar) {
            if (!in_array($ar['pluginCode'], $allowed, true)) {
                continue;
            }
            if (!$this->access->policy()->canAccessActivity($context->identity, $context->organizationId, [
                'id' => $ar['activityId'],
                'authorPersonId' => $ar['authorPersonId'],
                'status' => $ar['activityStatus'],
                'visibility' => $ar['visibility'],
                'config' => ActivityPayload::decodeObject((string) ($ar['configJson'] ?? '{}')),
            ])) {
                continue;
            }
            unset($ar['authorPersonId'], $ar['activityStatus'], $ar['visibility'], $ar['pluginCode'], $ar['configJson']);
            $visibleAssignments[] = $ar;
            if (count($visibleAssignments) >= 5) {
                break;
            }
        }

        $quickActions = [];
        if ($context->hasPermission('activity.create') && array_diff($allowed, ['platform-mafia']) !== []) {
            $quickActions[] = ['key' => 'activity.create', 'label' => $context->label('workspace.dashboard.create_activity'), 'route' => '/activities/studio', 'module' => 'activity'];
        } else {
            $quickActions[] = ['key' => 'activity.list', 'label' => $context->label('workspace.section.activity.studio.subtitle'), 'route' => '/activities', 'module' => 'activity'];
        }

        return [
            'summary' => [
                'activeActivities' => count($visibleActivities),
                'activeAssignments' => count($visibleAssignments),
            ],
            'widgets' => [[
                'id' => 'activity.active',
                'module' => 'activity',
                'title' => $context->label('workspace.dashboard.activities'),
                'data' => [
                    'activities' => $visibleActivities,
                    'assignments' => $visibleAssignments,
                ],
            ]],
            'quickActions' => $quickActions,
        ];
    }
}
