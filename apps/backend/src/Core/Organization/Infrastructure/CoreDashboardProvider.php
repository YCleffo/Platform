<?php

declare(strict_types=1);

namespace App\Core\Organization\Infrastructure;

use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class CoreDashboardProvider implements DashboardProviderInterface
{
    public function __construct(private ConnectionInterface $db, private WorkspaceMembers $members) {}

    public function code(): string
    {
        return 'core';
    }

    public function moduleCode(): ?string
    {
        return null;
    }

    public function isAvailable(DashboardContext $context): bool
    {
        return true;
    }

    public function provide(DashboardContext $context): array
    {
        $summary = [];
        $widgets = [];
        $quickActions = [
            ['key' => 'workspace.search', 'label' => 'Universal Search', 'route' => '/search', 'module' => 'workspace'],
        ];

        $orgRow = $this->db->createCommand(
            'SELECT id::text, code, name, status FROM core.organizations WHERE id = CAST(:org AS uuid)',
            [':org' => $context->organizationId],
        )->queryOne();

        if ($context->hasPermission('core.organization_memberships.read')) {
            $memberCount = iterator_count($this->members->visible([$context->organizationId]));
            $summary['organizationMembers'] = $memberCount;
            $widgets[] = [
                'id' => 'core.organization',
                'module' => 'core',
                'title' => 'Organization Overview',
                'data' => [
                    'organization' => is_array($orgRow) ? $orgRow : null,
                    'activeMembers' => $memberCount,
                ],
            ];
        } else {
            $widgets[] = [
                'id' => 'core.organization',
                'module' => 'core',
                'title' => 'Organization',
                'data' => ['organization' => is_array($orgRow) ? $orgRow : null],
            ];
        }

        if ($context->hasPermission('core.persons.read')) {
            $quickActions[] = ['key' => 'core.members', 'label' => 'Directory & Members', 'route' => '/admin/persons', 'module' => 'core'];
        }
        if ($context->hasPermission('core.privacy.read')) {
            $quickActions[] = ['key' => 'core.privacy', 'label' => 'Privacy & Compliance', 'route' => '/admin/privacy/registry', 'module' => 'core'];
        } elseif ($context->hasPermission('core.privacy.requests.read')) {
            $quickActions[] = ['key' => 'core.privacy', 'label' => 'Privacy Requests', 'route' => '/admin/privacy', 'module' => 'core'];
        }

        return [
            'summary' => $summary,
            'widgets' => $widgets,
            'quickActions' => $quickActions,
        ];
    }
}
