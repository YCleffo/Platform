# Reservation and restoration

[Русский](BACKUP_RESTORE.md) · English

Automatic local reservation is turned off. The main Compose does not run the copy processor, restoration process, or temporary PostgreSQL. Reservation of the production installation should be configured separately and verified through restoration before release.

## Format and verification

Use the special PostgreSQL format (`pg_dump -Fc`). Check that the size is non-zero, SHA-256, and `pg_restore --list`. The absence of an error during file creation does not confirm its recoverability. The dump contains personal data, password hashes, and encrypted MFA factors; access and encryption are determined by the installation policy.

The `infra/backup` handler publishes a manifest after checking the dump, verifies the size and hash, and creates a backup copy before updating or deleting the selected installation. Connect the handler to the deployment configuration.

## Cold backups of volumes

If the provider’s agreed backup is not available, you can agree a short window and create a copy of the stopped volumes. First, stop incoming traffic and background writers, then properly terminate PostgreSQL and the object store. The PostgreSQL volume archive must include the entire cluster directory, and the self-managed S3 archive should include both the data and metadata from the provider. Copying files from running PostgreSQL using a regular archiver is not a reservation.

Store the encrypted archives and check sums separately from the key. Restore the archives into empty isolated volumes with compatible versions of PostgreSQL and S3, without external delivery. Verify roles, line numbers, domain endings, and the full S3 listing, including object check sums, versions, and deletion markers. Application configuration secrets remain in a secret repository. Use separate accounts on the test environment.

## Recover Core without the source database

Use a separate isolated Compose project with an empty PostgreSQL instance, the required roles and compatible application and schema versions. Disable user access, outbound integrations, email and workers. Set a new name with `-IsolatedDatabase`. The script creates the database from `template0`, restores the dump in a single transaction and refuses to replace an existing database. It never connects to the source database. Before replaying erasures, `replay` authenticates the journal and checks coverage against the restored records. Obtain `$trustedHash` from an independent registry. This mode rejects `-Force` and `-AllowLiveRestore`.

```powershell
./scripts/restore-db.ps1 -Target Core -DumpPath C:/secure/core.dump -IsolatedDatabase recovery_core -ErasureJournalPath C:/secure/current.journal -JournalSha256 $trustedHash
./scripts/restore-db.ps1 -Target Core -DumpPath C:/secure/core.dump -IsolatedDatabase inspection_core -QuarantineOnly
```

If erasure was never configured or the verified journal is unavailable, the second command is for offline inspection in quarantine only. The snapshot cannot prove that no erasure happened after it was taken. Check independent evidence. Keep traffic, messaging and workers off until reconciliation and separate authorization to resume service. Resolve replay errors and rerun the journal on the recovered database. The script does not switch connection settings. Production environments still require `-ConfirmProductionRestore`.

## Restore a working database

`scripts/restore-db.ps1` requires a specific path and explicit indication of the target database. Stop HTTP and all background processes of the corresponding application before execution. For production environments, an additional parameter `-ConfirmProductionRestore` is required.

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

This is a data replacement for the specified database. After restoration, the migration history, restrictions, financial statements, and deletion of personal data are verified; HTTP and background processors are started after this verification. Migrations are applied [as a separate operation](SAFE_DATABASE_UPGRADE.en.md).

Local dumps and environment materials are excluded from Git and project ZIP. The deletion policy for copies must consider storage duration and legal prohibitions on destruction; deletion of a copy does not constitute destruction of personal data in all systems.

## Verification of restoration in CI

In Core and Commercial tasks, the `scripts/ci/database-restore-drill.sh` team verifies the Compose tags and the name of the test database. The regular processor writes the archive and manifest to a temporary file system, checks the SHA-256, and restores the archive into a separate database within a one-time test PostgreSQL. The results of verification for each SHA are stored in GitHub Actions.

## Production operation

1. Confirm RPO/RTO, schedule, retention period, encryption and access; connect a separate copy processor or external reservation and restoration mechanism at PITR time. The main Compose does not run them.
2. For enabled Education, save bytes of closed files along with the agreed database state; `pg_dump` contains only file metadata. Verify restoration of downloads with matching SHA-256, size, and active authentication.
3. Perform restoration training, including PITR, comparison of financial snapshots and re-elimination after copy date until traffic return; check notification delivery when reservation fails.

See [Education storage](../architecture/EDUCATION_BACKEND.en.md), [Elimination after restoration](../architecture/RETENTION_ERASURE.en.md).

## S3 objects

Save the PostgreSQL dump and S3 object bytes in an agreed encrypted copy. Set the copying schedule to external storage. [S3 copying and restoration](STORAGE_02.en.md).
