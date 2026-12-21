<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Dashboard;

use App\Media\Application\MediaScope;
use App\Media\Application\WorkspaceMediaFiles;
use App\Storage\Application\WorkspaceDocuments;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\DashboardProviderInterface;

final readonly class StorageMediaDashboardProvider implements DashboardProviderInterface
{
    public function __construct(
        private WorkspaceMediaFiles $media,
        private ?WorkspaceDocuments $documents,
    ) {}

    public function code(): string
    {
        return 'storage_media';
    }

    public function moduleCode(): ?string
    {
        return null;
    }

    public function isAvailable(DashboardContext $context): bool
    {
        // Personal Drive is part of every human workspace.
        return $context->identity->personId !== null;
    }

    public function provide(DashboardContext $context): array
    {
        $documents = $this->documents !== null && $context->isModuleEnabled('storage')
            && $context->isModuleEnabled('education') && $context->hasPermission('education.student.use')
            ? $this->documents->recent($context->identity, $context->organizationId)
            : ['items' => [], 'total' => 0];
        $assets = $this->media->recent(new MediaScope($context->organizationId, $context->identity));
        $recentFiles = $documents['items'];
        $recentMedia = $assets['items'];

        $recentActivity = [];
        /** @var array<string, mixed> $f */
        foreach ($recentFiles as $f) {
            $recentActivity[] = [
                'type' => 'storage.file',
                'id' => (string) $f['id'],
                'title' => basename(str_replace('\\', '/', (string) $f['path'])),
                'module' => 'storage',
                'occurredAt' => (string) ($f['updatedAt'] ?? ''),
                'route' => '/student/documents?fileId=' . (string) $f['id'],
            ];
        }
        /** @var array<string, mixed> $m */
        foreach ($recentMedia as $m) {
            $recentActivity[] = [
                'type' => 'media.asset',
                'id' => (string) $m['id'],
                'title' => (string) $m['originalName'],
                'module' => 'media',
                'occurredAt' => (string) ($m['updatedAt'] ?? ''),
                'route' => '/drive?assetId=' . (string) $m['id'],
            ];
        }

        return [
            'summary' => [
                'storageFilesCount' => $documents['total'],
                'mediaAssetsCount' => $assets['total'],
            ],
            'widgets' => [[
                'id' => 'storage.recent_files',
                'module' => 'storage',
                'title' => 'Recent Files & Media',
                'data' => [
                    'files' => $recentFiles,
                    'media' => $recentMedia,
                ],
            ]],
            'recentActivity' => $recentActivity,
        ];
    }
}
