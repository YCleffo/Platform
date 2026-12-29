<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use App\Workspace\Domain\WorkspaceAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DeviceDashboardProvider implements DashboardProviderInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private WorkspaceAccess $access,
    ) {}

    public function code(): string
    {
        return 'device_management';
    }

    public function moduleCode(): ?string
    {
        return 'device_management';
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return $context->isModuleEnabled('device_management')
            && $context->isModuleEnabled('education')
            && $context->hasPermission('education.access')
            && $context->hasPermission('education.devices.manage')
            && $this->access->tableExists('device_management.devices');
    }

    public function provide(DashboardContext $context): array
    {
        $status = PostgresDeviceStore::DEVICE_STATUS;
        $alerts = $this->db->createCommand(
            "SELECT d.id::text, d.name, d.number, {$status} AS status, d.enrollment_state AS \"enrollmentState\",
                    d.last_seen_at::text AS \"lastSeenAt\", count(*) OVER () AS total
             FROM device_management.devices d
             WHERE d.organization_id = CAST(:org AS uuid)
               AND d.owner_account_id = CAST(:account AS uuid)
               AND ({$status}) IN ('ERROR', 'RECOVERY_REQUIRED', 'OFFLINE')
             ORDER BY d.created_at DESC, d.id DESC LIMIT 10",
            [':org' => $context->organizationId, ':account' => $context->accountId],
        )->queryAll();
        $total = (int) ($alerts[0]['total'] ?? 0);
        /** @var array<string, mixed> $alert */
        foreach ($alerts as $key => $alert) {
            unset($alerts[$key]['total']);
            $alerts[$key]['displayTitle'] = (string) $alert['name'] !== '' ? (string) $alert['name']
                : $context->label('device.number', ['number' => (string) $alert['number']]);
            $alerts[$key]['badge'] = $context->label('device.status.' . (string) $alert['status']);
        }

        return [
            'summary' => ['deviceAlerts' => $total],
            'widgets' => [[
                'id' => 'device_management.alerts',
                'module' => 'device_management',
                'title' => $context->label('workspace.dashboard.device_alerts'),
                'data' => [
                    'alertCount' => $total,
                    'items' => $alerts,
                ],
            ]],
            'quickActions' => [[
                'key' => 'device_management.devices',
                'label' => $context->label('workspace.section.device_management.devices.title'),
                'route' => '/devices',
                'module' => 'device_management',
            ]],
        ];
    }
}
