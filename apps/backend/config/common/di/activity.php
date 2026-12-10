<?php

declare(strict_types=1);

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityAnalyticsService;
use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityAttemptService;
use App\Activity\Application\ActivityAuthoringService;
use App\Activity\Application\ActivityDomainPolicyInterface;
use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityGradingService;
use App\Activity\Application\ActivityPluginCatalogService;
use App\Activity\Application\ActivityPluginRegistry;
use App\Activity\Application\ActivityQuestionBankService;
use App\Activity\Application\ActivityResultListenerInterface;
use App\Activity\Infrastructure\DefaultActivityDomainPolicy;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Settings\Application\SettingsService;
use App\Education\Infrastructure\EducationActivityDomainPolicy;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use Yiisoft\Db\Connection\ConnectionInterface;

return [
    ActivityDomainPolicyInterface::class => static function (
        ConnectionInterface $db,
        PermissionService $permissions,
    ): ActivityDomainPolicyInterface {
        if (getenv('EDUCATION_ENABLED') === '1' && class_exists(EducationActivityDomainPolicy::class)) {
            return new EducationActivityDomainPolicy($db, $permissions);
        }
        return new DefaultActivityDomainPolicy($db, $permissions);
    },
    ActivityAccess::class => static function (
        ConnectionInterface $db,
        OrganizationRepository $organizations,
        PermissionService $permissions,
        ActivityDomainPolicyInterface $domainPolicy,
    ): ActivityAccess {
        return new ActivityAccess($db, $organizations, $permissions, $domainPolicy);
    },
    ActivityAuthoringService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
        ActivityPluginRegistry $plugins,
        RealtimeService $realtime,
        NotificationsService $notifications,
    ): ActivityAuthoringService {
        return new ActivityAuthoringService($db, $access, $plugins, $realtime, $notifications);
    },
    ActivityAttemptRows::class => static function (
        ConnectionInterface $db,
        ActivityPluginRegistry $plugins,
        SettingsService $settings,
        ?ActivityResultListenerInterface $resultListener = null,
    ): ActivityAttemptRows {
        return new ActivityAttemptRows($db, $plugins, $resultListener, $settings);
    },
    ActivityAttemptService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
        ActivityPluginRegistry $plugins,
        RealtimeService $realtime,
        NotificationsService $notifications,
        ActivityAttemptRows $rows,
    ): ActivityAttemptService {
        return new ActivityAttemptService($db, $access, $plugins, $realtime, $notifications, $rows);
    },
    ActivityGradingService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
        ActivityPluginRegistry $plugins,
        RealtimeService $realtime,
        NotificationsService $notifications,
        ActivityAttemptRows $rows,
        ActivityAttemptService $attempts,
        SettingsService $settings,
    ): ActivityGradingService {
        return new ActivityGradingService($db, $access, $plugins, $realtime, $notifications, $rows, $attempts, $settings);
    },
    ActivityQuestionBankService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
    ): ActivityQuestionBankService {
        return new ActivityQuestionBankService($db, $access);
    },
    ActivityAnalyticsService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
    ): ActivityAnalyticsService {
        return new ActivityAnalyticsService($db, $access);
    },
    ActivityPluginCatalogService::class => static function (
        ConnectionInterface $db,
        ActivityAccess $access,
        ActivityPluginRegistry $plugins,
        ActivityAuthoringService $authoring,
    ): ActivityPluginCatalogService {
        return new ActivityPluginCatalogService($db, $access, $plugins, $authoring);
    },
    ActivityEngineService::class => static function (
        ActivityAuthoringService $authoring,
        ActivityAttemptService $attempts,
        ActivityGradingService $grading,
        ActivityQuestionBankService $questionBank,
        ActivityAnalyticsService $analytics,
        ActivityPluginCatalogService $pluginCatalog,
    ): ActivityEngineService {
        return new ActivityEngineService($authoring, $attempts, $grading, $questionBank, $analytics, $pluginCatalog);
    },
];
