# Backup and restore

[Русский](BACKUP_RESTORE.md) · English

Automatic local backups are disabled. The main Compose configuration starts no backup worker, restore drill or temporary PostgreSQL instances. Configure production backups separately and verify a restore before release.

## Format and verification

Use a PostgreSQL custom-format archive (`pg_dump -Fc`). Check that the file is nonempty, verify SHA-256 and run `pg_restore --list`. Test an actual restore as well. Dumps contain personal data, password hashes and encrypted MFA factors. Apply the installation’s access and encryption policies.

The `infra/backup` worker publishes a manifest after checking the dump. It verifies the size and digest and creates a checkpoint backup before an update or removal of a dedicated installation. Configure the worker as part of deployment.

## Cold backups of volumes

If a coordinated provider snapshot is unavailable, schedule a short maintenance window for a cold backup. Stop incoming traffic and background writers, then shut down PostgreSQL and the object store cleanly. Include the entire PostgreSQL cluster directory and both provider data and metadata for self-managed S3. An ordinary file archive of a running PostgreSQL instance cannot guarantee a consistent backup.

Store encrypted archives and checksums separately from the key. Restore into empty, isolated volumes using compatible PostgreSQL and S3 versions. Keep external delivery off. Compare roles, row counts, business totals and the complete S3 inventory, including checksums, versions and delete markers. Keep application secrets in the secret store. Use separate credentials for recovery tests.

## Recover Core without the source database

Use a separate isolated Compose project with an empty PostgreSQL instance, the required roles and compatible application and schema versions. Disable user access, outbound integrations, email and workers. Set a new name with `-IsolatedDatabase`. The script creates the database from `template0`, restores the dump in a single transaction and refuses to replace an existing database. It never connects to the source database. Before replaying erasures, `replay` authenticates the journal and checks coverage against the restored records. Obtain `$trustedHash` from an independent registry. This mode rejects `-Force` and `-AllowLiveRestore`.

```powershell
./scripts/restore-db.ps1 -Target Core -DumpPath C:/secure/core.dump -IsolatedDatabase recovery_core -ErasureJournalPath C:/secure/current.journal -JournalSha256 $trustedHash
./scripts/restore-db.ps1 -Target Core -DumpPath C:/secure/core.dump -IsolatedDatabase inspection_core -QuarantineOnly
```

If erasure was never configured or the verified journal is unavailable, the second command is for offline inspection in quarantine only. The snapshot cannot prove that no erasure happened after it was taken. Check independent evidence. Keep traffic, messaging and workers off until reconciliation and separate authorization to resume service. Resolve replay errors and rerun the journal on the recovered database. The script does not switch connection settings. Production environments still require `-ConfirmProductionRestore`.

## Replace an existing database

`scripts/restore-db.ps1` requires an explicit dump path and target database. Stop HTTP services and all background workers for the affected application first. Production also requires `-ConfirmProductionRestore`.

For Core, regularly export the encrypted journal of completed erasures outside the snapshots. Refresh it after stopping writes. Pin the latest digest in a separate trusted recovery registry. Both export and replay require an active `PRIVACY_AUTOMATION_ACCOUNT_ID` system account, the installation ID and the key of the active destruction evidence policy.

```powershell
$sealed = docker compose run --rm --no-deps -T backend-scheduler php yii privacy/erasure/journal export
if ($LASTEXITCODE -ne 0) { throw 'Journal export failed' }
Set-Content -LiteralPath C:/secure/current.journal -Value $sealed -Encoding ascii
Get-FileHash C:/secure/current.journal -Algorithm SHA256
```

For restore, obtain `$trustedHash` from the independent registry. If journal freshness is uncertain, keep the instance isolated. Before replacing the live database, the script authenticates the journal and checks that it covers known completed erasures. After restore, Core replays missing erasures through the existing executor. The source system has already decided on the destruction, so periods and legal bases from the older snapshot are not evaluated again. Active legal holds are checked. Every erasure is committed on its own. The command prints the number of replayed erasures and of resources that did not exist in the snapshot yet, and lists unresolved cases with a reason. It fails when there are any: fix the cause and replay the journal, keeping the instance isolated until then. Unfinished parts of a case return as planned work. If the original database is unavailable, restore to an isolated environment and apply the latest confirmed journal before switching traffic.

```powershell
./scripts/restore-db.ps1 -Target Core -DumpPath C:/secure/core.dump -ErasureJournalPath C:/secure/current.journal -JournalSha256 $trustedHash -Force -AllowLiveRestore
./scripts/restore-db.ps1 -Target Control -DumpPath C:/secure/commercial.dump -Force -AllowLiveRestore -ConfirmProductionRestore
```

The commands replace data in the selected database. Before restarting HTTP and background workers, check the migration history, constraints, financial snapshots and personal data erasures. Apply migrations [separately](SAFE_DATABASE_UPGRADE.en.md).

Git and project ZIP archives exclude local dumps and environment files. Backup retention must account for legal holds. Removing a backup alone does not erase personal data from every system.

## Restore drills in CI

In the Core and Commercial jobs, `scripts/ci/database-restore-drill.sh` checks Compose labels and the test database name. The backup worker writes an archive and manifest to temporary storage, verifies SHA-256 and restores the archive to a separate database on the disposable PostgreSQL server. GitHub Actions records the drill result for the tested commit.

## Production operations

1. Agree on the recovery point and time objectives (RPO and RTO), schedule, retention, encryption and access. Configure a separate backup worker or external backup service and point-in-time recovery (PITR). The main Compose configuration does not start them.
2. When Education is enabled, back up private files consistently with the database snapshot. `pg_dump` contains only file metadata. After restoring, verify authenticated downloads, file sizes and SHA-256 digests.
3. Rehearse recovery, including PITR, reconciliation of financial snapshots and replay of erasures completed since the backup. Verify these before reopening traffic. Test delivery of backup failure alerts.

See [Education storage](../architecture/EDUCATION_BACKEND.en.md) and [erasure after recovery](../architecture/RETENTION_ERASURE.en.md).

## S3 objects

Keep the PostgreSQL dump and corresponding S3 objects in a coordinated encrypted backup. Schedule copies to external storage. See [S3 backup and restore](STORAGE_02.en.md).
