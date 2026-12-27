<?php

declare(strict_types=1);

namespace App\Workspace\Infrastructure\Search;

use App\Media\Application\WorkspaceMediaFiles;
use App\Storage\Application\WorkspaceDocuments;
use App\Workspace\Application\SearchProviderInterface;
use App\Workspace\Application\SearchQuery;

final readonly class DocumentsSearchProvider implements SearchProviderInterface
{
    public function __construct(
        private WorkspaceMediaFiles $media,
        private ?WorkspaceDocuments $documents,
    ) {}

    public function categories(): array
    {
        return ['documents'];
    }

    public function moduleCode(): ?string
    {
        return null;
    }

    public function isAvailable(SearchQuery $query): bool
    {
        if ($query->category !== null && $query->category !== 'documents') {
            return false;
        }
        return true;
    }

    public function search(SearchQuery $query): array
    {
        $items = [];
        $total = 0;
        if ($this->documents !== null && $query->isModuleEnabled('storage')
            && $query->isModuleEnabled('education') && $query->hasPermission('education.student.use')) {
            $files = $this->documents->search($query);
            $items = $files['items'];
            $total = $files['total'];
        }
        if ($query->entityType !== 'storage.file' && $query->isModuleEnabled('media')) {
            $assets = $this->media->search($query);
            $items = [...$items, ...$assets['items']];
            $total += $assets['total'];
        }
        return ['items' => $items, 'totalsByCategory' => ['documents' => $total]];
    }
}
