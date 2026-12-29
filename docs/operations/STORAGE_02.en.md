# S3 object storage

[Русский](STORAGE_02.md) · English

## Local setup

For a new local Windows installation, open PowerShell in the repository root and run one command at a time. Stop on any error. The [generator](../../scripts/dev/storage02/s3-config.py) creates a matching pair of files, `runtime/s3/seaweedfs.json` and `runtime/s3/s3.env`. If you already use external S3, keep its settings and skip this local setup.

```powershell
python scripts/dev/storage02/s3-config.py
$env:COMPOSE_FILE = 'compose.yaml;compose.s3.yaml;compose.storage.yaml'
$env:COMPOSE_ENV_FILES = '.env,runtime/s3/s3.env'
./scripts/first-start.ps1
```

The [first-start script](../../scripts/first-start.ps1) prepares the root `.env` before Compose reads its configuration. It then waits for SeaweedFS, creates missing buckets, configures CORS, applies migrations and checks storage access from Core. The second file in `COMPOSE_ENV_FILES` overrides the root S3 settings. Keep both files in `runtime/s3` and the `platform_seaweedfs_data` volume across restarts. In each new PowerShell session, repeat both `$env:COMPOSE_*` assignments before running Compose, migrations or upgrades. With the default Linux path separator, replace `;` with `:` in `COMPOSE_FILE` only.

Run the initializer separately for a new volume or after changing `S3_CORS_ORIGINS`. Compose waits for SeaweedFS and removes the one-off container when the command exits. Routine restarts reuse the configured buckets.

```powershell
docker compose run --rm -T s3-init
```

```powershell
docker compose --profile control up -d --no-build --pull never
docker compose ps
```

Build the images from the current source for the first deployment. The `postgres` service has `pull_policy: build`. On subsequent starts, `--no-build --pull never` reuses the existing images and avoids rebuilding PostgreSQL.

Check `/health/storage` on the configured Core port. The web client uses the API address configured in Vite.

The API streams binary uploads to `/api/storage/files`, `/api/device-agent/storage/file` and `/api/media/upload/*` outside the JSON body buffer. It enforces `S3_UPLOAD_MAX_BYTES` or the Media limit during transfer. Set `MAX_UPLOAD_SIZE` on the reverse proxy to at least the largest permitted upload size. A smaller value causes the proxy to reject large requests before they reach the API.

Compose pins SeaweedFS 4.53 by image digest. Protect the credentials in `runtime/s3`. The generator `scripts/dev/storage02/s3-config.py` preserves existing configuration files. The application can access only its two buckets. The initializer uses a separate account. CORS allows the listed frontend origins. For Vite at `http://127.0.0.1:5173`, include that origin in `S3_CORS_ORIGINS` even if `http://localhost:5173` is already listed. Administrative ports stay private. SeaweedFS listens on both `s3_endpoint` for the S3 port bound to host loopback and `s3_net` for internal backend access.

The local profile uses static keys for SigV4 and presigned URLs. A SeaweedFS warning about a missing STS key concerns temporary sessions. Static keys still work. Check bucket initialization and run an actual S3 transfer to verify uploads. See [STS initialization in SeaweedFS 4.53](https://github.com/seaweedfs/seaweedfs/blob/4.53/weed/s3api/s3api_server.go#L2858-L2947).

## Document listing and Trash

`GET /api/storage/files?folder=&offset=0` lists the root of the student’s space. Use a relative path without a trailing slash for `folder`. The response contains up to 50 direct files in `items`, the next page offset in `nextOffset` and the sorted full paths of immediate subfolders in `folders`. Omitting `folder` returns the flat listing.

`GET /api/storage/files/{id}` returns metadata for a document selected in [Workspace search](../architecture/WORKSPACE_ARCHITECTURE.en.md). It uses the current session and `X-Platform-Organization`. Storage rechecks the student link, membership, file ownership and processing restrictions. Reading neither provisions a space nor exposes the object key. Preview and download still require a Storage ticket.

`DELETE /api/storage/files` moves a document to Workspace Trash and retains its versions and binary objects. A request with `path` alone returns `{path, deleted: true}`. The current client also sends the `fileId` from the listing. This protects a replacement file at the same path if the request is replayed. The response includes `trashItemId` for `POST /api/workspace/trash/{id}/restore`. Storage commits the file change, Trash entry, Workspace audit entry and events in one transaction. Workspace retention policy governs the entry.

Restoring a file recovers its version history and counts it against the quota again. A name collision causes a conflict unless the caller passes `renameOnConflict: true` to choose an available name automatically. If the file would exceed the storage or file count limit, it stays in Trash.

## VPS and external S3

For an external provider, use the base Compose file with the applicable `S3_*` settings from `.env.example`. Add `compose.s3.yaml` and `compose.storage.yaml` only when running SeaweedFS on the VPS. See `infra/s3/Caddyfile.example` for a native Caddy configuration. Set up the domain, DNS, TLS and `S3_PUBLIC_ENDPOINT=https://...` before issuing URLs. Signing uses the public host. Changing the host invalidates the signature. Production rejects public HTTP endpoints.

Before release, verify DNS, TLS, CORS, access to a presigned URL from an external Windows machine, bucket permissions, free disk space and transfer of backups off the VPS.


## Backup and restore

Run `scripts/storage/backup.py` with Docker, Python and PHP with sodium. Keep the 32-byte key file outside the archive directory. Restrict key access to the backup operator and keep the key out of Git.

Set `$approvedBackupDays` to the number of days in the approved backup retention policy. Pass it explicitly when creating each snapshot. The utility defaults to 30 days when the option is omitted. Production retention requires separate approval.

```powershell
python scripts/storage/backup.py backup --backend platform-backend --postgres platform-postgres --database platform --user platform_app --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key --retention-days $approvedBackupDays
```

The archive encrypts the `pg_dump -Fc` dump, the objects and their inventory. The [backup bridge](../../apps/backend/bin/storage-backup-bridge.php) reads Storage file versions, Education files and homework attachments when their tables exist, the current favicon, and `READY` Media originals and variants, including those recoverable from Trash. It holds the PostgreSQL snapshot until the backup finishes. Background cleanup honors the shared advisory lock. The tool checks size and SHA-256 against database metadata. For older Media variants without a stored digest, it checks the size, records the computed SHA-256 in the authenticated archive and verifies it on restore. The tool writes `READY` only after success. Authenticated secretstream encryption requires a final tag and rejects truncation and tampering.

The archive covers objects referenced by the snapshot. Before migrating or cleaning up, inventory and back up any other objects, S3 versions and delete markers separately. For a consistent cross-system backup, pause writes during the agreed window or use a verified consistent provider snapshot. This tool cannot restore presigned URLs, unfinished uploads or local Documents.

To restore, prepare a **new** backend container configured for a new database name and empty S3 buckets. Check that the backend can reach the target PostgreSQL instance, then run the restore command.

```powershell
python scripts/storage/backup.py restore --backend restore-backend --postgres restore-postgres --database platform_restored --user restore_owner --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key --erasure-journal C:\secure\current.journal --journal-sha256 $trustedHash --executor-account $systemAccountId
```

The restore tool refuses to overwrite an existing database. It checks the backend target name and encrypted data, then verifies each restored object’s size and SHA-256 digest. It does not overwrite a different existing object. Archives created before Media was included in backups require a separate snapshot of the Media bucket. After restoring, verify runtime and maintenance role permissions, update endpoints and credentials, and cancel unfinished transfers if the original multipart sessions are missing. The Agent keeps unconfirmed Documents for retransmission.

The encrypted manifest records `retainUntil` based on `--retention-days`. Restore rejects archives outside this window. Before deployment, configure storage lifecycle expiration subject to legal holds, replication and separate key storage. After object verification the script replays erasures using the active system account `$systemAccountId`. See [journal and digest preparation](BACKUP_RESTORE.en.md). Keep the instance isolated if a check fails.

## Migration and object cleanup

```powershell
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --report=/private/report-NEW.json
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --apply --report=/private/apply-NEW.json
docker exec platform-backend php yii storage:cleanup
docker exec platform-backend php yii education:cleanup-objects
docker exec platform-backend php yii media:cleanup
```

With Education enabled, run `education:cleanup-objects` separately. It handles up to 100 expired pending transfers and up to 100 queued keys per call. It can postpone deletion while references remain and records `s3_delete_failed` on a failed attempt. Check the `expired` and `deleted` counts and the remaining rows in `education.object_cleanup` with `completed_at IS NULL`. The command can exit successfully with pending keys. Neither `storage_cleanup` nor `media_cleanup` drains this queue.

Education migration requires a build with the Education metadata provider. The inventory includes retained files from deleted homework assignments. The command stops before copying if the provider is missing. For Education, pass `--module=education` and its former source directory. The default run checks the source. Missing, corrupt or unaccounted files cause an error. Applying the migration again is safe. The tool verifies the ledger and full SHA-256 digest and leaves all source files in place. Storage and Education use S3 exclusively. Verification and export can use a bounded temporary spool.

Storage queues the key in `storage.object_cleanup` in the same transaction that changes the metadata. Permanent trash deletion and upload cancellation can process the key immediately after commit. If the object store is unavailable or the operation was part of an outer transaction, the key remains queued for `storage:cleanup` or the scheduler job, if enabled. Replaced Media variants and unfinished uploads observe a grace period.

The `storage_cleanup` job is off by default because it permanently deletes queued objects. Review the queue and backup before setting `STORAGE_CLEANUP_ENABLED=true`. Every `STORAGE_CLEANUP_INTERVAL_SECONDS` seconds (default 3600) it processes up to `STORAGE_CLEANUP_BATCH_LIMIT` entries (default 100) from each of `storage.binary_cleanup` and `storage.object_cleanup`, respecting `not_before`. The manual `storage:cleanup` command scans for unreferenced objects, queues them and runs cleanup.

For read-only inventory, enable `STORAGE_ORPHAN_SCAN_ENABLED=true` (off by default). The `storage_orphan_scan` job counts unreferenced objects and incomplete multipart uploads older than one day using the same reference checks. It leaves queues and transfer states untouched. Every `STORAGE_ORPHAN_SCAN_INTERVAL_SECONDS` seconds (default 60) it reads one page of up to `STORAGE_ORPHAN_SCAN_BATCH_LIMIT` entries (default 100, maximum 1000). The cursor stays in the scheduler process. Restart or failure starts a new pass.

Background job status shows the running count for the current pass. Scheduler logs report pages read in `pages` and candidates in `orphans`. Counts remain provisional while `complete=false`. The last page produces `complete=true`. Object keys and S3 continuation tokens stay private.

Before deleting bytes, Storage honors the backup lock and checks references with their owners. Originals, variants, pending transfers, the site icon and Education files are protected. Checks include the Education schema even when the module is disabled. A failed check preserves the object. A cancelled or expired Media upload releases its reference only for the pairs `CANCELLED / cancelled_by_user` and `EXPIRED / upload_expired`.

`media:cleanup` finishes jobs that exhausted their attempts and closes expired upload sessions. The operator schedules both commands and sets policies for retention, backup placement, legal holds and disaster recovery.
