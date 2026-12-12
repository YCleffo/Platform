# Release, update, and rollback Platform

[Русский](RELEASE.md) · English

The document describes the actual release sequence. It does not replace the owner's decision regarding production release.

## Versions

- The Product version installation entry is set via Commercial release entry and transmitted to Core as `APPLICATION_VERSION`; `PLATFORM_RELEASE_ID` and `PLATFORM_RELEASE_CHANNEL` indicate a specific release. These values are included in the backup manifest and health/deployment metadata.
- Product version does not match the database schema version, OpenAPI version, wire-version of Agent IPC, and backup format version. Each of these contracts is versioned separately.
- Agent package version (`Platform.Service`, `Platform.Agent`) is a component version and does not replace product version. The IPC wire-version remains `1`.
- The production tag and final version are assigned by the owner after capture. Before that, release artifacts are collected from commit SHA and do not receive a production tag.

## Release order

1. Preflight: clean working directory, alignment of local HEAD and `origin/main`, green mandatory GitHub Actions.
2. Backup: PostgreSQL Core/Commercial and SeaweedFS at [BACKUP_RESTORE.md](BACKUP_RESTORE.en.md).
3. Artifact verification: immutable image digests, checksums, signatures where a certificate exists.
4. Deployment: new backend, workers, scheduler, frontend, and Control Plane.
5. Migration: only forward, existing migration files are not edited.
6. Healthcheck and smoke: `/api/health`, `/health`, input, organization, Messenger, Storage, Billing.
7. Acceptance: mandatory browser and API scenarios.
8. Rollback or recovery upon failure.

## Rollback

Docker image rollback does not roll back the database schema. For irreversible migrations, forward-fix or restoration from a verified backup is used in a single environment. The decision to roll back is made before new data is written to a incompatible schema. Old frontend assets are not deleted until the rollback window is completed; the Service Worker is updated through the new build version and should not deliver an outdated shell after the release.

## Limitations

- Core and Control Plane are updated synchronously: Core receives financial notifications via `GET /api/m2m/billing/events`; when rolling back, only the Core endpoint remains compatible, and the unprocessed cursor does not lose events.
- The production signing certificate is missing from the repository; unSigned Agent artifacts must be explicitly identified. The actual signature is considered BLOCKED until the certificate is provided.
- The actual LogonUI acceptance of Credential Provider is performed only in a permitted Windows VM; the DLL build and Unit tests do not replace it.
- The CI job `billing-periodic` runs the [automatic renewal cycle](../../apps/frontend/scripts/e2e-periodic-billing.mjs) with the Commercial API, PostgreSQL and the scheduler. The shared test clock affects only the isolated PHP and PostgreSQL processes. The [test transport](../../apps/control-plane/tests/Support/BrowserProviderTransport.php) simulates YooKassa responses, including declines and outages.
- External integration verification requires a dedicated YooKassa test shop with a test key and recurring payments enabled. Without a confirmed test shop, external provider acceptance remains blocked. Never use production credentials for this verification.
