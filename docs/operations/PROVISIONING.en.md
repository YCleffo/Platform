# Preparation of local Docker installations

[Русский](PROVISIONING.md) · English

The infrastructure is managed by a separate `provisioner-worker`. The HTTP process Control Plane manages the reservation of installations published in releases, the continuous `commercial.deployment_operations`, account data, permissions, and authenticated transition to readiness. It has no access to the Docker socket. This access is only available for the background process; **the Docker socket provides privileged infrastructure capabilities**.

The provider is limited by `APP_ENV=dev|test`, `PROVISIONER_PROVIDER=local-docker`, `mode=dedicated`. Production environments `shared` and `on_prem` are blocked. DNS, TLS, and cloud resources are not managed. Local isolated installations support secure forward update as described below; automatic rollback and production/cloud updates are not supported.

## Local environment status

Preparation process is off and not part of the main Compose. It creates separate resources for isolated installations; it is not used in the current local environment. CI retains build definitions in `compose.ci.yaml` to verify images and infrastructure contracts.

For a separate installation, a published immutable release with exact image hash, signature, and verified reservation is required. No dependency ensures no chance of skipping the control backup or failing to report readiness.

The following describes the contract of the preserved provider. Before deployment in CI, a separately verified configuration of the handler, reservation, networks, and secret connections is required. `compose.ci.yaml` contains the definitions for building and testing, but is not a production deployment.

## Resource and secret boundaries

```text
Dedicated installation
├── PostgreSQL
├── Redis
├── HTTP application
├── Scheduler
└── Mail worker
```

For each UUID of the installation, the handler owns one network and five containers with defined names: PostgreSQL, Redis, HTTP application, Core scheduler, and email handler. Each resource has installation tags and roles. All three Core processes use the same exact release image, DB and Redis installations. PostgreSQL connects to the installation and reservation networks; Redis only to the installation network; Core to both the installation and management networks. Core does not receive Docker socket or reservation network. Name conflict blocks actions.

Each installation has a separate DB and a random 256-bit random password. The password and initial M2M credentials are located in `runtime/provisioning-secrets/<deploymentId>/` and are connected to the relevant containers only for reading. In Control Plane, only a reference `localdev://<deploymentId>/db` is stored; the original secrets never enter the operation, audit, or log. The local file schema is permitted only during development and testing, and requires Linux with POSIX group 33. The unsupported node fails before secrets are written. CI checks real groups and permissions in the test Linux image of Control Plane. The production deployment requires an external secret repository.

To all Core processes, a single explicitly permitted configuration set is passed: installation and release identifiers, selected mode, DB and Redis addresses, URL Control Plane, reference to the service secret, and trusted public keys for permissions. The `.env` node file and Control Plane DB credentials are not connected. Automatic actions involving personal data are disabled without a policy for a specific installation. The migration container applies the SQL Core mechanism **only to the DB of its own installation** until activation. The scheduler and email process start earlier than the HTTP application.

After infrastructure preparation, `php /app/yii runtime:deployment:activate` is called within the application. The command initializes the installation, obtains and verifies signed permissions, waits for Redis and fresh scheduler/payment signals no longer than `RUNTIME_ACTIVATION_READY_TIMEOUT_SECONDS`, then sends an authenticated readiness report. Only the Control Plane status route assigns `active` to the installation; operations are `succeeded`. After that, the provider checks `/health/ready`, both commands `ops:health`, and continues operation of all Core containers. Active installation includes healthy mandatory background processes.

For an existing active or paused local isolated installation, execute `php /app/bin/console control:deployments:infrastructure:reconcile --deployment-id=<uuid>` in the background preparation process environment. The command adds missing Redis and handlers, starts the stopped own resources, and replaces the verified previous HTTP container without a isolated Redis in an immutable environment. It does not output secrets, does not change deployment, does not apply migrations, and does not change the installation status. The repeat uses the already prepared topology.

Backup processor uses `PROVISIONER_BACKUP_NETWORK` to access PostgreSQL dedicated installations. Customized processors and network must exist before preparation: the main Compose no longer contains a profile `backup`. The new DB is connected to the network; upon repetition, the missing connection is restored. The application and HTTP Control Plane are not connected to this network. After successful activation, the backup period begins immediately; the activation itself does not wait for a dump. Current boundaries and restoration: [backup copies](BACKUP_RESTORE.en.md).

`commercial.deployment_domains.status` — status of reservation and process. Even `active` **does not prove DNS or TLS availability**. Infrastructure check does not indicate their readiness from this field; this is the next step in domain management.

## Error handling

The operation stores a limited number of attempts, the machine error code, the step and the time for the next repetition. Time errors repeat with a limited exponential delay. A dependent attempt is restored after ten minutes; old initial data are recalled before repetition. A persistent error causes the installation to fail. Before successful activation, cleaning only removes the own resources; the active installation is not automatically removed.

## Safe removal of local installation

For active or paused unarchived isolated installations during development/testing, the following commands are in effect. They are executed within separately configured Control Plane and preparation handler environments, and these environments are not configured:

```bash
php bin/console control:deployments:decommission --deployment-id=<uuid> --confirm-installation-id=<installation-uuid> --idempotency-key=<unique-key>
php /app/bin/console control:deployments:decommission-status --deployment-id=<uuid>
```

The first command only creates a persistent operation `deprovision`. The same transaction pauses the installation, revokes all active service accounts, and adds one audit event. The same disablement key returns the previous operation.

Then the background process stops HTTP, scheduler, and email until the last backup, leaving PostgreSQL running for its creation. After verifying the evidence, all six own resources are deleted. Next, the secrets are cleared, the installation is archived, and domain lines are disabled. Without the last copy, the operation remains in `retry` at `final_backup`, the writing processes are halted, the DB is saved. A retry is safe after a failure at any step.

Automatic execution of the last copy requires a working processor with `DEPLOYMENT_BACKUP_ENABLED=true`. The preparation process connects `backups/` only for reading and verifies the published manifest; it does not generate the dumps itself. The frequency of checking the pending operation is set by `DECOMMISSION_BACKUP_CHECK_INTERVAL_SECONDS`. Production environment and other modes are blocked.

Remove installation does not delete records DNS/TLS, does not perform deletion by request of the subject, and does not delete copies immediately. The domain status `disabled` indicates the Control Plane state, not DNS deletion.

## Safe update of the release

For active selected installation `current_release_id` — confirmed working release, `desired_release_id` — requested. `control:deployments:update` creates a permanent update operation. The provider stops recording processes, requires a fresh verified copy, starts migrations from the stabilized target image, and replaces only the application, scheduler, and email. `current_release_id` changes only after verification of the new environment. A failed update preserves data and does not automatically roll back the DB.

## Verification of background processes

Console handlers have a separate verification `ops:health`. HTTP availability considers the freshness of signals and mandatory tasks. An HTTP check error does not replace the console process verification; after configuration change, permanent containers are recreated.
