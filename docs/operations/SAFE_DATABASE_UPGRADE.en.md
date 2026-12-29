# Safe database upgrades

[Русский](SAFE_DATABASE_UPGRADE.md) · English

Upgrade Core and Commercial independently. Core runs SQL files from `apps/backend/migrations` under a shared PostgreSQL lock. Commercial runs Doctrine migrations from `apps/control-plane/migrations`. Compare the resulting PostgreSQL catalog with the schema sources after upgrading.

## Sequence

Record the active Compose files, profiles, and module flags. Use the same settings when stopping and restarting services. Before stopping anything, run `php yii runtime:migrations:validate-history` against the Core target release. Use `docker compose exec -T backend` only after confirming that the container actually has the target revision in its image or mounted sources. Unapplied known migrations make up the plan. An unknown history entry or unverified SHA-256 mismatch blocks the upgrade. `public.platform_migrations` stores names but no checksums, so only names can be checked there.

For a local update affecting shared sign-in, build both images with `docker compose --profile control build backend control-plane`. Before stopping services, validate the target image with `docker compose --profile control run --rm --no-deps -T backend php yii runtime:migrations:validate-history`. Source synchronization alone does not apply migrations or reconfigure running container networks.

Before upgrading Core, check saved feature flags with the target image. Repeat the check after migrations and before reopening traffic because the set of registered modules may have changed.

```powershell
docker compose --profile control run --rm --no-deps -T backend php yii runtime:feature-flags:preflight
```

The command reads codes only. `Review saved flags` lists every saved code recognized by a consumer in the target release. This includes disabled flags and zero-percent rollouts, which can also restrict access. `Unrecognized codes` reports only the number of other codes. The output omits configuration, authors and account IDs. On `read_failed`, verify the connection and read access to `core.modules` and `core.feature_flags`, then repeat the check.

If the current release supports the check, compare both lists against the same database. Review any newly recognized codes. On the first run, review the full list in Core Settings using the [flag evaluation rules](../architecture/CORE_INVARIANTS.en.md#installation-limits-and-optional-features). Effective access depends on scope, permissions and plan entitlements. The check makes no changes.

When upgrading Commercial with SMTP enabled, verify the [approved purposes and data categories](../privacy/CONTROL_PLANE_PRIVACY.en.md) before starting `control-outbox-worker`. Notifications of new refund requests require `control_refund_review_notification`. Use the approved records to add this purpose to `smtp.purposes` in `CONTROL_PRIVACY_PROVIDER_DECISIONS` and define its role in `CONTROL_PRIVACY_PROCESSING_ROLES`. Include `contact_email` and `refund_review_notification` in both `smtp.data_categories` and the role’s `data_categories`. Keep existing purposes intact. Test Mailpit settings apply only to local development.

Run this read-only check on the target release image with the same configuration as the email worker.

```powershell
docker compose --profile control run --rm --no-deps -T control-plane php bin/console control:privacy:check
```

Wait for `PASS` before reopening traffic. For `processing_roles.control_refund_review_notification`, check the role and its categories. For `provider_decision.smtp`, check the transfer decision, including its purposes and categories. After five failed delivery attempts, the event moves to `dead`. Correcting the configuration does not requeue those messages. Check their status with `control:outbox:status`.

If the plan includes [Realtime 004](../architecture/REALTIME_ARCHITECTURE.en.md), use a restored copy to estimate the time and disk space needed to build the index. Writes to `realtime.outbox_events` wait during the build. After migration and before starting applications, run the `python scripts/database/provision-runtime-roles.py all` step below again to grant permissions on new objects (use `core` for standalone Core). The index calls `realtime.retention_keys` for non-chat events. If the application role lacks `EXECUTE`, PostgreSQL rejects those writes with `42501` even when chat writes succeed.

Upgrade the Commercial client and server together. In [API version 5](../architecture/COMMERCIAL_SECURITY.en.md), registration starts with an email address. The mailbox owner sets a password using the link in the email, including links issued before the upgrade. An old client that sends a token alone to `POST /api/control/auth/verify` receives 422. Open the still-valid link in the updated client. Check the transition on a test account in the `pending_verification` state.

Also verify login with an existing short password. The new 12-character minimum applies when setting a password. Existing hashes and unexpired email links remain valid.

For Commercial, time the index builds on a copy with a comparable volume of history. Migration `Version20261228000300` indexes `dead` events in `commercial.outbox_events`, and `Version20261228000500` indexes late refund conflicts in `commercial.audit_events`. The builds scan both tables in full and block writes to them until the transaction commits. Include this time in the maintenance window.

Commercial migration `Version20261228000600` adds `missing_check_after`. A missing payout cannot be closed until 24 hours after the last submission. Older pending requests without a provider ID may lack an exact submission time. Where an attempt was recorded, the migration counts from the later of the last recorded attempt and the end of the original submission window (or the migration time if the window is still open). This wait does not extend the submission window.

`Version20261228000700` copies evidence of late payouts on closed requests from the audit trail into `commercial.refund_late_conflicts`. Check the financial operator queue after the upgrade. Older events without a payout ID require full provider reconciliation. Reapply runtime grants as described below before starting workers and HTTP services.

`Version20261228000800` protects finance and privacy operator IDs. After migration, reapply application privileges with the updated `provision-db-role.sh`. Verify that the runtime can lock grants with `FOR SHARE` and cannot modify them. Before resuming payouts, reconcile historical customer refunds for `paid_unapplied` payments against provider history and external transfers. Keep partially paid debts and amount discrepancies under manual review.

After [Activity 014](../architecture/TYPING_3_ARCHITECTURE.en.md), regrade a typing attempt scored before migration 013 on the restored copy. Compare its saved speed and pass status with the original values.

Stop incoming traffic and all enabled services that write to the affected databases and object store. Use this command for an installation with Core and Commercial.

```powershell
docker compose --profile control stop backend backend-realtime backend-email-worker backend-media-worker backend-scheduler control-plane control-scheduler control-outbox-worker
```

Before backing up, block external writers, including already-issued signed S3 write operations, and wait for writes in progress to finish. Verify that a [consistent database and S3 backup](BACKUP_RESTORE.en.md) can be restored in isolation. Local backups are not created automatically.

These upgrade commands assume the standard Compose project `platform` with databases `platform` and `platform_commercial`. Prepare images before starting. On staging and production keep the [release configuration](ENVIRONMENT.en.md) with `compose.prod.yaml` and verified images, including infrastructure. Mailpit is for development only. Local Compose starts it with Core. For local S3, retain the [Compose files and SeaweedFS settings](STORAGE_02.en.md).

When enabling [Education](../architecture/EDUCATION_BACKEND.en.md), set `EDUCATION_ENABLED=1` before migrating, provisioning roles and starting applications. Build the frontend with `VITE_EDUCATION_ENABLED=1`. Leave both flags at `0` when the module is disabled.

Run one command at a time. Stop on any error and keep writes paused. The last command reruns migrations and must report an empty plan for both databases.

```powershell
docker compose --profile control up -d --wait --no-build --pull never postgres control-postgres redis
python scripts/database/migrate.py all
python scripts/database/provision-runtime-roles.py all
python scripts/database/migrate.py all
```

The scripts check the project, PostgreSQL service and database name. Each migration runs in a one-off container from the target release image using the database owner's credentials. Compose removes the container on exit. To upgrade one database, replace `all` with `core` or `commercial` in all three Python commands.

- For standalone Core, leave `WORKSPACE_IDENTITY_ORIGIN` empty, omit `--profile control` and exclude all `control-*` services from the commands.
- For a separate Commercial upgrade, keep `--profile control`. Start only `control-postgres` for infrastructure and only `control-plane`, `control-scheduler` and `control-outbox-worker` for applications. Stop those same applications before upgrading and verify compatibility with the installed Core version.

The Core plan is transactional. Unknown history entries and unverified checksums block it. The runner and catalog export use exact SHA-256 pairs from the [compatibility manifest](../../apps/backend/migrations/checksum-compatibility.json). History retains the SHA-256 of the bytes actually applied. The recovered early Activity 004 and Education 024 sources match the published files up to the later idempotent permission grants. Education 032 restores the teacher grants for the early 024 source.

When migrating Education messaging, reconciliation preserves the earlier creation time of mirrored rooms with matching organization, title and context and no recorded Chat creator. For deleted organizations, it removes a legacy homework notice only when Notifications already retains the complete record with the same UUID and preserves its read state. Other discrepancies still stop the migration.

When first moving from PostgreSQL 18.0–18.6 to [18.7 or later](https://www.postgresql.org/docs/18/release-18-7.html), check the actual server version with `SHOW server_version` separately in Core and Commercial. After the server upgrade, run this query in each affected database while the applications are stopped.

```sql
SELECT DISTINCT format('REINDEX INDEX %I.%I;', n.nspname, c.relname) AS command
FROM pg_index AS i
JOIN pg_class AS c ON c.oid = i.indexrelid
JOIN pg_namespace AS n ON n.oid = c.relnamespace
JOIN pg_am AS a ON a.oid = c.relam
JOIN pg_opclass AS o ON o.oid = ANY (i.indclass)
WHERE n.nspname NOT IN ('pg_catalog', 'information_schema')
  AND c.relkind = 'i'
  AND ((a.amname = 'btree' AND o.opcintype = 'bpchar'::regtype)
       OR o.opcname = 'gist_trgm_ops')
ORDER BY command;
```

The query lists commands for B-tree indexes on `character(n)` and GiST indexes using `gist_trgm_ops`. Review the list and run the commands as the index owner. If GIN searches appear to miss or return incorrect rows, check the affected GIN indexes as described in the release notes. If you use incremental backups, take a new full backup before restarting the chain.

## Retiring unused tables

Check a restored copy before scheduling downtime. Each migration locks its source tables, checks the data and drops the tables with `RESTRICT`. An unexpected record or a dependent view or foreign key stops the migration. Preserve the source and resolve the discrepancy with the data owner before retrying. Do not clear the tables or mark the migration as applied.

- [Education 036](../../apps/backend/migrations/education/036_retire_typing_v2_exercise_sets.sql) accepts an empty `education.activity_exercise_sets` or the 30 original exercises from 014 after the rename in 016. It compares all row content except `created_at`. The Typing plugin generates new exercises. Attempt text, answers, scores and historical projections are preserved.
- [Education 037](../../apps/backend/migrations/education/037_retire_adopted_local_core_ledger.sql) retires `public.education_local_migrations` on older [isolated installations](../../scripts/dev/education/README.en.md). Only the local launcher verifies the SHA-256 values against the Core files and copies the records into `public.platform_migrations` if that ledger is absent. The migration checks the names and exact application times before dropping the duplicate. An upgrade outside this flow stops if it encounters the old ledger.
- [DeviceManagement 005](../../apps/backend/migrations/device_management/005_retire_unused_privacy_receipts.sql) requires an empty `device_management.privacy_receipts`. Subject erasure is reconciled through `core.privacy_erasure_items.subject_deleted_at`. Shared device session restrictions still apply. The migration never marks erasure as complete.
- [Commercial Version20261229000100](../../apps/control-plane/migrations/Version20261229000100.php) requires empty `commercial.licenses`, `commercial.maintenance_contracts`, `commercial.license_installations`, `commercial.issued_entitlement_documents` and `commercial.release_entitlements`. It also removes the three functions dedicated to those tables. The current deployment entitlement history, signing keys and releases stay intact. A Doctrine downgrade restores the empty structures and their guards. Reapply the runtime grants after changing the schema.

## Checks

Start applications after role provisioning succeeds and the repeated migration plan is empty. The commands below apply to combined Core and Commercial installations. Skip the Core connection check for a separate Commercial upgrade.

```powershell
docker compose --profile control up -d --wait --wait-timeout 120 --no-build --pull never
docker compose exec -T backend php yii db:check
```

Run the [live catalog check](../database/README.en.md#checking-and-refreshing-catalogs) for every installed plane, including Education and DeviceManagement when enabled. The `core` export covers only `core` and `platform_runtime`. Investigate each difference before refreshing the reference files.

Check `/health/live` and `/health/ready` directly on each installed server. The defaults are `127.0.0.1:8080` for Core and `127.0.0.1:8090` for Commercial. The [example proxy](../../infra/proxy/Caddyfile.example) sends `/health*` to Core. Check S3 separately with `/health/storage` on Core. Verify image IDs, mounted code, restart counters, worker heartbeats, constraints and triggers. Keep user traffic paused until checks pass. HTTP availability alone does not establish that financial data is intact.

For a local installation with the cabinet, start Vite and run the following check from the repository root.

```powershell
. ./scripts/common.ps1
Assert-PlatformWorkspaceEndpoints
```

The check sends empty anonymous requests through `127.0.0.1:5173`. Both sign-in steps and the operator access endpoint must return `401`. For `404`, check both server images and their routes. For `502`, compare the ports in `.env` with `docker compose --profile control ps`. Look for an actual host-to-container mapping. If Docker holds a stale port without a binding, choose a free [local port](ENVIRONMENT.en.md), recreate the affected applications and restart Vite with the updated configuration. Keep existing volumes and data.

For a combined installation, verify that the Core API and Realtime can reach `WORKSPACE_IDENTITY_ORIGIN`. Sign in as an ordinary user, navigate from the cabinet to Drive, chat, notifications and settings, return to the cabinet and reload. The profile and menu should stay available throughout the active session. Admin and operator sections require the corresponding assignments.

If you changed the schema intentionally, export JSON catalogs and DBML without `--check`, then rerun the documentation generators and link checker. DBML reflects the real catalog. Cross-database links are not SQL foreign keys.

## Database access

Local migrations run as the owner. `scripts/database/provision-runtime-roles.py` configures separate [PostgreSQL roles](DATABASE_ROLES.en.md) for applications and schedulers. The application role must not own schemas, tables or migration ledgers or have `SUPERUSER`, `CREATEDB`, `CREATEROLE` or `BYPASSRLS`.

Clean up working data separately from migrations, using verified identifiers and after checking dependencies. Preserve financial history and constraints on immutable rows.

## Rollback

Commercial migrations `Version20261213000100`, `Version20261213000200` and `Version20261220000100` are irreversible. The first two add passkeys and session authentication records, then fix a constraint that rejected valid credentials. The third binds each one-time workspace login challenge to the issuing Commercial session. Returning to an earlier schema requires a coordinated restore from backup. Account for keys, sessions and login bindings created since that backup before restoring.

The four Commercial migrations from `Version20261226000100` through `Version20261226000400` are also irreversible. They preserve fiscal receipt details, checkout choices, payment terms acceptance, integration credentials and analytics consent. Doctrine refuses to roll back any of these versions even on an empty database. Before restoring a backup, account for financial transactions and consents recorded since the backup.

`Version20261227000300` blocks rollback when refund requests or review decisions exist. `Version20261227000400` blocks rollback when observed provider payment references still need reconciliation. Complete reconciliation for those payments first. `Version20261228000100` blocks rollback if any rejected refund has a saved customer-facing explanation. `Version20261228000600` blocks rollback for pending refunds with a check deadline but no provider ID. `Version20261228000700` blocks rollback if any evidence of late payouts exists. Do not delete records to bypass these checks.

To revert `Version20261228000800`, stop application processes and workers first. Revoke the column-level `UPDATE (control_user_id)` privilege on `commercial.financial_operators` and `commercial.privacy_operators` from every grantee. The migration refuses to drop the guards while a grant remains.

Roll back images (`platform-backend:prod` / `platform-control-plane:latest`) **only** if the old code is compatible with the database schema. If applied Core SQL or Commercial Doctrine migrations changed or removed incompatible columns or tables, stop HTTP services and workers, then restore the database from the pre-upgrade backup before rolling back code. When object references changed, restore S3 to the corresponding point using `scripts/storage/backup.py`.
