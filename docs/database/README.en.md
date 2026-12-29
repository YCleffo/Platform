# Database schema

[Русский](README.md) · English

Each diagram is generated from PostgreSQL after migrations. The JSON catalogs retain column types, defaults, constraints, indexes, triggers, views and functions. A relationship in DBML represents a SQL foreign key. Identical column names across databases do not establish identity.

For computed columns, JSON stores the PostgreSQL mode in `generated` and the expression in `generated_expression`. The DBML column note includes the `GENERATED ALWAYS AS` expression and its `VIRTUAL` or `STORED` mode. These columns have no default value.

For [personal Platform sign-in](../architecture/AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), `commercial.control_auth_challenges.control_session_id` points to the session that issued the `workspace_login` code. The Commercial diagram shows this relationship. In Core, `core.auth_external_identities` associates a verified `platform` identity with an account. The opaque `core.auth_sessions.external_session_ref` is checked through the issuer API. There is no cross-database foreign key. The Workspace migration grants `core.member` permissions through data changes, so the diagram gains no new tables.

[Full Core diagram](Platform_Core.dbml) · [Commercial diagram](commercial/Commercial_ControlPlane_v2.dbml)

The full Core diagram includes the optional Education and DeviceManagement schemas. It resolves every foreign key to the full table definition in the owning schema. Import the Commercial diagram separately. Each database has its own `public` schema and migration ledger. The individual diagrams below are useful when working on one module.

Project notes list PostgreSQL sequences, extensions, views and functions. JSON also records sequence settings and column ownership, without reading the current counter. Extension routines such as those provided by `pg_trgm` belong to the extension version in the catalog. An unrecognized application schema stops export until its owner is defined.

| Domain | Diagram | PostgreSQL catalog |
| --- | --- | --- |
| Core | [Core_v2.dbml](core/Core_v2.dbml) | [schema.catalog.json](core/schema.catalog.json) |
| Runtime | [Platform_Runtime_v1.dbml](runtime/Platform_Runtime_v1.dbml) | Shared with Core |
| Commercial | [Commercial_ControlPlane_v2.dbml](commercial/Commercial_ControlPlane_v2.dbml) | [schema.catalog.json](commercial/schema.catalog.json) |
| Education (opt-in) | [Education_v1.dbml](education/Education_v1.dbml) | [schema.catalog.json](education/schema.catalog.json) |
| DeviceManagement (opt-in) | [DeviceManagement_v1.dbml](device_management/DeviceManagement_v1.dbml) | [schema.catalog.json](device_management/schema.catalog.json) |
| Storage | [Storage_v1.dbml](storage/Storage_v1.dbml) | [schema.catalog.json](storage/schema.catalog.json) |
| Media | [Media_v1.dbml](media/Media_v1.dbml) | Shared with Storage |
| Activity | [Activity_v1.dbml](activity/Activity_v1.dbml) | [schema.catalog.json](activity/schema.catalog.json) |
| Chat | [Chat_v1.dbml](chat/Chat_v1.dbml) | [schema.catalog.json](chat/schema.catalog.json) |
| Realtime | [Realtime_v1.dbml](realtime/Realtime_v1.dbml) | [schema.catalog.json](realtime/schema.catalog.json) |
| Notifications | [Notifications_v1.dbml](notifications/Notifications_v1.dbml) | [schema.catalog.json](notifications/schema.catalog.json) |
| Workspace | [Workspace_v1.dbml](workspace/Workspace_v1.dbml) | [schema.catalog.json](workspace/schema.catalog.json) |

The [schema inventory](SCHEMA_REFERENCE.en.md#inventory) lists tables, columns, keys and constraints. Each catalog records its applied migrations. [Data model](../core-data-model.en.md) · [Education coverage](../education-database-coverage.en.md) · [Business processes](../processes/README.en.md)

## Export scope

- `--plane core` covers `core`, `platform_runtime` and the Core `public` schema. `--plane storage` covers `storage` and `media`. `--plane commercial` includes the `commercial` and `public` schemas of the Commercial database. Other plane names match the schema. Education and DeviceManagement are installed together with `EDUCATION_ENABLED=1`.
- For foreign keys into another plane in the same database, the catalog stores target table metadata in `external_tables`. Module diagrams show only the referenced columns of external tables. Storage references `core.persons`, for example, and four Education homework foreign keys reference Activity. After changing a target table, check all referencing catalogs even if the diagrams are unchanged.
- A live export verifies Core migration names and Commercial Doctrine versions. For `module_migrations` it also verifies SHA-256 against the files and [accepted historical pairs](../../apps/backend/migrations/checksum-compatibility.json). Neither `public.platform_migrations` nor `public.doctrine_migration_versions` stores hashes. Every JSON catalog includes `migration_sources` hashes of repository files normalized to LF.

`triggers[].enabled` records the PostgreSQL firing mode. `O` means normal operation, `D` disabled, `R` replica only and `A` always. For the last three modes the DBML note includes the corresponding `ALTER TABLE` statement alongside the trigger definition. The index flag `usable` checks `indisvalid`, `indisready` and `indislive`. Export stops if an index is unusable, a required schema is missing or a foreign key has no target table.

## Checking and refreshing catalogs

Run from the repository root. For a full comparison, [apply all migrations](../operations/SAFE_DATABASE_UPGRADE.en.md) to two databases, one for Core with Education enabled and one for Commercial. For an individual installation, include only installed planes. The default connection uses Compose. For an isolated stack, specify `--container`, `--database` and `--user` for the relevant database.

```powershell
$planes = 'core', 'storage', 'activity', 'realtime', 'notifications', 'chat', 'workspace', 'education', 'device_management', 'commercial'
foreach ($plane in $planes) {
    python scripts/database/export_schema.py --plane $plane --check
    if ($LASTEXITCODE -ne 0) { throw $plane }
}
```

`--check` compares JSON and DBML without writing files. The command reports the source PostgreSQL build in `server_version` and records adjustments made during comparison or export in `normalized`.

- If only the PostgreSQL build changes within the same major release, the catalog retains the build of the original snapshot. A major upgrade or a schema change requires a new snapshot.
- Simple SQL and PL/pgSQL function bodies use LF line endings. Complex bodies, including multiline literals, are compared verbatim.
- If Workspace 001 added `media.assets.deleted_at` before Storage 006, the column occupies position 21. The exporter checks migration order in the ledgers, migration SHA-256 hashes and the exact sequence of neighboring columns. JSON and DBML then show position 26, matching a fresh installation. The physical table stays unchanged. Other column permutations and changes to column definitions still count as drift.

Add `--from-snapshot` to `--check` to verify repository migrations and reproduce DBML from the saved catalogs offline. This mode cannot detect drift in a running database.

For an intentional schema change, export the affected planes without `--check` from a clean instance of the target release. Review the diff, regenerate the references and check links.

```powershell
python scripts/documentation/build-reference.py
python scripts/documentation/build-coverage.py
python scripts/documentation/build-education-coverage.py
npm run check:dbml --prefix scripts/documentation
python scripts/documentation/check-links.py
```
