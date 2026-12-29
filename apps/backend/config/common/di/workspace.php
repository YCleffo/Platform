<?php

declare(strict_types=1);

use App\Activity\Application\ActivityPluginAvailability;
use App\Activity\Infrastructure\ActivityDashboardProvider;
use App\Activity\Infrastructure\ActivityItemTrashProvider;
use App\Activity\Infrastructure\ActivitySearchProvider;
use App\Chat\Infrastructure\ChatDashboardProvider;
use App\Chat\Infrastructure\ChatSearchProvider;
use App\Core\Internationalization\Application\TranslationService;
use App\Core\Organization\Infrastructure\CoreDashboardProvider;
use App\Core\Organization\Infrastructure\CoreDirectorySearchProvider;
use App\DeviceManagement\Infrastructure\DeviceDashboardProvider;
use App\DeviceManagement\Infrastructure\DeviceSearchProvider;
use App\Education\Infrastructure\EducationDashboardProvider;
use App\Education\Infrastructure\EducationHomeworkTrashProvider;
use App\Education\Infrastructure\EducationSearchProvider;
use App\Education\Infrastructure\WorkspaceEducationRoles;
use App\Media\Application\MediaProcessingQueue;
use App\Media\Application\MediaService;
use App\Media\Application\MediaUploadObserver;
use App\Media\Infrastructure\MediaAssetTrashProvider;
use App\Media\Infrastructure\MediaAssetPurger;
use App\Realtime\Application\RealtimeService;
use App\Storage\Application\StorageCleanup;
use App\Storage\Application\WorkspaceDocuments;
use App\Storage\Application\WorkspaceStorageTrash;
use App\Storage\Infrastructure\StorageFileTrashProvider;
use App\Workspace\Application\DashboardProviderRegistry;
use App\Workspace\Application\SearchProviderRegistry;
use App\Workspace\Application\TrashProviderRegistry;
use App\Workspace\Application\WorkspaceAudit;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceItemLabels;
use App\Workspace\Application\WorkspaceOperationLog;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspacePreferencesService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use App\Workspace\Domain\WorkspaceAccess;
use App\Workspace\Infrastructure\Dashboard\NotificationsDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\StorageMediaDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\WorkspaceOperationsDashboardProvider;
use App\Workspace\Infrastructure\Search\DocumentsSearchProvider;
use App\Workspace\Infrastructure\Search\SectionSearchProvider;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Definitions\Reference;

$educationEnabled = getenv('EDUCATION_ENABLED') === '1' && class_exists(WorkspaceEducationRoles::class);
$devicesEnabled = $educationEnabled && class_exists(DeviceDashboardProvider::class);
$documents = $educationEnabled && class_exists(WorkspaceDocuments::class) ? Reference::to(WorkspaceDocuments::class) : null;

return [
    StorageMediaDashboardProvider::class => ['__construct()' => ['documents' => $documents]],
    DocumentsSearchProvider::class => ['__construct()' => ['documents' => $documents]],
    WorkspaceAccess::class => ['__construct()' => [
        'education' => $educationEnabled ? Reference::to(WorkspaceEducationRoles::class) : null,
    ]],
    DashboardProviderRegistry::class => ['__construct()' => ['providers' => [
        Reference::to(CoreDashboardProvider::class),
        Reference::to(NotificationsDashboardProvider::class),
        Reference::to(WorkspaceOperationsDashboardProvider::class),
        Reference::to(StorageMediaDashboardProvider::class),
        Reference::to(ActivityDashboardProvider::class),
        Reference::to(ChatDashboardProvider::class),
        ...($educationEnabled ? [Reference::to(EducationDashboardProvider::class)] : []),
        ...($devicesEnabled ? [Reference::to(DeviceDashboardProvider::class)] : []),
    ]]],
    SearchProviderRegistry::class => ['__construct()' => ['providers' => [
        Reference::to(CoreDirectorySearchProvider::class),
        ...($educationEnabled ? [Reference::to(EducationSearchProvider::class)] : []),
        Reference::to(ActivitySearchProvider::class),
        Reference::to(DocumentsSearchProvider::class),
        Reference::to(ChatSearchProvider::class),
        ...($devicesEnabled ? [Reference::to(DeviceSearchProvider::class)] : []),
        Reference::to(SectionSearchProvider::class),
    ]]],
    TrashProviderRegistry::class => static function (
        ConnectionInterface $db,
        WorkspaceAccess $access,
        RealtimeService $realtime,
        ActivityPluginAvailability $activityPlugins,
        MediaAssetPurger $mediaPurger,
        MediaProcessingQueue $processing,
        \App\Storage\Infrastructure\StorageCapacity $capacity,
    ) use ($educationEnabled): TrashProviderRegistry {
        return new TrashProviderRegistry([
            new StorageFileTrashProvider($db, $access, $realtime, $capacity),
            new MediaAssetTrashProvider($db, $access, $mediaPurger, $capacity, $processing),
            new ActivityItemTrashProvider($db, $access, $activityPlugins),
            ...($educationEnabled ? [new EducationHomeworkTrashProvider($db, $access, $capacity)] : []),
        ]);
    },
    WorkspaceStorageTrash::class => Reference::to(WorkspaceTrashService::class),
    WorkspaceTrashService::class => static function (
        ConnectionInterface $db,
        WorkspaceAccess $access,
        TrashProviderRegistry $providers,
        WorkspaceAudit $audit,
        RealtimeService $realtime,
        MediaService $media,
        StorageCleanup $cleanup,
        TranslationService $translations,
        WorkspaceItemLabels $labels,
    ): WorkspaceTrashService {
        return new WorkspaceTrashService(
            $db,
            $access,
            $providers,
            $audit,
            $realtime,
            $cleanup,
            $translations,
            $labels,
            $media,
        );
    },
    WorkspaceDashboardService::class => WorkspaceDashboardService::class,
    WorkspaceSearchService::class => WorkspaceSearchService::class,
    MediaUploadObserver::class => Reference::to(WorkspaceOperationLog::class),
    WorkspaceOperationService::class => WorkspaceOperationService::class,
    WorkspacePreferencesService::class => WorkspacePreferencesService::class,
];
