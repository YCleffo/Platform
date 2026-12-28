# PostgreSQL roles and minimum privileges

[Русский](DATABASE_ROLES.md) · English

In local Compose, `scripts/database/migrate.py` connects as the database owner to apply migrations. `scripts/database/provision-runtime-roles.py` provisions access to existing objects for the HTTP applications, workers and schedulers. Core and Commercial use their own connections.

## Role separation

| Role | Purpose | Rights |
| --- | --- | --- |
| Owner (`owner`) | Mastery of the database and role management | `CREATEDB`, membership management; not used by application |
| Migrator (`migrator`) | Application of migrations | `CREATE`/`USAGE` on schemas, object ownership, `ALTER DEFAULT PRIVILEGES` |
| Application (`runtime`) | HTTP, handlers, and scheduler | `CONNECT`, `USAGE` on diagrams, `SELECT/INSERT/UPDATE/DELETE`, `USAGE/SELECT` on sequences, `EXECUTE` on application functions |
| Maintenance (`maintenance`) | Controlled life cycle and cleaning commands | Individual credentials; inherits the application role and receives limited lifecycle rights for auditing; not the owner or migrator |
| Backup (`backup`) | Backup copying | `CONNECT`, reading; separate account data |

Application role does not receive `CREATE`, `TRUNCATE`, `REFERENCES`, `REPLICATION`, `BYPASSRLS`, owner/migrator role membership, access to `pg_read_file`, `doctrine_migration_versions` modification, and migration history table. The script explicitly revokes all application role memberships and requires `RUNTIME_ROLE != MIGRATION_ROLE`.

`MAINTENANCE_ROLE` and `MAINTENANCE_PASSWORD` are set together and separately from the application role and owner. A regular application role does not receive UPDATE/DELETE/TRUNCATE for immutable audit. Administrative access is used only with lifecycle policy checks and CLI authority.

A database administrator grants or revokes access in `commercial.catalog_operators`, `commercial.financial_operators` and `commercial.privacy_operators`. The application reads these grants. For `SELECT FOR SHARE` in finance and privacy operations it also receives `UPDATE(control_user_id)` on the corresponding two tables. The `operator_identity_immutable` triggers reject writes to that column, including no-op updates. On `commercial.refund_late_conflicts` the application can only read and append evidence.

## New Commercial database

1. Create the database and roles for owner, migrator, and application using the administrator.
2. Issue membership in the owner role of the schema to the migrator and perform migrations.
3. Check and, if necessary, revoke `SECURITY DEFINER` from functions created by a non-migrator.
4. Start `scripts/operations/provision-db-role.sh` for schemas `commercial` and `public`. `public` contains `doctrine_migration_versions`; the application role receives only `USAGE` and `SELECT`, without DML and DDL.
5. Connect the application with an application role, migrator only for the migration step.

Example:

```bash
PGHOST=db PGPORT=5432 PGADMIN_USER=platform_owner PGDATABASE=platform_commercial \
SCHEMAS=commercial,public RUNTIME_ROLE=platform_commercial_runtime \
RUNTIME_PASSWORD='...' MIGRATION_ROLE=platform_commercial_migrator \
bash ./scripts/operations/provision-db-role.sh
```

For Core, schemas `core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace` and individual roles are used. Passwords and membership are not stored in the repository; `RUNTIME_PASSWORD` is transferred from the secret store. The script reads the password inside `psql` through `\getenv`, not as process arguments; production DDL logs must not include text `CREATE/ALTER ROLE ... PASSWORD`.

After installation of Education, add `education,device_management` in `SCHEMAS` and repeat the permission issuance with the previous owner's account data, application roles, and service roles. The application role has access only to read all logs in `module_migrations`. Installation order: [server side of Education](../architecture/EDUCATION_BACKEND.en.md).

## Verification of rejection

On a isolated copy, perform the operation from the application role:

```sql
CREATE TABLE commercial.should_fail (id int); -- ERROR: permission denied for schema commercial
TRUNCATE commercial.commercial_accounts;       -- ERROR: permission denied
ALTER TABLE commercial.commercial_accounts ADD COLUMN x int; -- ERROR
DELETE FROM public.doctrine_migration_versions; -- ERROR
SELECT pg_read_file('/etc/passwd');            -- ERROR
```

Then repeat the business operations (account creation, invitations, membership, payments) from the application role. The result is recorded in the issuance evidence, not in the working database.

Commercial: `SELECT` script has been verified on a separate Commercial: `commercial` database, while `CREATE TABLE`, `TRUNCATE` and `DELETE FROM public.doctrine_migration_versions` complete `permission denied`. CI `scripts/ci/db-role-gate.sh core|commercial` verification performs this on isolated databases: it creates a separate application role, verifies `rolsuper/rolcreatedb/rolcreaterole/rolbypassrls = 0`, explicitly verifies `has_schema_privilege`/`has_database_privilege`/`has_table_privilege`, allows reading of the application table, and requires `TRUNCATE`, deletion of migration history (`public.platform_migrations` in Core, `public.doctrine_migration_versions` in Commercial) and `pg_read_file`. Each rejection must be `SQLSTATE 42501` and executed in a rollback transaction; `0A000` (e.g., FK constraint), syntax/connection errors, and unexpected success make the verification fail. This is a role verification, not a proof of all HTTP/processors scenarios; the full lifecycle under the application role remains a mandatory release verification.

## Limitations

- If provisioning fails with `already owns database objects`, inspect `pg_namespace.nspowner` and `pg_class.relowner`, including `workspace.module_migrations`. Back up the installation and stop writers before transferring only the confirmed objects to the migration role or owner in a transaction. Provision the roles again and verify the application can read the ledger without changing it.
- The script does not automatically switch the working installation: this is an operator’s conscious action.
- Existing objects must belong to the migrator or owner; `REASSIGN OWNED` is not executed automatically. ```
- User password for initial Compose setup remains a local secret and should not be used in a production application.
