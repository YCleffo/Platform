# Database architecture

[Русский](DATABASE.md) · English

| Migration runner | Database | Schemas | Migrations |
| --- | --- | --- | --- |
| Yii Core | `platform` | `core`, `platform_runtime`, `storage`, `media`, `activity`, `realtime`, `notifications`, `chat`, `workspace` | `php yii runtime:migrations:apply` |
| Yii Education and DeviceManagement | `platform` | `education`, `device_management` | Same command with `EDUCATION_ENABLED=1` |
| Symfony Commercial | `platform_commercial` | `commercial` | `apps/control-plane/migrations` |

These groups describe installation. Each [data owner](../core-data-model.en.md#data-owners) controls its own operations. For example, Chat and Activity ship with Core and run independently of Education. The `platform_runtime` schema holds the installation identity and verified entitlement documents.

Commercial manages its own users, catalog, subscriptions, invoices, payments, refunds and deployments. There are no cross-database transactions or foreign keys. Services communicate through authenticated APIs, versioned events and signed documents. Matching email addresses or UUIDs alone do not link accounts.

PostgreSQL holds persistent state. Redis provides temporary counters, locks and caching. File recovery requires consistent backups of database metadata and object storage. The profile avatar is part of the PostgreSQL backup as `core.persons.avatar_jpeg`.

## Migration order

[MigrationTimeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php) runs the Core plan in one transaction under a PostgreSQL lock.

1. Apply `sql/` first. When Education is enabled, run its migrations before `024_` and then DeviceManagement to prepare the sources for historical imports.
2. Install Storage with Media, Activity, Realtime, Notifications, Chat and Workspace. Activity supports reconciliation of historical imports before `004_` during recovery.
3. When Education is enabled, resume its migrations at `024_` after the shared schemas. The plan reconciles historical messages and notifications before dropping their former tables. Foreign keys connect homework to Activity assignments and attempts. Education migration `033` stops the upgrade if an imported assessment, assignment or student attempt is missing from Activity in the same organization, or if the participant does not match.

Check the entire plan even when exporting a single schema. For example, [Workspace 001](../../apps/backend/migrations/workspace/001_universal_workspace.sql) adds `deleted_at` to `media.assets` and `activity.items` and conditionally to `education.homework_assignments`. [Education 025](../../apps/backend/migrations/education/025_workspace_and_homework_integrity.sql) covers installations that enable Education later. Column order can therefore differ between an upgraded database and a clean installation. Compare columns by name, type, default and constraints before attributing the difference to missing data.

The Core ledger `public.platform_migrations` stores filenames. A full installation also has eight `module_migrations` ledgers with SHA-256 hashes. Storage tracks Media migrations. A failure rolls back both changes and ledger entries from the current Core run. Commercial applies Doctrine migrations separately and records versions in `public.doctrine_migration_versions`.

Core `036`, Chat `006` and Storage `007` remove redundant indexes after checking the surviving unique indexes. The constraints stay in place.

DeviceManagement `005`, Education `036` and Commercial `Version20261229000100` retire unused tables. If they contain installation-specific data, the upgrade stops for [review](../operations/SAFE_DATABASE_UPGRADE.en.md#retiring-unused-tables). Attempt and grading history, erasure records and signed deployment entitlements remain intact. Education `037` removes the former local fixture’s duplicate ledger only after its history has been adopted and verified. Core `044` updates the default [account settings version](USER_SETTINGS_PRIVACY.en.md) and leaves existing rows intact.

The [full Core diagram](../database/Platform_Core.dbml) combines all schemas including optional modules. The [Commercial diagram](../database/commercial/Commercial_ControlPlane_v2.dbml) represents a separate database. Each includes its own `public` migration ledger. Consult the catalogs and migrations for complete constraint, trigger and function definitions.

[DBML and catalogs](../database/README.en.md) · [Column reference](../database/SCHEMA_REFERENCE.en.md) · [Upgrades](../operations/SAFE_DATABASE_UPGRADE.en.md) · [Invariants](CORE_INVARIANTS.en.md) · [Education](EDUCATION_BACKEND.en.md)
