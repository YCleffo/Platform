# Background tasks

[Русский](BACKGROUND_JOBS.md) · English

`backend-scheduler` runs `php yii scheduler:run` and `control-scheduler` runs `php bin/console control:scheduler:run`. Each scheduler attempts one bounded call per due job. It acquires a PostgreSQL session advisory lock with the key `scheduler:<owner>:<job>`, skips the run if the lock is busy and releases the lock after the call. A job failure leaves the other jobs running. Scheduler summaries include the job code, status, duration, count and a safe error code. Invalid intervals or limits prevent startup. The table shows defaults from [Core](../../apps/backend/src/Console/SchedulerRunCommand.php), [Commercial](../../apps/control-plane/src/Infrastructure/Console/SchedulerRunCommand.php) and [OrphanInventoryJob](../../apps/backend/src/Storage/Console/OrphanInventoryJob.php). See [environment settings](../operations/ENVIRONMENT.en.md) for the variables that require explicit injection into the scheduler process.

| Job | Owner | Purpose | Interval | Batch size | Deletes data | Lock key | On error |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `auth_cleanup` | Core | Apply retention rules to expired authentication data | 3600 s | 500 per category | Yes, subject to policy | `scheduler:core:auth_cleanup` | Retry on the next interval |
| `privacy_retention_evaluate` | Core | Record retention decisions | 3600 s | 100 candidates | No | `scheduler:core:privacy_retention_evaluate` | Retry on the next interval |
| `privacy_erasure_execute` | Core | Resume eligible erasure cases | 300 s | 10 cases, 25 items each | Yes, off by default | `scheduler:core:privacy_erasure_execute` | The executor tracks progress for subsequent runs |
| `privacy_cleanup` | Core | Process one configured category per cycle | 3600 s | 100 rows | Yes, off by default | `scheduler:core:privacy_cleanup` | Skip without a policy, otherwise retry |
| `runtime_entitlement_sync` | Core | Fetch signed deployment entitlements | 300 s | 1 sync | No | `scheduler:core:runtime_entitlement_sync` | Keep the current document and retry |
| `billing_notifications_sync` | Core | Read billing events from Control Plane into the shared inbox | 300 s | 100 events | No | `scheduler:core:billing_notifications_sync` | Each event commits with its cursor. Resume at the last committed cursor |
| `process_plan_changes` | Control | Apply scheduled plan changes that are due | 60 s | 100 changes | No | `scheduler:control:process_plan_changes` | Retry on the next interval |
| `prepare_renewals` | Control | Prepare renewal invoices | 300 s | 100 subscriptions | No | `scheduler:control:prepare_renewals` | Retry on the next interval |
| `collect_renewals` | Control | Charge eligible saved payment methods for renewals | 300 s | 100 invoices | No | `scheduler:control:collect_renewals` | Reconcile the outcome with the provider |
| `process_dunning` | Control | Manage grace periods, payment method recovery, retries and exhausted renewals | 300 s | 100 invoices | No | `scheduler:control:process_dunning` | Retry within policy limits. A confirmed payment takes priority |
| `advance_subscriptions` | Control | Advance subscriptions to paid periods | 300 s | 100 subscriptions | No | `scheduler:control:advance_subscriptions` | Retry on the next interval |
| `expire_subscriptions` | Control | End expired periods | 300 s | 100 subscriptions | No | `scheduler:control:expire_subscriptions` | Retry on the next interval |
| `reconcile_yookassa_payments` | Control | Reconcile payments | 120 s | 100 attempts | No | `scheduler:control:reconcile_yookassa_payments` | Provider service retry rules apply |
| `reconcile_yookassa_refunds` | Control | Reconcile refunds | 120 s | 100 refunds | No | `scheduler:control:reconcile_yookassa_refunds` | Provider service retry rules apply |
| `finalize_refunded_plan_changes` | Control | Finalize plan changes after a confirmed full refund | 120 s | 100 changes | No | `scheduler:control:finalize_refunded_plan_changes` | Retry on the next interval |
| `mark_failed_plan_change_compensations` | Control | Refer cancelled compensation refunds to the operator | 120 s | 100 changes | No | `scheduler:control:mark_failed_plan_change_compensations` | Retry on the next interval |
| `reconcile_yookassa_receipts` | Control | Reconcile fiscal receipts | 120 s | 100 receipts | No | `scheduler:control:reconcile_yookassa_receipts` | Provider service retry rules apply |
| `control_privacy_cleanup` | Control | Process one configured category per cycle | 3600 s | 100 rows | Yes, off by default | `scheduler:control:control_privacy_cleanup` | Skip without a policy, otherwise retry |
| `chat_calls` | Core | Process calls due for a check | 5 s | 30 | No | `scheduler:core:chat_calls` | Retry on the next interval |
| `activity_mafia_advance` | Core | Advance game phases | 1 s | 50 | No | `scheduler:core:activity_mafia_advance` | Retry on the next interval |
| `workspace_operations_process` | Core | Process workspace operations | 5 s | 100 | Depends on operation | `scheduler:core:workspace_operations_process` | Retry on the next interval |
| `workspace_trash_cleanup` | Core | Purge expired trash items | 3600 s | 100 | Through the resource owner | `scheduler:core:workspace_trash_cleanup` | Retry on the next interval |
| `storage_orphan_scan` | Core | Count orphaned objects and incomplete uploads without modifying them. Off by default | 60 s | 100 entries per page | No | `scheduler:core:storage_orphan_scan` | Start a new scan after an error or restart |
| `storage_cleanup` | Core | Drain each of the two Storage queues. Off by default | 3600 s | 100 per queue | Only after checking references and the backup lock | `scheduler:core:storage_cleanup` | Retry on the next interval |
| `media_cleanup` | Core | Expire upload sessions and finalize Media jobs that exhausted their retries | 3600 s | 100 rows | Expired reservations. S3 cleanup uses the shared outbox | `scheduler:core:media_cleanup` | Retry on the next interval |
| `activity_attempts_expire` | Core | Finalize overdue attempts from saved answers and update the journal | 30 s | 50 attempts | No | `scheduler:core:activity_attempts_expire` | Under the attempt lock, recheck the deadline and module and plugin availability for the organization and participant account. An attempt that cannot be finished waits from a minute to an hour without holding up the others. |
| `notifications_web_push` | Core | Process a batch of Web Push deliveries | 10 s | 10 deliveries | No | `scheduler:core:notifications_web_push` | Bounded retries with backoff. Revoke invalid subscriptions |
| `notifications_cleanup` | Core | Remove closed Push deliveries and revoked Push subscriptions older than 90 days | 86400 s | 5000 rows per table | Transport metadata only. User history stays intact | `scheduler:core:notifications_cleanup` | Repeat the bounded, idempotent cleanup on the next interval |

The Commercial scheduler checks for due plan changes, prepares and collects renewal payments, processes overdue invoices, then advances and expires subscriptions. Payment and refund reconciliation precede compensation finalization, referral of failed cases for recovery, receipt reconciliation and privacy cleanup.

Initial collection selects issued renewal invoices that are due. It creates or reuses a Payment and an active PaymentAttempt. An uncertain CREATE request resumes with the same provider key. `process_dunning` handles retries after completed attempts, payment method recovery, overdue invoices and exhausted retries. Authoritative provider reconciliation determines the outcome of external payments. Each job has its own interval. Renewal collection and dunning handle each invoice independently. If one fails, the job still processes the others and then reports `failed`.

Core erasure requires `CORE_PRIVACY_ERASURE_ENABLED=true`, an active system account in `PRIVACY_AUTOMATION_ACCOUNT_ID`, configured erasure evidence and a legal policy. Privacy cleanup requires an explicit flag and a retention policy for the category. Scheduled jobs never create policies or system credentials.

In Compose, `backend-email-worker` runs `php yii communication:process-email --loop` against the outbound queue. `backend-media-worker` runs `php yii media:process-jobs --worker=media-1`, claims jobs from `media.processing_jobs` with a lease, retries failures and rejects stale results. `control-outbox-worker` runs `php bin/console control:outbox:process-email --loop` independently. Workers wait when their queues are empty. They use their API’s configuration and secrets. Compose restarts them unless explicitly stopped.

[Local dedicated deployments](../operations/PROVISIONING.en.md) run a scheduler and an email worker from the same Core image as the HTTP application. They use the deployment’s PostgreSQL and Redis instances. Email goes to local Mailpit over the management network. Activation checks Redis PING and fresh `__scheduler__` and `backend_email_worker` heartbeats in `platform_runtime.background_job_status`. The local provider disables privacy retention evaluation, erasure and cleanup. It stops all Core processes before the final decommissioning backup.

`runtime_entitlement_sync` resolves `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF` through `RuntimeSecretResolver`, just like `runtime:deployment:activate`. A temporary Control Plane or authentication failure marks the run as failed. The last applied entitlements remain in force. After rotating the service secret, update the external source and restart or recreate the scheduler process.

The scheduler does not run `education:cleanup-objects`. When Education is enabled, run this [cleanup command](../operations/STORAGE_02.en.md#migration-and-object-cleanup) separately to process expired Education transfers and queued S3 deletions.

## Checking the status of console processors in Docker

Compose checks the scheduler, email worker and Media worker with `php yii ops:health` and the corresponding service name. The API also requires a fresh `backend_media_worker` heartbeat when `MEDIA_WORKER_REQUIRED=true`. `LocalDockerInfrastructureProvider` creates only the two dedicated workers for scheduling and email. It sets `php /app/yii ops:health backend-scheduler` and `php /app/yii ops:health backend-email-worker` when creating their containers. These processes do not run Caddy. Changes to the health check apply on container creation.

## Further scaling

Session advisory locks serialize runs of the same job. Measure queue depth, duration, batch size, intervals and database lock contention when scaling. Test email lease expiry and redelivery after a crash between SMTP acceptance and persistence of the outcome. External alerting, throughput and high availability still require operational evidence.

See [delivery rules](COMMUNICATION.en.md), [observability](../../infra/observability/README.en.md).
