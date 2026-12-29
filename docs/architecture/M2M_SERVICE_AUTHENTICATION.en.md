# M2M service authentication

[Русский](M2M_SERVICE_AUTHENTICATION.md) · English

A human `Account` uses a sign-in session and requires an active `Person`. Accounts of type `service` or `system` cannot sign in this way. Core authenticates machines as `ServiceIdentity` and humans as `AuthenticatedIdentity`. The Control Plane authenticates deployments as `DeploymentIdentity`. A Core Account and a Control User are separate identities.

## Credentials and transport

Core credentials belong to service or system accounts. Control Plane credentials belong to deployments. The two databases have independent secrets, scopes and lifecycles. There are no cross-database foreign keys or automatic secret synchronization. Each service returns a random 32-byte secret only on creation or rotation and stores only its SHA-256 hash. Send the public UUID `credentialId` and the secret as `Authorization: Service <credentialId>.<secret>`.

Both services compare hashes in constant time and check credential status, expiry and the current owner state. Rate limits apply to all authentication attempts. Each 60-second window allows up to 120 requests per client key and 300 per credential ID. The services update `last_used_at` on a best-effort basis at most once per minute.

Rotation atomically marks the previous credential as `rotated` and issues a replacement with the same scopes. Core preserves the original expiry. The Control Plane calculates a new expiry from `CONTROL_DEPLOYMENT_CREDENTIAL_TTL_DAYS`. Expired and revoked credentials are invalid. Revocation is idempotent. The `system` account type conveys no implicit privileges. Machine endpoints authenticate separately and check the scopes required by each operation.

## Scopes and administration

Core registers `runtime.entitlements.read`, `runtime.entitlements.apply`, `usage.report` and `deployment.status.write`. The Control Plane registers `entitlements.read`, `usage.write` and `deployment.status.write`. Both registries reject unknown scopes until explicitly registered. Authorization uses the scopes granted to the credential.

The Core administration API requires `core.service_credentials.read` to list metadata and `core.service_credentials.manage` to create, rotate or revoke credentials. The list contains only the record ID, credential ID, owner ID, scopes, status and lifecycle timestamps. Creation and rotation reveal the secret once. The migration registers the permissions without assigning them to existing roles.

Core records `service_credential.created`, `service_credential.rotated` and `service_credential.revoked`. The credential ID identifies the resource. Audit metadata contains only the account ID and scopes. Secrets and hashes stay private. Successful M2M calls do not generate individual authentication audit events.

## Retention and cleanup

Core runs [`auth/cleanup`](CORE_BACKEND.en.md#authentication-data-cleanup) to delete revoked, rotated and expired credentials in batches after the retention period, 90 days by default. In the Control Plane, `CONTROL_PRIVACY_RETENTION_DAYS` sets the period for `service_credential`. Any active hold in `commercial.privacy_holds` suspends cleanup for this category. Audit events have separate retention periods. Personal data exports exclude service credentials.

## Reporting usage

The Control Plane endpoint `POST /api/m2m/usage` requires `usage.write` and an active, unarchived deployment. Send `Authorization: Service <credentialId>.<secret>`, `Idempotency-Key` (1 to 200 printable ASCII characters excluding spaces) and up to 2048 bytes of `application/json`. The body contains exactly two fields, for example `{"featureCode":"some.feature","delta":1}`. The credential identifies the deployment and commercial account. Successful responses contain only `featureCode`, `mode`, `used`, `limit`, `remaining` and `exhausted`.

`ApplyUsageDelta` checks the subscription and quota. `delta` must be a nonzero integer. A `counter` can only increase. A `gauge` can also decrease as long as the result stays between zero and the limit. Idempotency keys are scoped to the source deployment. Retrying the same payload returns the stored quantity without applying the change again. Reusing the key for a different payload returns 409. A successful usage write creates no individual audit or outbox event.

## Delivering signed entitlements

The Control Plane endpoint `GET /api/m2m/entitlements/latest` requires `entitlements.read` and returns exactly `documentBase64`, `signatureBase64` and `keyId`. The Core endpoint `POST /api/m2m/runtime/entitlements/apply` requires a local credential with `runtime.entitlements.apply` and those same three JSON fields. Core resolves the installation ID locally.

Version 1 of the signed document contains exactly `documentVersion`, `sequence`, `installationId`, `issuedAt`, `validFrom`, `validUntil`, `deploymentStatus` and `features`. Core verifies the Ed25519 signature over the exact decoded bytes before applying the document. It rejects unknown and revoked keys.

`RUNTIME_ENTITLEMENT_TRUSTED_KEYS` maps key IDs to JSON objects such as `{"publicKeyBase64":"...","status":"trusted"}`. Mark revoked keys with `"revoked"`. Multiple IDs support rotation. An empty registry rejects all documents. Core stores the canonical bytes as base64 in the JSONB snapshot. On read, it rechecks the signature, installation, current sequence, validity period and `active` status. An empty document with no expiry and no subscription grants no features.

## Bootstrap credentials and deployment synchronization

`control:deployments:provision:start --deployment-id=<uuid>` issues a deployment credential with `entitlements.read`, `usage.write` and `deployment.status.write`. Set `CONTROL_DEPLOYMENT_CREDENTIAL_TTL_DAYS` to a value from 1 to 365 days. A missing or invalid lifetime blocks provisioning. The command prints the secret once in its JSON output.

Set `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE`, `APP_ENV`, `APPLICATION_VERSION`, `PLATFORM_RELEASE_ID` and `PLATFORM_RELEASE_CHANNEL`. `runtime:installation:init` creates a single local `provisioned` record or confirms that all six values match. A conflict stops the operation. `runtime:deployment:activate` performs the same initialization, synchronizes entitlements, waits for Core readiness and reports the applied sequence.

Set `CONTROL_PLANE_URL` and `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF=env:VARIABLE_NAME`. The process environment variable `VARIABLE_NAME` holds `<credentialId>.<secret>`. Only when `APP_ENV=dev` or `APP_ENV=test` does `RuntimeSecretResolver` also accept `file:/run/provisioning-secrets/deployment_credential`. Status reporting and `runtime:entitlements:sync` use the same reference. Synchronization retrieves the document, applies it with `EntitlementApplier` and prints `entitlementSequence`. Core keeps the secret out of PostgreSQL.

A temporary deployment outage leaves Commercial transactions and financial history intact. Core continues to use the last applied document within its validity period. Once connectivity returns, synchronization requests the latest signed version. An exact replay leaves state unchanged. An older sequence cannot restore previous entitlements.

Core stores installation state and signed snapshots in PostgreSQL. After an application restart with an available database, scheduling and entitlement synchronization use that saved state. See [backup and restore](../operations/BACKUP_RESTORE.en.md) for database recovery.

The deployment sends `POST /api/m2m/deployment/status` with up to 4096 bytes of JSON. A success report contains exactly `status` set to `ready` and a positive integer `entitlementSequence`. A failure report contains exactly `status` set to `failed` and a machine-readable `errorCode` up to 120 characters long. The credential identifies the deployment.

Core attempts to report `runtime.entitlement_sync_failed` if synchronization fails and `runtime.background_workers_not_ready` if readiness times out. `RUNTIME_ACTIVATION_READY_TIMEOUT_SECONDS` accepts 1 to 300 seconds and defaults to 60. Activation still fails if delivery of the failure report is unsuccessful. Reporting `failed` always requires `deployment.status.write`. Repeating the same error code returns `failed` without changing the completion time. A different code for a completed operation is rejected.

The first `ready` requires a running provisioning operation, all three scopes and the latest valid document with `active` status for this installation. In one transaction Commercial sets `current_release_id` to `desired_release_id`, completes the operation, records an audit event and retains only `entitlements.read` and `usage.write`. With those two scopes a replay of the current sequence returns `already_ready` without another audit event. Old or incorrect sequence numbers are rejected.

`control:deployments:credential:status --deployment-id=<uuid>` prints `credentialId`, `scopes`, `expiresAt` and `daysUntilExpiry` without the secret. Exactly one valid credential must have both `entitlements.read` and `usage.write` on a deployment that is neither archived nor decommissioned. `control:deployments:credential:rotate --deployment-id=<uuid>` atomically replaces it and returns `credential` in the format `<credentialId>.<secret>` once, along with `expiresAt` and `scopes`. Update the external secret source and restart or recreate processes that read it from the environment. The Control Plane leaves files and containers on the remote deployment untouched.
