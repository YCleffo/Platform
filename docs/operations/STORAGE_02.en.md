# Object Storage S3

[Русский](STORAGE_02.md) · English

## Local execution

For a new local Windows installation, open PowerShell in the repository root and run one command at a time. Stop on any error. The [generator](../../scripts/dev/storage02/s3-config.py) creates a matching pair of files, `runtime/s3/seaweedfs.json` and `runtime/s3/s3.env`. If you already use external S3, keep its settings and skip this local setup.

```powershell
python scripts/dev/storage02/s3-config.py
$env:COMPOSE_FILE = 'compose.yaml;compose.s3.yaml;compose.storage.yaml'
$env:COMPOSE_ENV_FILES = '.env,runtime/s3/s3.env'
./scripts/first-start.ps1
```

The [first-start script](../../scripts/first-start.ps1) prepares the root `.env` before Compose reads its configuration. It then waits for SeaweedFS, creates missing buckets, configures CORS, applies migrations and checks storage access from Core. The second file in `COMPOSE_ENV_FILES` overrides the root S3 settings. Keep both files in `runtime/s3` and the `platform_seaweedfs_data` volume across restarts. In each new PowerShell session, repeat both `$env:COMPOSE_*` assignments before running Compose, migrations or upgrades. With the default Linux path separator, replace `;` with `:` in `COMPOSE_FILE` only.

For the new volume or after a change `S3_CORS_ORIGINS`, run the configuration separately. Compose will wait for SeaweedFS and delete the one-time container after exit. The normal launch uses the already configured buckets.

```powershell
docker compose run --rm -T s3-init
```

```powershell
docker compose --profile control up -d --no-build --pull never
docker compose ps
```

For the first deployment, you need to collect images from the current source code. `postgres` has `pull_policy: build`; `--no-build --pull never` retains the already collected image on a normal restart and does not initiate additional PostgreSQL build.

Verify the API readiness on `/health/storage` at the configured Core port. The web interface uses the API address from Vite configuration.

Binary uploads `/api/storage/files`, `/api/device-agent/storage/file` and `/api/media/upload/*` are not buffered by the overall JSON limit: the API reads them streamedly and checks `S3_UPLOAD_MAX_BYTES` or the Media limit during transmission. The reverse proxy must have `MAX_UPLOAD_SIZE` not less than the actual limit, otherwise a large upload will be rejected at the edge.

The SeaweedFS 4.53 version is locked with digest. The `runtime/s3` directory contains closed credentials; the `scripts/dev/storage02/s3-config.py` generator does not overwrite existing configuration pairs. The application has rights only to two buckets; the initializer uses a separate account. CORS allows only the listed frontend origins. For Vite on `http://127.0.0.1:5173`, add this address to `S3_CORS_ORIGINS` if only `http://localhost:5173` is specified in the existing installation. The SeaweedFS administrative ports are not exposed. The published S3 port is bound to loopback; an additional network `s3_endpoint` is needed for host port binding, `s3_net` for internal backend access. The service listens to both networks.

Local profile uses static keys for SigV4 and signed URLs. The SeaweedFS message about the missing STS key relates to the release of temporary sessions and does not hinder these operations in itself. The readiness of downloads is verified by bucket initialization and real S3 transfer. [Initialization of STS in SeaweedFS 4.53](https://github.com/seaweedfs/seaweedfs/blob/4.53/weed/s3api/s3api_server.go#L2858-L2947).

## Document list and cart

`GET /api/storage/files?folder=&offset=0` reads the student space root. `folder` accepts a relative path without a trailing slash. `items` contains up to 50 files directly in the folder, `nextOffset` indicates the next page, and `folders` contains sorted full paths of direct subfolders. Without `folder` the API still returns a flat list with old structure.

`GET /api/storage/files/{id}` returns metadata for a document selected in [Workspace search](../architecture/WORKSPACE_ARCHITECTURE.en.md). It uses the current session and `X-Platform-Organization`. Storage rechecks the student link, membership, file ownership and processing restrictions. Reading neither provisions a space nor exposes the object key. Preview and download still require a Storage ticket.

`DELETE /api/storage/files` moves a document into an existing Workspace cart, without deleting its versions and binary objects. A request with `path` preserves the response `{path, deleted: true}`. The new client also passes `fileId` from the listing, so that a duplicate file with the same name is not deleted, and receives `trashItemId` for `POST /api/workspace/trash/{id}/restore`. File changes, cart updates, Workspace audit, and events are atomically committed. The retention period applies according to the current Workspace policy.

Restoration returns the original version chain and adds the file back into the used quota. When a name is occupied, it causes a conflict, and when `renameOnConflict: true` is explicitly specified, it selects a free name. If space or file count limit is reached, the document remains in the cart.

## VPS and external S3

For the external provider, basic Compose is used and all `S3_*` variables from `.env.example`; local `compose.s3.yaml` and `compose.storage.yaml` are not connected. For local SeaweedFS on VPS, all three files are used. Example native Caddy: `infra/s3/Caddyfile.example`; domain/DNS/TLS and `S3_PUBLIC_ENDPOINT=https://...` are configured before the signed URL is issued. The URL is signed immediately for public host, substitution of host after signing is prohibited. Public HTTP in production is rejected.

Before release, you need to check the actual DNS/TLS, CORS, the output URL from a external Windows computer, bucket accessibility, disk space, and creating backup copies from the VPS.


## Backup and restoration

Executable runner: `scripts/storage/backup.py`. Need Docker, Python, and PHP with sodium. The secret key is a separate file exactly 32 bytes outside the copy directory. Do not place the key next to the archive, and do not send it to Git. Limit access to the key file with the backup operator account.

Set `$approvedBackupDays` to the number of days in the approved backup retention policy. Pass it explicitly when creating each snapshot. The utility defaults to 30 days when the option is omitted. Production retention requires separate approval.

```powershell
python scripts/storage/backup.py backup --backend platform-backend --postgres platform-postgres --database platform --user platform_app --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key --retention-days $approvedBackupDays
```

The copy contains encrypted `pg_dump -Fc`, encrypted objects, and a list of these objects. From the DB snapshot take versions of files Storage, files and subdirectories of the homework directory Education, the latest favicon, ready originals and Media variants, including those restored from the basket. The PostgreSQL snapshot is retained until completion. The normal background cleanup considers the overall advisory lock. The size and SHA-256 are verified by the DB metadata. For historical Media variants without SHA-256 in the DB, the size is checked, and the measured SHA-256 is written into the authenticated archive and compared during restoration. `READY` appears only after success. Encryption is authenticated secretstream with a mandatory FINAL tag. Corruption and substitution are rejected.

This is not a complete list of all buckets. Before transferring or cleaning up, separately inventory and save the items not listed in the DB image, their S3 version, and deletion markers. Take a system-wide copy during the agreed window without records, or with a verified agreed image from the provider. Signed URLs, unfinished downloads, and local Documents cannot be restored using this runner.

To restore, prepare a **new** backend container, directed to the new database name and new empty S3 buckets. The backend should be able to access the target PostgreSQL. Start it up:

```powershell
python scripts/storage/backup.py restore --backend restore-backend --postgres restore-postgres --database platform_restored --user restore_owner --directory C:\secure-backups\snapshot-NEW --key-file C:\private\storage.key --erasure-journal C:\secure\current.journal --journal-sha256 $trustedHash --executor-account $systemAccountId
```

Runner refuses the existing DB, checks the target name in backend, ciphertext, and then the size and SHA-256 of each restored object. Another existing object is not overwritten. Archives taken before the Media inclusion in reservation do not contain its binary data. A separate bucket snapshot is required for them. After restoration, verify runtime/maintenance roles permissions, update endpoint/credentials, and cancel old unfinished transfers if the original multipart sessions were not restored. Unverified Documents on the Agent are retained for re-transfer.

The encrypted manifest records `retainUntil` based on `--retention-days`. Restore rejects archives outside this window. Before deployment, configure storage lifecycle expiration subject to legal holds, replication and separate key storage. After object verification the script replays erasures using the active system account `$systemAccountId`. See [journal and digest preparation](BACKUP_RESTORE.en.md). Keep the instance isolated if a check fails.

## Migration and object cleanup

```powershell
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --report=/private/report-NEW.json
docker exec platform-backend php yii storage:migrate-objects --module=storage --source=/explicit/old/files --apply --report=/private/apply-NEW.json
docker exec platform-backend php yii storage:cleanup
docker exec platform-backend php yii education:cleanup-objects
docker exec platform-backend php yii media:cleanup
```

Education migration requires a build that includes the Education metadata provider. The inventory includes retained files of deleted homework assignments. The command stops before copying if the provider is missing. For Education, indicate `--module=education` and its previous directory. The default migration only checks; a missed, damaged or unrecognized source means error. Application deployment is repetitive and confirmed by ledger and full SHA-256; sources are never automatically deleted. Storage and Education use S3, filesystem fallback is removed. The temporary limited spool during check/export is not a permanent backend storage.

Storage queues the key in `storage.object_cleanup` in the same transaction that changes the metadata. Permanent trash deletion and upload cancellation can process the key immediately after commit. If the object store is unavailable or the operation was part of an outer transaction, the key remains queued for `storage:cleanup` or the scheduler job, if enabled. Replaced Media variants and unfinished uploads observe a grace period.

The `storage_cleanup` job is off by default because it permanently deletes objects from the accumulated queue. Review the queue and the backup, then set `STORAGE_CLEANUP_ENABLED=true`. Every `STORAGE_CLEANUP_INTERVAL_SECONDS` seconds (default 3600) it processes up to `STORAGE_CLEANUP_BATCH_LIMIT` entries (default 100) from each of `storage.binary_cleanup` and `storage.object_cleanup`, respecting `not_before`. The separate `storage:cleanup` command performs the full orphan scan.

For read-only inventory, enable `STORAGE_ORPHAN_SCAN_ENABLED=true` (off by default). The `storage_orphan_scan` job counts unreferenced objects and incomplete multipart uploads older than one day using the same reference checks. It leaves queues and transfer states untouched. Every `STORAGE_ORPHAN_SCAN_INTERVAL_SECONDS` seconds (default 60) it reads one page of up to `STORAGE_ORPHAN_SCAN_BATCH_LIMIT` entries (default 100, maximum 1000). The cursor stays in the scheduler process. Restart or failure starts a new pass.

Background job status shows the running count for the current pass. Scheduler logs include `pages`, `orphans` and `complete`. The count is provisional until the scan reaches the end and emits `complete=true`. Object keys and S3 continuation tokens stay private.

Before deleting bytes, Storage honors the backup lock and checks references with their owners. Originals, variants, pending transfers, the site icon and Education files are protected. Checks include the Education schema even when the module is disabled. A failed check preserves the object. A cancelled or expired Media upload releases its reference only for the pairs `CANCELLED / cancelled_by_user` and `EXPIRED / upload_expired`.

`media:cleanup` finishes jobs that exhausted their attempts and closes expired upload sessions. The operator schedules both commands and sets policies for retention, backup placement, legal holds and disaster recovery.
