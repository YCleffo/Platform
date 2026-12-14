<?php

declare(strict_types=1);

use App\Activity\Application\ActivityDomainPolicyInterface;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationService;
use App\Media\Application\MediaAccessAuthorizer;
use App\Media\Application\MediaService;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Storage\Application\StorageFileAdapter;
use App\Storage\Application\WorkspaceStorageTrash;
use App\Storage\Infrastructure\S3Config;
use App\Storage\Infrastructure\S3Objects;
use App\Storage\Infrastructure\StorageFileTrashProvider;
use App\Workspace\Application\DashboardProviderRegistry;
use App\Workspace\Application\DashboardContext;
use App\Workspace\Application\SearchProviderRegistry;
use App\Workspace\Application\TrashProviderRegistry;
use App\Workspace\Application\WorkspaceAudit;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspacePreferencesService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use App\Workspace\Domain\WorkspaceAccess;
use App\Workspace\Infrastructure\ActivityItemTrashProvider;
use App\Workspace\Infrastructure\Dashboard\ActivityDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\ChatDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\CoreDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\DeviceDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\EducationDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\NotificationsDashboardProvider;
use App\Notifications\Application\NotificationsAvailability;
use App\Workspace\Infrastructure\Dashboard\StorageMediaDashboardProvider;
use App\Workspace\Infrastructure\Dashboard\WorkspaceOperationsDashboardProvider;
use App\Workspace\Infrastructure\EducationHomeworkTrashProvider;
use App\Workspace\Infrastructure\MediaAssetTrashProvider;
use App\Workspace\Infrastructure\Search\ActivitySearchProvider;
use App\Workspace\Infrastructure\Search\ChatSearchProvider;
use App\Workspace\Infrastructure\Search\CoreDirectorySearchProvider;
use App\Workspace\Infrastructure\Search\DeviceSearchProvider;
use App\Workspace\Infrastructure\Search\DocumentsSearchProvider;
use App\Workspace\Infrastructure\Search\EducationSearchProvider;
use App\Workspace\Infrastructure\Search\SectionSearchProvider;
use Psr\Container\ContainerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Definitions\Reference;

return [
    DashboardProviderRegistry::class => static function (
        ConnectionInterface $db,
        WorkspaceAccess $access,
        ActivityDomainPolicyInterface $activityPolicy,
        NotificationsService $notifications,
        ContainerInterface $container,
    ): DashboardProviderRegistry {
        $studentHome = null;
        if (getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationService::class)) {
            $studentHome = static function (DashboardContext $context) use ($container): array {
                $scope = $container->get(EducationAccess::class)->studentScope(
                    $context->identity,
                    $context->organizationId,
                    'education.student.use',
                );
                return $container->get(EducationService::class)->read('student_dashboard', $scope, []) ?? [];
            };
        }
        return new DashboardProviderRegistry([
            new CoreDashboardProvider($db),
            new NotificationsDashboardProvider($notifications, $container->get(NotificationsAvailability::class)),
            new WorkspaceOperationsDashboardProvider($db),
            new StorageMediaDashboardProvider($db),
            new ActivityDashboardProvider($db, $activityPolicy),
            new ChatDashboardProvider($db),
            new EducationDashboardProvider($db, $access, $studentHome),
            new DeviceDashboardProvider($db, $access),
        ]);
    },
    SearchProviderRegistry::class => static function (
        ConnectionInterface $db,
        WorkspaceAccess $access,
        ActivityDomainPolicyInterface $activityPolicy,
        ?MediaAccessAuthorizer $mediaAuthorizer = null,
    ): SearchProviderRegistry {
        return new SearchProviderRegistry([
            new CoreDirectorySearchProvider($db, $access),
            new EducationSearchProvider($db, $access),
            new ActivitySearchProvider($db, $activityPolicy),
            new DocumentsSearchProvider($db, $mediaAuthorizer),
            new ChatSearchProvider($db),
            new DeviceSearchProvider($db, $access),
            new SectionSearchProvider(),
        ]);
    },
    TrashProviderRegistry::class => static function (
        ConnectionInterface $db,
        WorkspaceAccess $access,
        RealtimeService $realtime,
    ): TrashProviderRegistry {
        return new TrashProviderRegistry([
            new StorageFileTrashProvider($db, $access, $realtime),
            new MediaAssetTrashProvider($db, $access),
            new ActivityItemTrashProvider($db, $access),
            new EducationHomeworkTrashProvider($db, $access),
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
        ?StorageFileAdapter $storage = null,
        ?S3Objects $s3Objects = null,
        ?S3Config $s3Config = null,
    ): WorkspaceTrashService {
        return new WorkspaceTrashService(
            $db,
            $access,
            $providers,
            $audit,
            $realtime,
            $storage,
            $s3Objects,
            $s3Config,
            $media,
        );
    },
    WorkspaceDashboardService::class => WorkspaceDashboardService::class,
    WorkspaceSearchService::class => WorkspaceSearchService::class,
    WorkspaceOperationService::class => WorkspaceOperationService::class,
    WorkspacePreferencesService::class => WorkspacePreferencesService::class,
];
