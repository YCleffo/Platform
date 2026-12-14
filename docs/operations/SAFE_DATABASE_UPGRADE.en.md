# Safe database upgrades

[Русский](SAFE_DATABASE_UPGRADE.md) · English

Upgrade Core and Commercial independently. Core runs SQL files from `apps/backend/migrations` under a shared PostgreSQL lock. Commercial runs Doctrine migrations from `apps/control-plane/migrations`. Compare the resulting PostgreSQL catalog with the schema sources after upgrading.

## Sequence

Record the active Compose files, profiles, and module flags. Use the same settings when stopping and restarting services. Before stopping anything, run `php yii runtime:migrations:validate-history` against the Core target release. Use `docker compose exec -T backend` only after confirming that the container actually has the target revision in its image or mounted sources. Unapplied known migrations make up the plan. An unknown history entry or unverified SHA-256 mismatch blocks the upgrade. `public.platform_migrations` stores names but no checksums, so only names can be checked there.

Stop incoming traffic and all enabled services that write to the affected databases and object store. Use this command for an installation with Core and Commercial.

```powershell
docker compose --profile control stop backend backend-realtime backend-email-worker backend-media-worker backend-scheduler control-plane control-scheduler control-outbox-worker
```

Before backing up, block external writers, including already-issued signed S3 write operations, and wait for writes already in progress. Verify that a consistent database and S3 backup can be restored in a separate environment. Local backups are not created automatically. On staging and production, use the target release images with their bundled migrations.

```powershell
docker compose --profile control up -d --wait postgres control-postgres redis mailpit
python scripts/database/migrate.py core
python scripts/database/migrate.py commercial
python scripts/database/provision-runtime-roles.py
docker compose --profile control up -d --wait --wait-timeout 120
```

The Core plan is transactional. Unknown history entries and unverified checksums block it. The runner and catalog export use exact SHA-256 pairs from the [compatibility manifest](../../apps/backend/migrations/checksum-compatibility.json). History retains the SHA-256 of the bytes actually applied. The recovered early Activity 004 and Education 024 sources match the published files up to the later idempotent permission grants. Education 032 restores the teacher grants for the early 024 source. To install Education, set `EDUCATION_ENABLED=1` before running migrations and provisioning roles. The launcher checks the database name and that the PostgreSQL container belongs to the project. It runs migrations from the Core and Commercial images in one-off containers with owner credentials. With local Compose, rebuild `backend` and `control-plane` from the current checkout before running migrations. On staging and production, use the target release images. Compose removes the one-off containers on exit.

When migrating Education messaging, reconciliation preserves the earlier creation time of mirrored rooms with matching organization, title and context and no recorded Chat creator. For deleted organizations, it removes a legacy homework notice only when Notifications already retains the complete record with the same UUID and preserves its read state. Other discrepancies still stop the migration.

## Checks

```powershell
docker compose exec -T backend php yii db:check
python scripts/database/migrate.py all
```

Run the [live catalog check](../database/README.en.md#checking-and-refreshing-catalogs) for every installed plane, including Education and DeviceManagement when enabled. The `core` export covers only `core` and `platform_runtime`. Investigate each difference before refreshing the reference files.

The migration rerun must apply nothing. Check HTTP readiness using the actual client addresses. Verify loaded image IDs, mounted code, restart counters, worker heartbeats, constraints, and triggers. Do not send traffic to Commercial until migrations and role provisioning are complete. HTTP availability alone does not establish that financial data is intact.

If you changed the schema intentionally, export JSON catalogs and DBML without `--check`, then rerun the documentation generators and link checker. DBML reflects the real catalog. Cross-database links are not SQL foreign keys.

## Database access

Local Compose uses PostgreSQL bootstrap roles. In production, separate application accounts from schema owners and migrators. Do not grant the application `SUPERUSER`, `CREATEDB`, `CREATEROLE`, or `BYPASSRLS`. A successful migration under a bootstrap role does not prove that the application uses least privilege.

Clean up working data separately from migrations, using verified identifiers and after checking dependencies. Preserve financial history and constraints on immutable rows.

## Rollback

Commercial migrations `Version20261213000100` and `Version20261213000200` are irreversible. The first adds passkeys and session authentication records. The second replaces a constraint that rejected valid credentials. Returning to an earlier schema requires a coordinated restore from backup. Account for keys and sessions created since that backup before restoring.

Roll back images (`platform-backend:prod` / `platform-control-plane:latest`) **only** if the old code is compatible with the database schema. If applied Core SQL or Commercial Doctrine migrations changed or removed incompatible columns or tables, stop HTTP services and workers, then restore the database from the pre-upgrade backup before rolling back code. When object references changed, restore S3 to the corresponding point using `scripts/storage/backup.py`.
