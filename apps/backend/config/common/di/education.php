<?php

declare(strict_types=1);

use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityPluginRegistry;
use App\Activity\Application\ActivityResultListenerInterface;
use App\Education\Application\EducationStore;
use App\Education\Application\CurriculumStore;
use App\Education\Infrastructure\PostgresCurriculumStore;
use App\Education\Application\EducationService;
use App\Education\Application\EducationLessonService;
use App\Education\Application\EducationRosterService;
use App\Education\Application\EducationStudentService;
use App\Education\Application\EducationActivityService;
use App\Education\Application\EducationFileService;
use App\Education\Application\StudentFamily;
use App\Education\Application\HomeworkService;
use App\Education\Application\HomeworkStore;
use App\Education\Application\HomeworkExtensions;
use App\Education\Application\AchievementService;
use App\Education\Application\ActivityResultView;
use App\Education\Infrastructure\PostgresHomeworkStore;
use App\Education\Infrastructure\PostgresHomeworkExtensions;
use App\Education\Application\FileStore;
use App\Education\Application\Mutation;
use App\Education\Infrastructure\PostgresEducationStore;
use App\Education\Infrastructure\PostgresMutation;
use App\Education\Infrastructure\S3FileStore;
use App\Notifications\Application\NotificationsService;

if (!class_exists(PostgresEducationStore::class)) {
    return [];
}
return [
    \App\Education\Infrastructure\WorkspaceErasureHandler::class => [
        '__construct()' => [
            'devices' => class_exists(\App\DeviceManagement\Application\DeviceSessionPrivacy::class)
                ? \Yiisoft\Definitions\Reference::to(\App\DeviceManagement\Application\DeviceSessionPrivacy::class) : null,
        ],
    ],
    \App\Education\Application\EducationAccess::class => ['__construct()' => [
        'familyDb' => \Yiisoft\Definitions\Reference::to(\Yiisoft\Db\Connection\ConnectionInterface::class),
    ]],
    EducationStore::class => ['class' => PostgresEducationStore::class],
    \App\Education\Application\StudentStorageAccess::class => ['class' => \App\Education\Infrastructure\PostgresStudentStorageAccess::class],
    CurriculumStore::class => ['class' => PostgresCurriculumStore::class],
    HomeworkStore::class => ['class' => PostgresHomeworkStore::class],
    HomeworkExtensions::class => ['class' => PostgresHomeworkExtensions::class],
    ...(getenv('EDUCATION_ENABLED') === '1' ? [
        ActivityResultListenerInterface::class => ['class' => \App\Education\Infrastructure\EducationActivityJournalAdapter::class],
    ] : []),
    EducationLessonService::class => ['__construct()' => [
        'curriculum' => \Yiisoft\Definitions\Reference::to(CurriculumStore::class),
        'homework' => \Yiisoft\Definitions\Reference::to(HomeworkService::class),
    ]],
    EducationStudentService::class => ['__construct()' => [
        'homework' => \Yiisoft\Definitions\Reference::to(HomeworkService::class),
        'families' => \Yiisoft\Definitions\Reference::to(StudentFamily::class),
        'achievements' => \Yiisoft\Definitions\Reference::to(AchievementService::class),
    ]],
    EducationActivityService::class => ['__construct()' => [
        'activityEngine' => \Yiisoft\Definitions\Reference::to(ActivityEngineService::class),
        'achievements' => \Yiisoft\Definitions\Reference::to(AchievementService::class),
        'activityView' => \Yiisoft\Definitions\Reference::to(ActivityResultView::class),
        'pluginRegistry' => \Yiisoft\Definitions\Reference::to(ActivityPluginRegistry::class),
    ]],
    EducationRosterService::class => ['__construct()' => [
        'notificationEngine' => \Yiisoft\Definitions\Reference::to(NotificationsService::class),
    ]],
    EducationFileService::class => [],
    EducationService::class => ['__construct()' => [
        'curriculum' => \Yiisoft\Definitions\Reference::to(CurriculumStore::class),
        'homework' => \Yiisoft\Definitions\Reference::to(HomeworkService::class),
        'families' => \Yiisoft\Definitions\Reference::to(StudentFamily::class),
        'activityEngine' => \Yiisoft\Definitions\Reference::to(ActivityEngineService::class),
        'pluginRegistry' => \Yiisoft\Definitions\Reference::to(ActivityPluginRegistry::class),
        'achievements' => \Yiisoft\Definitions\Reference::to(AchievementService::class),
        'notificationEngine' => \Yiisoft\Definitions\Reference::to(NotificationsService::class),
        'activityView' => \Yiisoft\Definitions\Reference::to(ActivityResultView::class),
        'lessonService' => \Yiisoft\Definitions\Reference::to(EducationLessonService::class),
        'rosterService' => \Yiisoft\Definitions\Reference::to(EducationRosterService::class),
        'studentService' => \Yiisoft\Definitions\Reference::to(EducationStudentService::class),
        'activityService' => \Yiisoft\Definitions\Reference::to(EducationActivityService::class),
        'fileService' => \Yiisoft\Definitions\Reference::to(EducationFileService::class),
    ]],
    FileStore::class => ['class' => S3FileStore::class],
    Mutation::class => ['class' => PostgresMutation::class],
];
