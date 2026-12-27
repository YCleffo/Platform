# M2M service authentication

[Русский](M2M_SERVICE_AUTHENTICATION.md) · English

Human and machine security subjects are separated. The human `Account` uses existing sessions and requires active `Person`; accounts `service` and `system` cannot use this entry. Machine authentication Core returns `ServiceIdentity`, not `AuthenticatedIdentity`. Machine authentication Control Plane returns `DeploymentIdentity`, not the Control User session. Core Account and Control User are different security subjects.

## Account details and transportation

Core credentials belong only to service or system accounts; Control Plane credentials — to the installation. The databases, secrets, authority domains, and lifecycles are independent; there are no cross-database external keys or automatic secret synchronization. A random 32-byte cryptographic secret is returned only upon creation and replacement. Both databases store only its SHA-256 hash. The public UUID `credentialId` and the secret form `Authorization: Service <credentialId>.<secret>`.

Checking the hash by comparison with a fixed time, status, and record date, current owner status. Invalid attempts are limited by existing frequency mechanisms. `last_used_at` is updated as much as possible not more than once per minute.

Replace atomically makes previous data ineligible and creates new ones with the same permissions. For Control Plane, the new expiration date is taken from `CONTROL_DEPLOYMENT_CREDENTIAL_TTL_DAYS`; overdue or revoked data does not apply. Revocation is irreversible. Type `system` does not grant implicit privileges. Machine routes use separate authentication services and explicitly check authority boundaries.

## Authorization and Management

Basic Core domains: `runtime.entitlements.read`, `runtime.entitlements.apply`, `usage.report`, `deployment.status.write`. Control Plane domains: `entitlements.read`, `usage.write`, `deployment.status.write`. Registries reject unknown codes and allow future ones only after explicit registration. Authentication uses a list of authoritys from the account data itself.

Administrative Core API shows metadata for `core.service_credentials.read`; creation, replacement, and revocation require `core.service_credentials.manage`. The list contains only ID, account data identifier and owner, authorities, status, and lifecycle timestamps. Creation and replacement show the original secret once. Existing roles do not receive permissions automatically.

Audit events: `service_credential.created`, `.rotated`, `.revoked`; Resource ID — account data identifier, metadata contain only Account ID and authority codes. Secrets and hashes are excluded. Each successful M2M request does not create a separate audit record.

## Storage and deletion

Core `auth/cleanup` deletes metadata for revoked, replaced, and expired account data in limited amounts after `AUTH_SERVICE_CREDENTIAL_RETENTION_DAYS`, typically 90 days. In Control Plane, the `service_credential` category is configured via `CONTROL_PRIVACY_RETENTION_DAYS`. Audit lifecycle events follow audit storage rules. Machine account data is not included in personal data exports. The original secret is never stored.

## Data usage receipt

`POST /api/m2m/usage` receives installation account data for Control Plane with `usage.write`, only while the installation is active and not archived. `Authorization: Service <credentialId>.<secret>`, `Idempotency-Key`, and JSON `{"featureCode":"some.feature","delta":1}` are transmitted — exactly two fields. The installation and commercial account are determined by the server from account data. The response contains only `featureCode`, `mode`, `used`, `limit`, `remaining`, `exhausted`.

`ApplyUsageDelta` checks subscription, quotas, and account rules. The key retention space includes installation-source. A successful usage record does not create a separate audit event or outgoing queue for each request.

## Signing rights transfer

`GET /api/m2m/entitlements/latest` Control Plane requires `entitlements.read` and returns exactly `documentBase64`, `signatureBase64`, `keyId`. `POST /api/m2m/runtime/entitlements/apply` Core requires local service data with `runtime.entitlements.apply` and the same three JSON fields. The local installation identifier is taken from Core, not from the request.

Signed data version 1 contains exactly `documentVersion`, `sequence`, `installationId`, `issuedAt`, `validFrom`, `validUntil`, `deploymentStatus`, `features`. Core verifies Ed25519 over precise decoded bytes before application. Unknown or revoked key is rejected.

`RUNTIME_ENTITLEMENT_TRUSTED_KEYS` is set as a JSON representation of key identifiers in `{"publicKeyBase64":"...","status":"trusted"}` or with status `"revoked"`. Multiple identifiers allow changing keys. An empty trust registry prohibits all documents. Core stores the exact canonical bytes as base64 in the existing JSONB image and provides capabilities only from the latest active verified applied image.

## Initial account data and installation synchronization

`control:deployments:provision:start --deployment-id=<uuid>` provides installation account data with `entitlements.read`, `usage.write`, `deployment.status.write` and a final deadline of `CONTROL_DEPLOYMENT_CREDENTIAL_TTL_DAYS`. An incorrect or missing deadline blocks preparation. The original secret appears only in a single JSON output of the command.

For the new environment are set `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE`, `APP_ENV`, `APPLICATION_VERSION`, `PLATFORM_RELEASE_ID`, and `PLATFORM_RELEASE_CHANNEL`. The initial activation point `runtime:deployment:activate` creates a local installation, synchronizes signed permissions, and reports the applied sequence number as ready. `runtime:installation:init` creates a single local entry `provisioned` or confirms the exact repeat; identity conflict blocks the action.

Specify `CONTROL_PLANE_URL` and `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF=env:VARIABLE_NAME` where the specified variable contains `<credentialId>.<secret>`. In PostgreSQL Core, the secret is not stored. Status report and `runtime:entitlements:sync` allow the same reference `env:VARIABLE_NAME` through `RuntimeSecretResolver`. Synchronization directly triggers the acquisition of the Control Plane document and the local `EntitlementApplier`; only the applied sequence number is displayed.

Commercial transactions and financial history are not rolled back when the client installation is temporarily unavailable. It preserves the last active local document within its duration. After restoration, the next authenticated request receives the last signed sequence; a precise repetition does not produce a second effect, and the old sequence does not restore previous rights.

The Core application container does not store persistent state for this acceptance boundary: its restart with available PostgreSQL should preserve data and allow the scheduler or rights synchronization to continue. Restarting PostgreSQL, restoring to a specific time, and emergency recovery are separate conditions of production reliability.

Then the environment sends `POST /api/m2m/deployment/status` with service data and `deployment.status.write`. The successful body contains exactly `status` with value `ready` and a positive `entitlementSequence`; the error is exactly `status` with value `failed` and a machine `errorCode`, for example `runtime.bootstrap_failed`. The installation identity is determined solely by the credentials.

When background workers are unavailable the runtime reports `runtime.background_workers_not_ready`. Repeating the same failure code with valid permissions returns `failed` without changing the completion time. A different failure code for the completed operation is rejected.

Status report is accepted only for the executing preparation operation and the last issued document of its installation. On the first success, the same transaction deletes `deployment.status.write`; `entitlements.read` and `usage.write` remain. A repeat with the same last sequence returns `already_ready` without a new audit or authority change. The old or incorrect number is rejected.

`control:deployments:credential:status --deployment-id=<uuid>` indicates `expiresAt` and `daysUntilExpiry` as the only active secret-free records. `control:deployments:credential:rotate --deployment-id=<uuid>` atomically removes them and once returns new `credentialId.secret`, preserving current permissions and assigning a new expiration date. Ambiguity of active data blocks the operation. After replacement, the operator updates the external secret source and restarts or recreates the reading environment process. The Control Plane does not edit the deleted files and containers.
