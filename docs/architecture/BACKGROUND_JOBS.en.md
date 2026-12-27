# Background tasks

[Русский](BACKGROUND_JOBS.md) · English

`backend-scheduler` performs `php yii scheduler:run`, and `control-scheduler` — `php bin/console control:scheduler:run`. Each scheduler makes a limited call to the upcoming task, acquires the PostgreSQL session lock by key `scheduler:<owner>:<job>`, releases it after the call, and continues working on errors of individual tasks. Only the task code, status, duration, counter, and safe error machine code are logged in the journal. An invalid interval or limit stops the execution. Below are the default values; configuration is done via the corresponding `.env.example` variables.

| Task | Owner | Purpose | Interval | Batch size | Delete data | Lock key | On error |
| --- | --- | --- | --- | --- | --- | --- | --- |
| `auth_cleanup` | Core | Expired authentication data | 3600 s | 500 per category | Yes, according to storage policy | `scheduler:core:auth_cleanup` | Repeat in the next interval |
| `privacy_retention_evaluate` | Core | Record of storage decisions | 3600 s | 100 candidates | No | `scheduler:core:privacy_retention_evaluate` | Repeat in the next interval |
| `privacy_erasure_execute` | Core | Repeat of executable destruction cases available | 300 s | 10 cases with 25 elements each | Yes, by default disabled | `scheduler:core:privacy_erasure_execute` | Repeat; status is managed by the executor |
| `privacy_cleanup` | Core | One configured category per cycle | 3600 s | 100 lines | Yes, by default disabled | `scheduler:core:privacy_cleanup` | Without policy skip; otherwise repeat |
| `runtime_entitlement_sync` | Core | Obtain signed rights | 300 s | 1 synchronization | No | `scheduler:core:runtime_entitlement_sync` | Save current document and repeat |
| `billing_notifications_sync` | Core | Obtain financial events Control Plane for the overall inbox | 300 s | 100 events | No | `scheduler:core:billing_notifications_sync` | Cursor does not move; limited repetition in the next interval |
| `process_plan_changes` | Control | Application of the incoming tariff changes | 60 seconds | 100 changes | No | `scheduler:control:process_plan_changes` | Repeat in the next interval |
| `prepare_renewals` | Control | Preparation of extension accounts | 300 s | 100 signatures | No | `scheduler:control:prepare_renewals` | Repeat in the next interval |
| `collect_renewals` | Control | Payment for extensions via permitted saved method | 300 s | 100 accounts | No | `scheduler:control:collect_renewals` | The result determines a reliable confirmation from the provider |
| `process_dunning` | Control | Discounted delay period, restoration of methods, repetitions of failed attempts and exhaustion of extensions | 300 s | 100 accounts | No | `scheduler:control:process_dunning` | Restricted by retry policy; confirmed payment has priority |
| `advance_subscriptions` | Control | Transition to paid periods | 300 s | 100 signatures | No | `scheduler:control:advance_subscriptions` | Repeat in the next interval |
| `expire_subscriptions` | Control | End of expired periods | 300 s | 100 signatures | No | `scheduler:control:expire_subscriptions` | Repeat in the next interval |
| `reconcile_yookassa_payments` | Control | Payment verification | 120 s | 100 attempts | No | `scheduler:control:reconcile_yookassa_payments` | Retry rules remain on the provider's service |
| `reconcile_yookassa_refunds` | Control | Verification of refunds | 120 s | 100 refunds | No | `scheduler:control:reconcile_yookassa_refunds` | Retry rules remain on the provider's service |
| `finalize_refunded_plan_changes` | Control | End of shifts after full confirmed refund | 120 s | 100 changes | No | `scheduler:control:finalize_refunded_plan_changes` | Repeat in the next interval |
| `mark_failed_plan_change_compensations` | Control | Transfer of cancelled compensation refunds to operator | 120 s | 100 changes | No | `scheduler:control:mark_failed_plan_change_compensations` | Repeat in the next interval |
| `reconcile_yookassa_receipts` | Control | Check of checks | 120 s | 100 checks | No | `scheduler:control:reconcile_yookassa_receipts` | Retry rules remain on the provider's service |
| `control_privacy_cleanup` | Control | One configured category per cycle | 3600 s | 100 lines | Yes, by default disabled | `scheduler:control:control_privacy_cleanup` | Without policy skip; otherwise repeat |
| `chat_calls` | Core | Process calls due for a check | 5 s | 30 | No | `scheduler:core:chat_calls` | Retry on the next interval |
| `activity_mafia_advance` | Core | Advance game phases | 1 s | 50 | No | `scheduler:core:activity_mafia_advance` | Retry on the next interval |
| `workspace_operations_process` | Core | Process workspace operations | 5 s | 100 | Depends on operation | `scheduler:core:workspace_operations_process` | Retry on the next interval |
| `workspace_trash_cleanup` | Core | Purge expired trash items | 3600 s | 100 | Through the resource owner | `scheduler:core:workspace_trash_cleanup` | Retry on the next interval |
| `storage_cleanup` | Core | Drain each of the two Storage queues. Off by default | 3600 s | 100 | Only after checking references and the backup lock | `scheduler:core:storage_cleanup` | Retry on the next interval |
| `media_cleanup` | Core | Overdue upload sessions and exhausted Media jobs attempts | 3600 s | 100 lines | Expired reservations; S3 — through the common outbox | `scheduler:core:media_cleanup` | Repeat in the next interval |
| `activity_attempts_expire` | Core | Finalize overdue attempts from saved answers and update the journal | 30 s | 50 attempts | No | `scheduler:core:activity_attempts_expire` | Under the attempt lock, recheck the deadline and module and plugin availability for the organization and participant account. An attempt that cannot be finished waits from a minute to an hour without holding up the others. |
| `notifications_web_push` | Core | Delivery of one limited amount of Push deliveries | 10 s | 10 deliveries | No | `scheduler:core:notifications_web_push` | Limited retry with backoff; invalid subscription is canceled |
| `notifications_cleanup` | Core | Closed technical deliveries and cancelled Push subscriptions older than 90 days | 86400 s | 5000 lines | Only technical delivery metadata, not user history | `scheduler:core:notifications_cleanup` | Limited and non-eliminable cleanup in the next interval |

The cycle begins with rate changes, followed by preparation and collection of renewal payments, handling of overdue payments, transition and expiration of subscriptions. After checking payments and refunds, it involves completing compensation, handing over failed cases for restoration, checking checks, and clearing personal data.

The cycle begins with rate changes, then comes preparation and collection of extension payments, handling overdue payments, transition and expiration of subscriptions. After verifying payments and refunds, completion of compensations, transfer of failed cases to restoration, verification of checks, and cleaning up personal data are carried out. `process_dunning` is responsible for repetitions of failed attempts, restoration of payment methods, overdue payment, and exhaustion of attempts. A reliable verification by the provider determines external payments. Each task has its own interval; an error in one does not hinder the others. Renewal collection and dunning process invoices independently: after one fails the rest are still processed, then the task ends with the `failed` status.

`CORE_PRIVACY_ERASURE_ENABLED=true` destruction requires `PRIVACY_AUTOMATION_ACCOUNT_ID` active system account, configured destruction evidence, and legal policy. Cleanup requires a explicit flag and category storage policy. No automatic task creates policy or system logs.

`backend-email-worker` performs `php yii communication:process-email --loop` through the existing outbound queue processor. `backend-media-worker` performs `php yii media:process-jobs --worker=media-1` and captures tasks from `media.processing_jobs` with rent, retries, and protection against outdated results. `control-outbox-worker` remains independent. When the queue is empty, all processors wait. Compose services automatically restart, except for explicit shutdown, and use the configuration and secrets of their API.

In each locally isolated installation, the own Core scheduler and mail handler operate from the same exact image as the HTTP application. They use PostgreSQL and Redis of their installation; email goes through the management network via Local Mailpit. The scheduler writes `__scheduler__`, the mail process writes `backend_email_worker`, Media Worker writes `backend_media_worker` in `platform_runtime.background_job_status`. Activation waits for fresh process signals and Redis PING. Destructive tasks remain off until a clear installation policy is set. Before the final backup during deletion, all Core processes stop.

`runtime_entitlement_sync` receives `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF` through `RuntimeSecretResolver`, as `runtime:deployment:activate`. A temporary error in the Control Plane or authentication is recorded as a task error; the last applied permissions are retained. After replacing the service secret, it must be placed in an external source and restarted or recreated the process, before the planned synchronization can use it.

## Checking the status of console processors in Docker

Scheduler, mail processor, and Media Worker do not run Caddy. When creating dedicated processors `LocalDockerInfrastructureProvider`, `php /app/yii ops:health backend-scheduler`, `backend-email-worker`, or `backend-media-worker` is explicitly specified instead of the inherited administrative HTTP port check for Caddy. The new configuration does not automatically modify existing containers. Console verification checks the activity signal, not the presence of an HTTP process.

## Further scaling

Recommended session blocking serializes instances of a task. Additional schedulers do not replace measurement of queue length, duration, batch size, intervals, and DB blockings. For mail processors, check rental, its expiration, and re-delivery after a drop between SMTP confirmation and result recording. Evidence of external notifications, performance, and high availability currently lack.

See [delivery rules](COMMUNICATION.en.md), [observability](../../infra/observability/README.en.md).
