# Core server application architecture

[Русский](CORE_BACKEND.md) · English

## Dependency direction

Person, Account and other typical Core use cases follow this call chain.

```text
HTTP handler -> application command or use case -> repository interface
                                                       -> PostgreSQL adapter -> core.*
```

HTTP handlers parse requests and format responses. Adapters in `Infrastructure` usually handle SQL, type casts, enums, JSONB and row mapping. Exceptions include `HealthAction`, which checks the database directly, and `ListAuditEventsAction`, which runs its own list and count queries. Application services such as `AccountSettingsService` use an injected Yii `ConnectionInterface` for transactions.

## Core API

Alongside authentication and sessions, Core exposes APIs for Person, PersonContact, Account, Role, Permission, the module registry, system and module settings and feature flags. Managing configuration requires explicit permissions. `GET /api/public/config` exposes public system settings. Sign-in and public branding have their own public routes.

A Yii Core Account, a Control User and a Commercial Account represent distinct identities. Accounts with `account_type` set to `service` or `system` cannot sign in with a human password. See [M2M service authentication](M2M_SERVICE_AUTHENTICATION.en.md) for credential hashing, scopes, expiry, rotation, revocation and `last_used_at`.

A password, Google OIDC, Telegram OIDC or a WebAuthn Level 3 passkey can satisfy the first factor. `AuthenticationFlowService` applies account and MFA rules. Only `SessionIssuer` issues opaque access and refresh tokens once all required factors have passed. External sign-in, explicit account linking and passkey ceremonies use distinct challenge purposes.

After the first factor, `must_change_password` blocks a regular session until the user completes a one-time password change challenge. A signed-in user changing their own password must supply the current password and recent proof of identity. Core updates the Argon2id hash and security stamp, revokes other sessions, records an audit event and queues a mandatory email.

Core version 2 settings, consent, notifications, and presence are described in adjacent architectural documents. Managing non-system roles requires `core.rbac.manage`; system roles and the last super-administrator rule are separately protected. Modules register their permission codes via their own migrations.

Public Account responses omit `security_stamp`, lockout and sign-in details, creator and approver metadata and credentials. The authentication API keeps token and password hashes and internal challenge secrets private. Settings reject secret-like keys, including nested JSON keys. Public configuration exposes only rows with `system_settings.is_public = true` and excludes database metadata, module settings and flag configuration.

`core.modules` records module metadata and enablement state. Module code and domain rules live in the application. `FeatureFlagService` accepts a stable subject selected by the caller. For gradual rollouts to signed-in users, the caller supplies the account UUID. Rollout decisions are independent of HTTP identity extraction, IP addresses, User-Agent, email, phone numbers, session tokens and device fingerprints.

## Validation and pagination

When reading a Person or Account, the handler validates the path UUID before calling the repository. A malformed identifier returns 400. A valid UUID with no matching record returns 404. Field validation errors, such as invalid enum values, lengths or dates, return 422. Lists use `OffsetPagination` and return `items`, `limit`, `offset` and `total`. The default `limit` is 50, with a maximum of 100. The default `offset` is 0.

## Transactions and concurrency

- Core replaces a person’s primary contact in a transaction. A partial unique index enforces uniqueness.
- Repositories can share a transaction across multiple tables through the injected Yii `ConnectionInterface`.
- Settings and feature flag writes use PostgreSQL `INSERT ... ON CONFLICT DO UPDATE`. The write and its audit event commit together.
- A row lock serializes module lifecycle changes. Repeating a change preserves `installed_at`.
- Workers claim outbox events with a short lease and `FOR UPDATE SKIP LOCKED`.
- The unique inbox key `(event_id, consumer)` prevents duplicate processing by the same consumer.
- The application appends audit entries. The API offers no editing or deletion operations. A separate retention policy governs removal.
- Core handles MFA completion, external identity linking and unlinking, TOTP enablement and removal, recovery code replacement and email recovery in transactions with auditing and outgoing notifications.
- Passkey verification consumes each challenge atomically using compare-and-swap. Updating the authenticator counter requires `sign_count = :expected`. Passkey revocation and unlinking an external identity use `CredentialMutationGuard` with `SELECT ... FOR UPDATE NOWAIT` in an open transaction. This preserves the last sign-in method during concurrent requests. Unlinking matches the account, provider and verified identity ID so a stale request cannot remove a replacement link.

Application services define transaction boundaries and their repositories share the connection. Shared HTTP utilities include `OffsetPagination`, `Uuid` validation and `ResponseFactory`.

## Authentication data cleanup

```bash
php yii auth/cleanup
```

Each run selects six batches. `AUTH_CLEANUP_BATCH_SIZE` caps each batch independently, with a default of 500 rows and a range of 1 to 10,000. Retention periods are whole days, with a minimum of 1. A timestamp must be strictly earlier than the current time minus the retention period to qualify for deletion.

| Data | Condition | Default retention |
| --- | --- | --- |
| Challenges | Three separate batches based on `expires_at`, `consumed_at` and `cancelled_at` | `AUTH_CHALLENGE_RETENTION_DAYS`, 30 days |
| Recovery codes | Either `used_at` or `revoked_at` precedes the cutoff | `AUTH_RECOVERY_CODE_RETENTION_DAYS`, 30 days |
| Incomplete TOTP enrollment | `verified_at IS NULL AND setup_expires_at < now()` | As soon as setup expires |
| Service credentials | For inactive credentials, cleanup checks `COALESCE(revoked_at, rotated_at)`. For any status, an `expires_at` before the cutoff also qualifies | 90 days. PHP reads `AUTH_SERVICE_CREDENTIAL_RETENTION_DAYS` from the process environment. The standard Compose configuration omits this variable |

All batches use `FOR UPDATE SKIP LOCKED`. For challenges, recovery codes and TOTP, the `DELETE` statement rechecks the condition. For service credentials it deletes by ID the rows locked in the same SQL statement.

In `backend-scheduler`, `php yii scheduler:run` runs `auth_cleanup` hourly by default. Each batch uses the smaller of `AUTH_CLEANUP_BATCH_SIZE` and `CORE_AUTH_CLEANUP_BATCH_LIMIT` (default 500, range 1 to 1000). Check scheduler and email worker status through `/health/ready` and `php yii ops:status`.

## Backups

Automatic local backups are disabled. See [backup and restore](../operations/BACKUP_RESTORE.en.md) for the format, prerequisites and restore commands. Live database dumps contain sensitive data and must stay outside Git and project archives.
