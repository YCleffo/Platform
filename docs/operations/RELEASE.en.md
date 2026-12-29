# Releasing, updating and rolling back Platform

[Русский](RELEASE.md) · English

This procedure covers release preparation and deployment. The owner approves the production release.

## Versions

- During deployment, Commercial passes `APPLICATION_VERSION`, `PLATFORM_RELEASE_ID` and `PLATFORM_RELEASE_CHANNEL` to Core. The [backup script](../../infra/backup/backup.sh) records `applicationVersion` and `releaseId` in the manifest, defaulting to `unversioned` and `null` if the corresponding variables are absent. The release channel is separate from the manifest.
- The database schema, OpenAPI, Agent IPC protocol and backup format have independent versions.
- `Platform.Service` and `Platform.Agent` have their own package versions. The [local IPC protocol](../../apps/agent/Service/Protocol/IpcProtocol.cs) uses version `1`. The [agent identifier](../../apps/agent/Service/Protocol/AgentIdentity.cs) in heartbeat messages is `platform-agent/1.1`.
- The owner assigns the final version and production tag after acceptance. Until then, identify builds by commit SHA.

## Release order

1. Confirm a clean working tree, a match between `HEAD` and `origin/main`, and successful completion of all required GitHub Actions jobs for that commit.
2. Verify image digests, artifact checksums and signatures where a signing certificate is available. Check migration history against the target release image.
3. Follow the [database upgrade procedure](SAFE_DATABASE_UPGRADE.en.md) to pause traffic and writes to PostgreSQL and S3. Take a [consistent backup](BACKUP_RESTORE.en.md) and verify recovery in isolation.
4. Apply new migrations for the installed modules and provision application and scheduler roles. Keep writes paused if either step fails.
5. Start the updated servers, Realtime, workers and schedulers. Check `/health/live` and `/health/ready` directly on [Core](../../apps/backend/config/common/routes.php) and, when installed, [Commercial](../../apps/control-plane/src/Infrastructure/Http/HealthController.php). For S3 also check `/health/storage` on Core.
6. Deploy the frontend with the same modules enabled. Check sign-in and navigation between the organization, Drive, chats, notifications and settings. With Commercial enabled, also check the cabinet and billing.
7. Complete the required browser and API scenarios before resuming user traffic. Follow the rollback or recovery procedure if a check fails.

## Rollback

Rolling back a Docker image leaves the database schema in place. For an irreversible migration, either apply a corrective migration or restore a verified backup in isolation. Decide before accepting new writes to an incompatible schema. Keep old frontend assets until the rollback window closes. Check that the service worker updates with the new build and serves the expected application shell.

## Limitations

- Coordinate Core and Control Plane releases. When rolling back Core alone, verify that the previous version can read `GET /api/m2m/billing/events`, including the recipient binding. Core processes each event and advances the binding’s cursor in one transaction. If the binding changes, synchronization resumes on the next cycle. Check that processing continues from the last saved cursor.
- Keep the production signing certificate outside the repository. Clearly label unsigned Agent builds. A signed release requires the owner’s certificate.
- Test the Credential Provider on the LogonUI sign-in screen in a dedicated Windows VM with the owner’s permission. Building the DLL and running unit tests cannot verify Windows sign-in.
- The CI job `billing-periodic` runs the [automatic renewal cycle](../../apps/frontend/scripts/e2e-periodic-billing.mjs) with the Commercial API, PostgreSQL and the scheduler. The shared test clock affects only the isolated PHP and PostgreSQL processes. The [test transport](../../apps/control-plane/tests/Support/BrowserProviderTransport.php) simulates YooKassa responses, including declines and outages.
- External integration verification requires a dedicated YooKassa test shop with a test key and recurring payments enabled. Without a confirmed test shop, external provider acceptance remains blocked. Never use production credentials for this verification.
