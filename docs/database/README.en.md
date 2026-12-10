# Database schema

[Русский](README.md) · English

DBML is obtained from the PostgreSQL directory after applying migrations. JSON preserves exact types, default values, constraints, indexes, triggers, and functions. Field names are not used for generating relationships.

| Domain | Diagram | Full directory |
| --- | --- | --- |
| Core | [Core_v2.dbml](core/Core_v2.dbml) | [schema.catalog.json](core/schema.catalog.json) |
| Runtime | [Platform_Runtime_v1.dbml](runtime/Platform_Runtime_v1.dbml) | General with Core |
| Commercial | [Commercial_ControlPlane_v2.dbml](commercial/Commercial_ControlPlane_v2.dbml) | [schema.catalog.json](commercial/schema.catalog.json) |
| Education, explicitly included | [Education_v1.dbml](education/Education_v1.dbml) | [schema.catalog.json](education/schema.catalog.json) |
| DeviceManagement | [DeviceManagement_v1.dbml](device_management/DeviceManagement_v1.dbml) | [schema.catalog.json](device_management/schema.catalog.json) |
| Storage | [Storage_v1.dbml](storage/Storage_v1.dbml) | [schema.catalog.json](storage/schema.catalog.json) |
| Media | [Media_v1.dbml](media/Media_v1.dbml) | General with Storage |
| Activity | [Activity_v1.dbml](activity/Activity_v1.dbml) | [schema.catalog.json](activity/schema.catalog.json) |
| Chat | [Chat_v1.dbml](chat/Chat_v1.dbml) | [schema.catalog.json](chat/schema.catalog.json) |
| Realtime | [Realtime_v1.dbml](realtime/Realtime_v1.dbml) | [schema.catalog.json](realtime/schema.catalog.json) |
| Notifications | [Notifications_v1.dbml](notifications/Notifications_v1.dbml) | [schema.catalog.json](notifications/schema.catalog.json) |
| Workspace | [Workspace_v1.dbml](workspace/Workspace_v1.dbml) | [schema.catalog.json](workspace/schema.catalog.json) |

Core DBML describes the schema `core`; the general JSON Core also contains `platform_runtime`. Both files are generated from the actual PostgreSQL after migrations, and are not manually supported.

The current numbers of tables, columns, and relationships are provided in [inventory schema](SCHEMA_REFERENCE.en.md#inventory), which is generated from saved catalogs.

The migration plan creates optional Education and DeviceManagement schemas at `EDUCATION_ENABLED=1`. The Education catalog fixes four external keys of homework assignments to canonical names and attempts to match Activity. Source: [Education migrations](../../apps/backend/migrations/education/), [module instruction](../architecture/EDUCATION_BACKEND.en.md), [Coverage Education](../education-database-coverage.en.md).

[Table and field reference guide](SCHEMA_REFERENCE.en.md) · [Data model](../core-data-model.en.md) · [business processes](../processes/README.en.md)

For updating via existing working PostgreSQL containers:

```powershell
python scripts/database/export_schema.py --plane core
python scripts/database/export_schema.py --plane commercial
python scripts/database/export_schema.py --plane education
python scripts/database/export_schema.py --plane device_management
python scripts/database/export_schema.py --plane storage
python scripts/database/export_schema.py --plane activity
python scripts/database/export_schema.py --plane chat
python scripts/database/export_schema.py --plane realtime
python scripts/database/export_schema.py --plane notifications
python scripts/database/export_schema.py --plane workspace
python scripts/documentation/build-reference.py
python scripts/documentation/build-coverage.py
python scripts/documentation/build-education-coverage.py
npm run check:dbml --prefix scripts/documentation
python scripts/documentation/check-links.py
```

For a isolated stand, indicate the container, database, and role through `--container`, `--database`, and `--user`. The PLATFORM_19_R slice is obtained from separate clean Core databases of Education and Commercial. DBML shows only those columns of external tables that are referenced by FK.

When updating the catalog, the names of applied files and SHA-256 in module logs are checked. `--check` checks file consistency, and `--from-snapshot --check` compares the saved DBML without connecting to PostgreSQL.

Fields `person_id`, `account_id` and `deployment_id` in different databases do not represent the same object. Only real external SQL keys are shown on the diagrams. CHECK constraints, partial indexes, and deferred restrictions are available in DBML notes and full JSON.
