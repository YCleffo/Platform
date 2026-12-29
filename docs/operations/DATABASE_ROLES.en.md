# PostgreSQL roles and minimum privileges

[Русский](DATABASE_ROLES.md) · English

In local Compose, `scripts/database/migrate.py` connects as the database owner to apply migrations. `scripts/database/provision-runtime-roles.py` provisions access to existing objects for the HTTP applications, workers and schedulers. Core and Commercial use their own connections.

## Role separation

| Role | Purpose | Rights |
| --- | --- | --- |
| Owner (`owner`) | Database and role administration | Manages objects and memberships |
| Migrator (`migrator`) | Applies migrations | `CREATE` and `USAGE` on schemas, object ownership, `ALTER DEFAULT PRIVILEGES` |
| Application (`runtime`) | HTTP and workers | `CONNECT`, `USAGE` on schemas, read and write access to application tables subject to the limits below, `USAGE/SELECT` on sequences and `EXECUTE` on application functions |
| Maintenance (`maintenance`) | Schedulers and lifecycle commands | Inherits the runtime role and receives limited access to audit records |
| Backup (`backup`) | Backups | Separately configured `CONNECT` and read access |

In local Compose the owner also runs migrations. The script revokes previous runtime role memberships, checks `RUNTIME_ROLE != MIGRATION_ROLE` and rejects the administrator role as a runtime identity. The runtime role lacks `CREATE`, `TRUNCATE`, `REFERENCES`, `REPLICATION`, `BYPASSRLS`, access to `pg_read_file` and permission to change migration history.

Set `MAINTENANCE_ROLE` and `MAINTENANCE_PASSWORD` together. Use separate credentials. The runtime role can read and append records in `core.audit_events` and `commercial.audit_events`. The maintenance role also gets `DELETE` for retention jobs and `UPDATE(id)` for `FOR UPDATE` locks. Triggers still reject actual updates. CLI commands check authorization and retention policy.

A database administrator grants or revokes access in `commercial.catalog_operators`, `commercial.financial_operators` and `commercial.privacy_operators`. The application reads these grants. For `SELECT FOR SHARE` in finance and privacy operations it also receives `UPDATE(control_user_id)` on the corresponding two tables. The `operator_identity_immutable` triggers reject writes to that column, including no-op updates. On `commercial.refund_late_conflicts` the application can only read and append evidence.

## New Commercial database

1. Create the database and configure owner and migrator access. The migrator needs permission to create objects and alter the objects it owns. Apply the migrations.
2. Review `SECURITY DEFINER` functions. The script automatically grants execution only on functions that run with the caller's privileges.
3. Run `scripts/operations/provision-db-role.sh` with `SCHEMAS=commercial,public`. It creates or configures the runtime and maintenance roles. In `public`, the runtime role gets `USAGE` on the schema and `SELECT` on the tables.
4. Verify grants and configure the application connections. Use the migrator only for schema changes.

For a manual run, supply `PGADMIN_PASSWORD`, `RUNTIME_PASSWORD` and `MAINTENANCE_PASSWORD` through a protected environment first. This example uses a separate migrator.

```bash
PGHOST=db PGPORT=5432 PGADMIN_USER=platform_owner PGDATABASE=platform_commercial \
SCHEMAS=commercial,public RUNTIME_ROLE=platform_commercial_runtime \
MAINTENANCE_ROLE=platform_commercial_maintenance MIGRATION_ROLE=platform_commercial_migrator \
bash ./scripts/operations/provision-db-role.sh
```

For Core, set `SCHEMAS=core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace`. Add `education,device_management` if [Education](../architecture/EDUCATION_BACKEND.en.md) is installed. In local Compose, `python scripts/database/provision-runtime-roles.py core` discovers these schemas automatically. Use `commercial` for the separate Commercial database or `all` for both. Repeat provisioning after migrations.

The Bash script passes role passwords to `psql` via `\getenv`. Keep Docker command arguments, resolved Compose configuration and `CREATE/ALTER ROLE ... PASSWORD` statements out of logs.

## Verification of rejection

Connect to an isolated copy of Commercial as the runtime role. Only `can_read` should be true in this query.

```sql
SELECT has_schema_privilege(current_user, 'commercial', 'CREATE') AS can_create,
       has_table_privilege(current_user, 'commercial.commercial_accounts', 'SELECT') AS can_read,
       has_table_privilege(current_user, 'commercial.commercial_accounts', 'TRUNCATE') AS can_truncate,
       has_table_privilege(current_user, 'public.doctrine_migration_versions', 'DELETE') AS can_delete_history;
```

CI runs `scripts/ci/db-role-gate.sh core` and `scripts/ci/db-role-gate.sh commercial` against disposable databases. The script checks role attributes and effective privileges. It requires read access to `public.platform_migrations`, `public.doctrine_migration_versions` and each installed `module_migrations` ledger. It rejects write access, including column grants, and permission to create triggers or foreign keys on the ledgers. Set `EDUCATION_ENABLED=1` to include Education and DeviceManagement.

Each negative check runs in a separate transaction that rolls back. DDL, `TRUNCATE`, history deletion, changes to audit records by the runtime role, privilege escalation and `pg_read_file` must fail with `SQLSTATE 42501`. Another code, such as `0A000` from a foreign key constraint, also fails the test. Separate probes exercise maintenance privileges, Commercial operator grants and append-only refund evidence.

Before release, exercise account creation, invitations, membership and billing through HTTP and workers with the actual application roles in an isolated environment.

## Limitations

- If provisioning fails with `already owns database objects`, inspect `pg_namespace.nspowner` and `pg_class.relowner`, including `workspace.module_migrations`. Back up the installation and stop writers before transferring only the confirmed objects to the migration role or owner in a transaction. Provision the roles again and verify the application can read the ledger without changing it.
- The operator switches the application connections. The script never runs `REASSIGN OWNED`. Objects must belong to the migrator or owner.
- Keep the initial Compose setup password separate from application credentials. Do not pass it to HTTP services or workers.
