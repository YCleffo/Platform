# Provisioning local Docker deployments

[Русский](PROVISIONING.md) · English

The Control Plane reserves deployments and owns releases, service credentials, entitlements and the `commercial.deployment_operations` queue. Its HTTP process accepts authenticated readiness reports. Only the separate `provisioner-worker` receives the Docker socket. **This socket grants privileged access to the host.**

The local provider requires `APP_ENV=dev|test`, `PROVISIONER_PROVIDER=local-docker` and `mode=dedicated`. It rejects production environments and the `shared` and `on_prem` modes. It does not manage DNS, TLS or cloud resources. The `commercial.deployment_domains.status` field tracks domain state in the Control Plane. Check DNS and TLS separately even when the status is `active`.

## Local environment

The main `compose.yaml` starts neither provisioning nor backups for dedicated deployments. The definitions in `compose.ci.yaml` support builds and tests. A separate deployment needs configured workers, networks and secret mounts. Initial provisioning requires a published release with an OCI reference and exact image digest, plus valid entitlement signing keys.

## Resources and secrets

For each deployment UUID, the provider creates one network and five containers. Before reusing a resource, it checks the name, deployment and role labels, and resource configuration. A conflict blocks the operation.

| Container | Networks |
| --- | --- |
| PostgreSQL | Deployment network and backup network `PROVISIONER_BACKUP_NETWORK` |
| Redis | Deployment network only |
| Core HTTP application | Deployment and control networks |
| Core scheduler | Deployment and control networks |
| Core email worker | Deployment and control networks |

The backup network must exist before provisioning. On a subsequent run, the provider reconnects PostgreSQL to it if necessary. Neither the Control Plane HTTP process nor the three Core processes can access this network.

Each database gets a password generated from 32 random bytes. The password and bootstrap service credentials are stored in `runtime/provisioning-secrets/<deploymentId>/`. The relevant files are mounted read-only in each container. The deployment record holds a `localdev://<deploymentId>/db` reference. Passwords stay out of operation and audit logs. The local store requires Linux and POSIX group 33. Production requires a separate secret management solution.

All three Core processes use the same release image, database and Redis instance for this deployment. Their configuration is limited to an explicit set of values including deployment and release IDs, mode, database and Redis addresses, Control Plane URL, service credential path and public entitlement verification keys. They have no access to the host's `.env` file, the Docker socket or Control Plane database credentials. The provider explicitly disables personal data retention, erasure and cleanup jobs via `CORE_PRIVACY_RETENTION_ENABLED=false`, `CORE_PRIVACY_ERASURE_ENABLED=false` and `CORE_PRIVACY_CLEANUP_ENABLED=false`. It sets `SMTP_HOST=mailpit` and `SMTP_PORT=1025` for the email worker.

## Activation and infrastructure reconciliation

The migration container applies Core SQL migrations only to the deployment's own database. The scheduler and email worker start before the HTTP application. Inside the application container, `php /app/yii runtime:deployment:activate` initializes the deployment, retrieves and verifies the signed entitlements, then waits for Redis and fresh scheduler and email worker heartbeats. `RUNTIME_ACTIVATION_READY_TIMEOUT_SECONDS` accepts 1 to 300 seconds and defaults to 60.

On receipt of the authenticated readiness report, the Control Plane sets the deployment to `active`, provisioning to `ready` and the operation to `succeeded`. The provider then checks `/health/ready`, runs `ops:health backend-scheduler` and `ops:health backend-email-worker`, and checks that the Core containers are running. The first [backup](BACKUP_RESTORE.en.md) is due immediately after activation. Activation does not wait for a dump.

Run the following command in the provisioner worker environment for an unarchived `active` or `suspended` deployment. It needs a current release and a matching reference to the stored secrets. An `update` operation in `pending`, `running` or `retry` blocks reconciliation.

```bash
php /app/bin/console control:deployments:infrastructure:reconcile --deployment-id=<uuid>
```

The command starts stopped resources owned by the deployment, creates missing resources including Redis and the workers, and replaces a verified older HTTP container that lacks dedicated Redis if necessary. Subsequent runs reuse the resources. The command does not apply migrations, change the release or deployment status, or print secrets.

## Provisioning failures

The operation records the attempt count, step, error code and next retry time. Temporary failures trigger exponential backoff capped at one hour. The worker checks for stalled attempts older than ten minutes. On failure before activation, it revokes bootstrap credentials with permission to write deployment status. After a terminal failure it tries to remove only that deployment's resources and secrets. If cleanup fails, the resources remain for operator review. Active deployments are never removed automatically.

## Decommissioning a local deployment

For an unarchived dedicated deployment in the `active` or `suspended` state, request decommissioning and check its status in the configured Control Plane environment.

```bash
php bin/console control:deployments:decommission --deployment-id=<uuid> --confirm-installation-id=<installation-uuid> --idempotency-key=<unique-key>
php /app/bin/console control:deployments:decommission-status --deployment-id=<uuid>
```

In one transaction, the first command queues a `deprovision` operation, suspends the deployment, revokes active service credentials and records an audit event. Reusing the same idempotency key returns the existing operation.

The worker stops the HTTP application, scheduler and email worker, leaving PostgreSQL running for the final backup. Until the backup is verified, the operation stays in `retry` at `final_backup`. Writers remain stopped and the database is preserved. Automatic backups require a running backup worker with `DEPLOYMENT_BACKUP_ENABLED=true`. `DECOMMISSION_BACKUP_CHECK_INTERVAL_SECONDS` controls how often the operation checks for a backup.

The provisioner mounts `backups/` read-only and verifies the published manifest. After verification it removes the five containers and the network, confirms their absence and clears secrets. Before archiving the deployment and disabling its domains it checks the backup evidence again. The domain status `disabled` applies in the Control Plane. DNS records, TLS certificates and backups remain in place. Data subject erasure requests follow a separate process.

## Updating a release

For an active dedicated deployment, `current_release_id` identifies the verified release and `desired_release_id` identifies the requested one. The command queues a release update.

```bash
php bin/console control:deployments:update --deployment-id=<uuid> --release-id=<release-uuid> --idempotency-key=<unique-key>
```

The provider stops writers and waits at `pre_update_backup` for a verified backup tied to this operation. It then applies migrations from the pinned target image and replaces only the HTTP application, scheduler and email worker. The `current_release_id` changes after the new runtime passes verification. A failure does not roll back the database automatically. After configuration changes, recreate long-running containers and check HTTP readiness and both workers separately.
