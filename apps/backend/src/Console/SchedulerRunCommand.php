<?php

declare(strict_types=1);

namespace App\Console;

use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\Mafia\MafiaService;
use App\Chat\Application\Calls\CallService;
use App\Core\Auth\Application\AuthCleanupPolicy;
use App\Core\Auth\Application\AuthCleanupRepository;
use App\Core\Privacy\Application\PendingErasureProcessor;
use App\Core\Privacy\Application\DestructionEvidencePolicy;
use App\Core\Privacy\Application\PrivacyCleanupPolicy;
use App\Core\Privacy\Application\PrivacyCleanupService;
use App\Core\Privacy\Application\RetentionBatchEvaluator;
use App\Media\Application\MediaCleanupService;
use App\Notifications\Application\BillingNotificationSynchronizer;
use App\Notifications\Application\NotificationMaintenanceService;
use App\Notifications\Application\WebPushDelivery;
use App\PlatformRuntime\RuntimeEntitlementSynchronizer;
use App\PlatformRuntime\Scheduler\JobSkipped;
use App\PlatformRuntime\Scheduler\ScheduledJob;
use App\PlatformRuntime\Scheduler\SchedulerConfig as Config;
use App\PlatformRuntime\Scheduler\SchedulerLoop;
use App\PlatformRuntime\Scheduler\BackgroundJobStatusRecorder;
use App\Storage\Console\OrphanInventoryJob;
use App\Storage\Infrastructure\BinaryCleanup;
use App\Workspace\Application\WorkspaceOperationService;
use App\Workspace\Application\WorkspaceTrashService;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

#[AsCommand(name: 'scheduler:run', description: 'Run bounded Core background jobs continuously')]
final class SchedulerRunCommand extends Command
{
    use GracefulShutdown;

    public function __construct(
        private readonly ConnectionInterface $db,
        private readonly AuthCleanupRepository $auth,
        private readonly AuthCleanupPolicy $authPolicy,
        private readonly RetentionBatchEvaluator $retention,
        private readonly PendingErasureProcessor $erasure,
        private readonly PrivacyCleanupService $cleanup,
        private readonly PrivacyCleanupPolicy $cleanupPolicy,
        private readonly DestructionEvidencePolicy $evidencePolicy,
        private readonly RuntimeEntitlementSynchronizer $entitlements,
        private readonly BackgroundJobStatusRecorder $status,
        private readonly WebPushDelivery $webPush,
        private readonly BinaryCleanup $storageCleanup,
        private readonly ?WorkspaceOperationService $workspaceOperations = null,
        private readonly ?WorkspaceTrashService $workspaceTrash = null,
        private readonly ?MediaCleanupService $mediaCleanup = null,
        private readonly ?NotificationMaintenanceService $notificationsMaintenance = null,
        private readonly ?BillingNotificationSynchronizer $billingNotifications = null,
        private readonly ?MafiaService $mafia = null,
        private readonly ?CallService $calls = null,
        private readonly ?ActivityAttemptRows $attempts = null,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $enabled = Config::enabled('CORE_SCHEDULER_ENABLED', true);
            $authLimit = Config::integer('CORE_AUTH_CLEANUP_BATCH_LIMIT', 500, 1, 1000);
            $retentionLimit = Config::integer('CORE_PRIVACY_RETENTION_BATCH_LIMIT', 100);
            $erasureCases = Config::integer('CORE_PRIVACY_ERASURE_BATCH_LIMIT', 10, 1, 100);
            $erasureItems = Config::integer('CORE_PRIVACY_ERASURE_ITEM_LIMIT', 25, 1, 100);
            $cleanupLimit = Config::integer('CORE_PRIVACY_CLEANUP_BATCH_LIMIT', 100);
            $erasureEnabled = Config::enabled('CORE_PRIVACY_ERASURE_ENABLED', false);
            $cleanupEnabled = Config::enabled('CORE_PRIVACY_CLEANUP_ENABLED', false);
            $actorId = getenv('PRIVACY_AUTOMATION_ACCOUNT_ID') ?: '';
            if ($enabled && $erasureEnabled && $actorId !== '') {
                $this->erasure->assertActor($actorId);
            }
            $categories = PrivacyCleanupService::categories();
            $categoryIndex = 0;
            $jobs = [
                new ScheduledJob(
                    'chat_calls',
                    5,
                    $enabled && $this->calls !== null && $this->calls->enabled(),
                    30,
                    fn(int $limit): int => $this->calls?->processDue($limit) ?? 0,
                ),
                new ScheduledJob(
                    'activity_mafia_advance',
                    1,
                    $enabled && $this->mafia !== null,
                    50,
                    fn(int $limit): int => $this->mafia?->processDue($limit) ?? 0,
                ),
                new ScheduledJob(
                    'activity_attempts_expire',
                    30,
                    $enabled && $this->attempts !== null,
                    50,
                    fn(int $limit): int => $this->attempts?->processDue($limit) ?? 0,
                ),
                new ScheduledJob(
                    'notifications_web_push',
                    10,
                    $enabled && WebPushDelivery::available(),
                    10,
                    $this->webPush->process(...),
                ),
                new ScheduledJob(
                    'notifications_cleanup',
                    Config::integer('CORE_NOTIFICATIONS_CLEANUP_INTERVAL_SECONDS', 86400, 300, 604800),
                    $enabled && $this->notificationsMaintenance !== null,
                    Config::integer('CORE_NOTIFICATIONS_CLEANUP_BATCH_LIMIT', 5000, 1, 20000),
                    function (int $limit): int {
                        $stats = $this->notificationsMaintenance?->cleanup($limit) ?? ['deliveries' => 0, 'subscriptions' => 0];
                        return $stats['deliveries'] + $stats['subscriptions'];
                    },
                ),
                new ScheduledJob(
                    'auth_cleanup',
                    Config::integer('CORE_AUTH_CLEANUP_INTERVAL_SECONDS', 3600, 1, 86400),
                    $enabled && Config::enabled('CORE_AUTH_CLEANUP_ENABLED', true),
                    $authLimit,
                    function (int $limit): int {
                        $policy = new AuthCleanupPolicy(
                            $this->authPolicy->challengeRetentionDays,
                            $this->authPolicy->recoveryCodeRetentionDays,
                            min($limit, $this->authPolicy->batchSize),
                            $this->authPolicy->serviceCredentialRetentionDays,
                        );
                        return $this->auth->cleanup($policy)->total();
                    },
                ),
                new ScheduledJob(
                    'privacy_retention_evaluate',
                    Config::integer('CORE_PRIVACY_RETENTION_INTERVAL_SECONDS', 3600, 1, 86400),
                    $enabled && Config::enabled('CORE_PRIVACY_RETENTION_ENABLED', true),
                    $retentionLimit,
                    fn(int $limit): int => $this->retention->evaluate($limit)['candidates'],
                ),
                new ScheduledJob(
                    'privacy_erasure_execute',
                    Config::integer('CORE_PRIVACY_ERASURE_INTERVAL_SECONDS', 300, 1, 86400),
                    $enabled && $erasureEnabled,
                    $erasureCases,
                    function (int $limit) use ($actorId, $erasureItems): int {
                        if ($actorId === '') {
                            throw new JobSkipped('automation_actor_missing');
                        }
                        if (!$this->erasure->policyReady()) {
                            throw new JobSkipped('privacy_policy_missing');
                        }
                        return $this->erasure->process($actorId, $limit, $erasureItems);
                    },
                ),
                new ScheduledJob(
                    'privacy_cleanup',
                    Config::integer('CORE_PRIVACY_CLEANUP_INTERVAL_SECONDS', 3600, 1, 86400),
                    $enabled && $cleanupEnabled,
                    $cleanupLimit,
                    function (int $limit) use ($categories, &$categoryIndex): int {
                        for ($i = 0; $i < count($categories); ++$i) {
                            $category = $categories[$categoryIndex++ % count($categories)];
                            if ($category === 'destruction_evidence' && !$this->evidencePolicy->available()) {
                                continue;
                            }
                            if ($category !== 'destruction_evidence' && $this->cleanupPolicy->days($category) === null) {
                                continue;
                            }
                            return $this->cleanup->execute($category, $limit, false)['deleted'];
                        }
                        throw new JobSkipped('privacy_policy_missing');
                    },
                ),
                new ScheduledJob(
                    'runtime_entitlement_sync',
                    Config::integer('CORE_ENTITLEMENT_SYNC_INTERVAL_SECONDS', 300, 1, 86400),
                    $enabled && Config::enabled('CORE_ENTITLEMENT_SYNC_ENABLED', true),
                    1,
                    function (int $limit): int {
                        if (!$this->entitlements->configured()) {
                            throw new JobSkipped('entitlement_sync_unconfigured');
                        }
                        $this->entitlements->sync();
                        return 1;
                    },
                ),
                new ScheduledJob(
                    'billing_notifications_sync',
                    Config::integer('CORE_BILLING_NOTIFICATIONS_INTERVAL_SECONDS', 300, 10, 86400),
                    $enabled && $this->billingNotifications !== null
                        && Config::enabled('CORE_BILLING_NOTIFICATIONS_ENABLED', true),
                    100,
                    function (int $limit): int {
                        if ($this->billingNotifications === null || !$this->billingNotifications->configured()) {
                            throw new JobSkipped('billing_notifications_unconfigured');
                        }
                        return $this->billingNotifications->sync($limit);
                    },
                ),
                new ScheduledJob(
                    'workspace_operations_process',
                    Config::integer('WORKSPACE_OPERATIONS_INTERVAL_SECONDS', 5, 1, 3600),
                    $enabled && Config::enabled('WORKSPACE_OPERATIONS_ENABLED', true),
                    Config::integer('WORKSPACE_OPERATIONS_BATCH_LIMIT', 100, 1, 500),
                    function (int $limit): int {
                        if ($this->workspaceOperations === null) {
                            throw new JobSkipped('workspace_unavailable');
                        }
                        return $this->workspaceOperations->processDue($limit);
                    },
                ),
                new ScheduledJob(
                    'workspace_trash_cleanup',
                    Config::integer('WORKSPACE_TRASH_CLEANUP_INTERVAL_SECONDS', 3600, 60, 86400),
                    $enabled && Config::enabled('WORKSPACE_TRASH_CLEANUP_ENABLED', true),
                    Config::integer('WORKSPACE_TRASH_CLEANUP_BATCH_LIMIT', 100, 1, 500),
                    function (int $limit): int {
                        if ($this->workspaceTrash === null) {
                            throw new JobSkipped('workspace_unavailable');
                        }
                        return $this->workspaceTrash->cleanupExpired($limit);
                    },
                ),
                OrphanInventoryJob::schedule($this->storageCleanup, $enabled, static fn(string $line) => $output->writeln($line)),
                new ScheduledJob(
                    'storage_cleanup',
                    Config::integer('STORAGE_CLEANUP_INTERVAL_SECONDS', 3600, 60, 86400),
                    $enabled && Config::enabled('STORAGE_CLEANUP_ENABLED', false),
                    Config::integer('STORAGE_CLEANUP_BATCH_LIMIT', 100, 1, 500),
                    $this->storageCleanup->drain(...),
                ),
                new ScheduledJob(
                    'media_cleanup',
                    Config::integer('MEDIA_CLEANUP_INTERVAL_SECONDS', 3600, 60, 86400),
                    $enabled && Config::enabled('MEDIA_CLEANUP_ENABLED', true),
                    Config::integer('MEDIA_CLEANUP_BATCH_LIMIT', 100, 1, 500),
                    function (int $limit): int {
                        if ($this->mediaCleanup === null) {
                            throw new JobSkipped('media_unavailable');
                        }
                        return $this->mediaCleanup->cleanup($limit);
                    },
                ),
            ];
            (new SchedulerLoop(
                $this->db,
                $jobs,
                static fn(string $line) => $output->writeln($line),
                recorder: $this->status,
            ))->run(fn(): bool => $this->stopRequested);
            return Command::SUCCESS;
        } catch (\Throwable) {
            $output->writeln('Scheduler startup failed.');
            return Command::FAILURE;
        }
    }
}
