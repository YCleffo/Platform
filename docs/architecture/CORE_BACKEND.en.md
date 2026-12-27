# Core server application architecture

[Русский](CORE_BACKEND.md) · English

## Dependency direction

Vertical slices of Core follow one direction:

```text
HTTP handler -> application command or use case -> repository interface
                                                       -> PostgreSQL adapter -> core.*
```

The handler processes HTTP input and generates a response, but does not contain SQL. Application classes do not depend on Yii DB and PostgreSQL syntax. Type casting, enumerations, JSONB, `SKIP LOCKED`, default UUID values, and string mappings are in `Infrastructure`.

## Intentionally limited API boundary

HTTP API includes Person, PersonContact, Account, Role, Permission, authentication, and sessions, protected module registry management, system and module settings, and feature flags. Configuration routing requires explicit permissions; without authentication, only filtered `GET /api/public/config` is accessible.

Account domains are not combined: Yii Core Account, Control User, and Commercial Account are distinct; service identity differs from human account. `account_type=service/system` does not allow machine entry via human password. Separately implemented hashed service account data, authority scopes, expiration, replacement, revocation, and `last_used_at`: [M2M service authentication](M2M_SERVICE_AUTHENTICATION.en.md)

Password, Google OIDC, Telegram OIDC, and WebAuthn Level 3 prove the first factor, but do not create a session themselves. `AuthenticationFlowService` applies account and MFA rules; the single `SessionIssuer` issues opaque access and update tokens after mandatory factors. External login, explicit account binding, and key access procedures use different purposes for one-time verification requests.

`must_change_password` blocks a regular session until a one-time password change is performed. Changing one's own password requires the current password and a recent identity confirmation, changes the Argon2id hash and security signature, revokes other sessions, creates an audit and mandatory email.

Core version 2 settings, consent, notifications, and presence are described in adjacent architectural documents. Managing non-system roles requires `core.rbac.manage`; system roles and the last super-administrator rule are separately protected. Modules register their permission codes via their own migrations.

Public Account presentation does not include `security_stamp`, lock/unlock information, creator/verifier or account details. The API authentication does not generate token hashes, passwords or secret verification requests. Settings do not serve as a repository for secrets: keys similar to secrets are prohibited, including nested JSON keys. The public configuration contains only `system_settings.is_public = true`, without database metadata, module settings or flag configurations.

`core.modules` — a controlled metadata and activation state registry. It does not load PHP code from the database, and is not a plugin mechanism. Core knows the configuration of domain modules, but not their business logic. `FeatureFlagService` accepts a stable subject selected by the calling code; for gradual activation by authorized users, a UUID of the account is used. The service does not extract identity from HTTP, and does not use IP, User-Agent, email, phone number, session token or device fingerprint for selecting the participant in activation.

## Validation and pagination

The Person/Account validation conforms to database constraints on lists, length, empty values, dates, UUIDs, and NULL acceptance. Incorrect content yields 422 via `ResponseFactory`; incorrect UUID path is rejected at SQL level. Lists use limited pagination by offset: `limit` defaults to 50, maximum 100; `offset` defaults to 0. `items`, `limit`, `offset`, and `total` are returned.

## Transactions and parallel access

- Primary contacts of Person are replaced in a transaction; a partial unique index remains as the final guarantee.
- For multiple tables, a transaction is allowed for the embedded Yii `ConnectionInterface`; repositories participate in it.
- Adding or updating settings and flags is atomically via PostgreSQL `INSERT ... ON CONFLICT DO UPDATE`; changes and audit of the executor are included in one transaction.
- The life cycle of the module is serialized by locking a string, is idempotent and does not change `installed_at`.
- Outgoing events are captured by a short rental and `FOR UPDATE SKIP LOCKED`.
- The uniqueness of incoming events according to `(event_id, consumer)` ensures idempotency.
- Audit records are added without any usual change; there is no update or deletion service.
- The completion of MFA, the binding/ungbinding of external record, the inclusion/ exclusion of TOTP, the replacement of backup codes, and email recovery are all performed transactionally with audit and outgoing notification.
- Access keys are serialized: the verification request is performed by atomic comparison and CAS replacement; the hardware counter is protected by `sign_count = :expected`. The key revocation and external record deletion use `CredentialMutationGuard` with `SELECT ... FOR UPDATE NOWAIT`, preserving the last login method during competitive requests. An active transaction is mandatory. The removal matches the account, provider and verified identity ID so a replaced link survives a stale request.

Universal repository and custom transaction manager were not introduced. The overall code is limited by pagination, UUID, and conflict exclusion.

## Cleanup of outdated data

```bash
php yii auth/cleanup
```

Deleted:

1. Expired, used, and canceled verification requests: `expires_at`, `consumed_at`, `cancelled_at` before the current time minus storage duration.
2. Used and revoked backup codes for `used_at` and `revoked_at` considering the duration.
3. Unverified TOTP connections after expiration: `verified_at IS NULL AND setup_expires_at < now()`.

Parameters:

- `AUTH_CHALLENGE_RETENTION_DAYS` — 30 days by default.
- `AUTH_RECOVERY_CODE_RETENTION_DAYS` — 30 days.
- `AUTH_CLEANUP_BATCH_SIZE` — 500 records.

Deletion is done in batches:

```sql
WITH candidates AS (SELECT id FROM ... FOR UPDATE SKIP LOCKED LIMIT :batch_size)
DELETE FROM ... USING candidates
WHERE target.id = candidates.id AND target.<predicate>
```

The condition is rechecked in the DELETE target table, excluding the deletion of data that became active or confirmed after sampling. A separate `backend-scheduler` performs `php yii scheduler:run`, including a limited task `auth_cleanup`. Scheduler and mail processor are checked through `/health/ready` and `php yii ops:status`.

## Reservation

Automatic local reservation is turned off. Copy format, conditions, and explicit restoration: [reservation and restoration](../operations/BACKUP_RESTORE.en.md). Working dumps contain sensitive data and are not included in Git or project archive.
