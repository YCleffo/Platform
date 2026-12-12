# Release conditions Platform

[Русский](READINESS.md) · English

`/health/live` only checks the process. `/health/ready` checks the database schema, Redis, and the freshness of scheduler/email/media workers with heartbeat enabled; it does not perform S3 requests and should not depend on the availability of the object storage. S3 availability is checked separately via `/health/storage` to prevent degradation of Storage from restarting the backend and blocking authentication, Messenger, and Education.

The admin diagnostics page shows superadministrators the free and total capacity of the filesystem containing the Core `runtime` directory. The restricted `GET /api/core/diagnostics/disk` returns byte counts with `Cache-Control: no-store`. It returns HTTP 503 when the filesystem cannot be measured. Public readiness probes are independent of these values. S3, database, and other mount capacities use their own metrics.

Before production operation on the production line, it is necessary:

1. Obtain a fully successful CI release with the released SHA: Core, Commercial, intersystem checks, documentation, browser scenarios, and images. Confirm the configured isolation of browser test data with a new full deployment.
2. Check the HTTP and background processes roles in the target environment: business operations are allowed, prohibited actions are rejected with the appropriate SQLSTATE. See [roles](DATABASE_ROLES.en.md).
3. Obtain the latest inventory of precise hashes of all images, and fix high/critical severity vulnerabilities. The remaining risk **is not accepted**: [solution by images](IMAGE_SECURITY.en.md).
4. Check real SMTP and YooKassa, TLS/DNS, secrets, and incoming proxy. Mailpit and provider simulation do not confirm external integration.
5. Complete the training on restoration, including PITR, confirm monitoring, background processes, and restoration after restart: [copies](BACKUP_RESTORE.en.md), [database update](SAFE_DATABASE_UPGRADE.en.md).
6. Confirm the production configuration of personal data and deployment documents; perform load testing with actual volumes and agreed SLOs.

For Education, verify the schema, role permissions, and agreed database and closed file restoration. [Configuration for Education](../architecture/EDUCATION_BACKEND.en.md).

For visibility, configure the external notification channel and verify delivery. Confirm the target SLO, RPO, and RTO for deployment. [Metrics and alerts](SLO.en.md).
