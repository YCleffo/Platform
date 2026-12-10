# Database architecture

[Русский](DATABASE.md) · English

| Owner | Database | Schemes | Migrations |
| --- | --- | --- | --- |
| Yii Core | `platform` | `core`, `platform_runtime`, `storage`, `media`, `activity`, `realtime`, `notifications`, `chat`, `workspace` | `php yii runtime:migrations:apply` |
| Yii Education and DeviceManagement | `platform` | `education`, `device_management` | Same launch with `EDUCATION_ENABLED=1` |
| Symfony Commercial | `platform_commercial` | `commercial` | `apps/control-plane/migrations` |

Core stores Person, Account, organizations, permissions, sessions, communications, and personal data. `platform_runtime` stores the installation identity and verified permission documents. Commercial stores its own accounts, commercial accounts, catalog, subscriptions, accounts, payments, refunds, and installation operations.

Bases have no common transactions, cross-base external keys, or direct requests between each other. Email and UUID match do not link accounts. Inter-service operations use authenticated APIs, versioned events, and signed documents.

PostgreSQL defines a persistent state. Redis stores temporary counters, locks, and cache. Loss of Redis should not change financial history or signed permissions.

The Core plan starts with `sql`. In the Education mode, after it, Education 001–023a and DeviceManagement are applied to ensure common schemas can transfer the saved history. Then Storage and Media, Activity, Realtime, Notifications, Chat, and Workspace are installed. Migrations for Education starting from 024 are performed after Activity and Workspace. Home assignment links are secured by external keys to Activity.

`public.platform_migrations` stores the Core history, and `module_migrations` logs save the SHA-256 of each module file. PostgreSQL locks serialize the launch. A failure causes the entire current launch along with log entries to be rolled back. Commercial uses its own Doctrine sequence.

Closed files Education are stored outside the DB. When restoring, it is necessary to align the metadata images and the object storage. The optional schema `education` has its own directory, DBML, and coverage. [Education](EDUCATION_BACKEND.en.md), [catalogs](../database/README.en.md), [Coverage Education](../education-database-coverage.en.md),

Uniqueness, CHECK constraints, deferred constraint triggers, and protection of immutable records are part of the model. They are saved in JSON directories; DBML reflects physical tables and external keys, but does not replace migration execution.

[DBML and directories](../database/README.en.md) · [Column reference guide](../database/SCHEMA_REFERENCE.en.md) · [Update](../operations/SAFE_DATABASE_UPGRADE.en.md) · [Invariants](CORE_INVARIANTS.en.md)
