<?php

declare(strict_types=1);

use App\Console;

return [
    ...(class_exists(\App\Education\Console\MigrateCommand::class) ? [
        'education:migrate' => \App\Education\Console\MigrateCommand::class,
        'education:cleanup-objects' => \App\Education\Console\CleanupObjectsCommand::class,
        'education:teacher:assign' => \App\Education\Console\AssignTeacherCommand::class,
    ] : []),
    ...(class_exists(\App\DeviceManagement\Console\MigrateCommand::class) ? [
        'device:migrate' => \App\DeviceManagement\Console\MigrateCommand::class,
    ] : []),
    ...(class_exists(\App\Storage\Console\MigrateCommand::class) ? [
        'storage:migrate' => \App\Storage\Console\MigrateCommand::class,
        'storage:cleanup' => \App\Storage\Console\CleanupCommand::class,
        'storage:migrate-objects' => \App\Storage\Console\MigrateObjectsCommand::class,
    ] : []),
    ...(class_exists(\App\Chat\Console\MigrateCommand::class) ? [
        'chat:migrate' => \App\Chat\Console\MigrateCommand::class,
        'chat:deleted-texts' => \App\Chat\Console\DeletedTextsCommand::class,
    ] : []),
    ...(class_exists(\App\Realtime\Console\ServeCommand::class) ? [
        'realtime:migrate' => \App\Realtime\Console\MigrateCommand::class,
        'realtime:serve' => \App\Realtime\Console\ServeCommand::class,
    ] : []),
    ...(class_exists(\App\Notifications\Console\MigrateCommand::class) ? [
        'notifications:migrate' => \App\Notifications\Console\MigrateCommand::class,
    ] : []),
    ...(class_exists(\App\Activity\Console\MigrateCommand::class) ? [
        'activity:migrate' => \App\Activity\Console\MigrateCommand::class,
    ] : []),
    ...(class_exists(\App\Workspace\Console\MigrateCommand::class) ? [
        'workspace:migrate' => \App\Workspace\Console\MigrateCommand::class,
        'workspace:process-operations' => \App\Workspace\Console\ProcessOperationsCommand::class,
    ] : []),
    ...(class_exists(\App\Media\Console\ProcessMediaJobsCommand::class) ? [
        'media:process-jobs' => \App\Media\Console\ProcessMediaJobsCommand::class,
        'media:cleanup' => \App\Media\Console\MediaCleanupCommand::class,
        'media:check' => \App\Media\Console\MediaCheckCommand::class,
    ] : []),
    'scheduler:run' => Console\SchedulerRunCommand::class,
    'ops:status' => Console\OpsStatusCommand::class,
    'ops:health' => Console\OpsHealthCommand::class,
    'auth/cleanup' => Console\AuthCleanupCommand::class,
    'db:check' => Console\DbCheckCommand::class,
    'runtime:installation:init' => Console\RuntimeInstallationInitCommand::class,
    'runtime:deployment:activate' => Console\RuntimeDeploymentActivateCommand::class,
    'runtime:release:apply' => Console\RuntimeReleaseApplyCommand::class,
    'runtime:release:verify' => Console\RuntimeReleaseVerifyCommand::class,
    'runtime:migrations:validate-history' => Console\RuntimeMigrationsValidateHistoryCommand::class,
    'runtime:feature-flags:preflight' => Console\RuntimeFeatureFlagsPreflightCommand::class,
    'runtime:migrations:apply' => Console\RuntimeMigrationsApplyCommand::class,
    'runtime:entitlements:sync' => Console\RuntimeEntitlementsSyncCommand::class,
    'communication:process-email' => Console\ProcessEmailOutboxCommand::class,
    'communication:preview-emails' => Console\EmailPreviewCommand::class,
    'core:bootstrap-superadmin' => Console\BootstrapSuperadminCommand::class,
    'core:rotate-password' => Console\RotateAccountPasswordCommand::class,
    'privacy/retention/evaluate' => Console\RetentionEvaluateCommand::class,
    'privacy/erasure/execute' => Console\ErasureExecuteCommand::class,
    'privacy/erasure/journal' => Console\ErasureJournalCommand::class,
    'privacy/erasure/residuals' => Console\ErasureResidualsCommand::class,
    'privacy/compliance/check' => Console\PrivacyComplianceCheckCommand::class,
    'privacy/cleanup' => Console\PrivacyCleanupCommand::class,
];
