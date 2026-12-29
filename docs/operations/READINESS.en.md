# Platform release criteria

[Русский](READINESS.md) · English

Use `/health/live` to verify that the process responds. Use `/health/ready` to decide whether to route traffic to the service. Both services return HTTP 200 with `ok` or HTTP 503 with `not_ready` for the readiness check.

| Path | Core | Commercial |
| --- | --- | --- |
| `/health/ready` | Checks key tables, Redis and recent heartbeats from the scheduler and email worker when enabled. With `MEDIA_WORKER_REQUIRED=true`, the media worker must also be enabled and responsive | Checks key Commercial tables and recent heartbeats from the scheduler and outbox worker when enabled |
| `/health` | Checks PostgreSQL connectivity and a subset of Core and Runtime tables. It may succeed while Redis or background processes are unavailable | Runs the same check as `/health/ready` |
| `/health/storage` | Checks access to the configured Storage and Education buckets. Returns HTTP 503 and a reason code on failure. Runs separately from Core readiness | No such route |

Use the [PostgreSQL catalogs](../database/README.en.md) to compare the full schema. Monitor S3 separately. An object storage outage alone should never restart Core or prevent sign-in.

The admin diagnostics page shows superadministrators the free and total capacity of the filesystem containing the Core `runtime` directory. The restricted `GET /api/core/diagnostics/disk` returns byte counts with `Cache-Control: no-store`. It returns HTTP 503 when the filesystem cannot be measured. Public readiness probes are independent of these values. S3, database, and other mount capacities use their own metrics.

## Before release

1. Require a successful CI run for the exact release commit. Include Core, Commercial, cross-service integration, documentation, browser scenarios and images. Confirm browser test data isolation in a fresh full run.
2. Exercise HTTP and background processes under their application roles in the target environment. Verify permitted operations and check that denied operations return the expected SQLSTATE. See [PostgreSQL roles](DATABASE_ROLES.en.md).
3. Record the exact image digests. Fix high and critical vulnerabilities with available patches. Any residual risk still requires a [decision by the security owner](IMAGE_SECURITY.en.md).
4. Test actual SMTP and YooKassa integrations, TLS, DNS, secrets and the reverse proxy. Mailpit and simulated payments cover only the test configuration.
5. Run a [restore drill](BACKUP_RESTORE.en.md), including point-in-time recovery (PITR). Verify monitoring, background jobs and recovery after a restart. Follow the [database upgrade procedure](SAFE_DATABASE_UPGRADE.en.md).
6. Approve the personal data configuration and deployment documents. Exercise the expected data volumes against the agreed service objectives.

For [Education](../architecture/EDUCATION_BACKEND.en.md), check its schema, role permissions and consistent recovery of both the database and private files.

Configure an external alert channel and test delivery. Agree on service level objectives (SLOs), the recovery point objective (RPO) and the recovery time objective (RTO) for the installation. See [metrics and alerts](SLO.en.md).
