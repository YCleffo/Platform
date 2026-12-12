# Core authentication and authorization

[Русский](AUTHENTICATION_AUTHORIZATION.md) · English

## Where credentials and permissions live

- `accounts` separates the user account from the person in `persons`. It stores lifecycle, lockout, security stamp, language, and time zone.
- `auth_identifiers`, `auth_password_credentials`, `auth_external_identities`, `auth_sessions`, and `auth_challenges` are the sources of truth for credentials, sessions, and challenges. An external provider adapter sends Core only a `VerifiedExternalIdentity`. Raw provider launch data, signatures, headers, and secrets are neither stored nor audited. The usual session rules apply.
- Passkeys use WebAuthn Level 3. Migration `014` extends their storage. Core also supports TOTP, recovery codes, and external identities.
- `roles`, `permissions`, `role_permissions`, and `account_roles` support RBAC. `audit_events` stores append-only security history during normal operations.
- Communication uses the transactional outbox to queue mail.

`SessionRepository`, `SessionActivityService`, personal session use cases, `PermissionService`, `SecurityAuditService`, and `ClientContext` implement the shared runtime. User settings and safe session views use the same account boundary.

## External identity namespaces

`auth_providers.code` identifies a namespace. `protocol` identifies only the verification mechanism. The existing `telegram` provider uses OIDC and stores the Telegram OIDC `sub`. A future Telegram Mini App adapter may share that namespace only after proving that its verified user identifier is the same stable Telegram ID and cannot collide across users. Until then, it requires a different provider code. Identity merging across protocols is never implicit.

`VerifiedExternalIdentityService` does not recheck `protocol`; verification already happened in the provider adapter.

## Request authentication

Application APIs use random opaque Bearer access tokens, not JWTs or cookies. PostgreSQL `auth_sessions` is authoritative. The database stores SHA-256 token hashes only. Raw tokens are present when issued, including the browser refresh token handled by the refresh endpoint.

```text
ClientContextMiddleware
    -> RequireAuthentication on the route
    -> RequirePermission if the route requires a permission
    -> request handler
```

`AuthenticatedIdentity` is built only from a valid Bearer token, an active session, and the current account security state. Query parameters, JSON, or user-supplied account ID headers cannot choose the current identity.

## Schema history

Migration `011_core_auth_runtime.sql` adds required `access_expires_at timestamptz` to `core.auth_sessions`. Existing rows were backfilled from the absolute `expires_at` before applying NOT NULL and `access_expires_at <= expires_at`. The migration also creates the minimum permissions for `core.admin`. `core.superadmin` uses a central exception in `PermissionService`.

Migration `014_passkey_runtime.sql` adds `transports text[]`, `backup_eligible boolean NOT NULL DEFAULT false`, and `backup_state boolean NOT NULL DEFAULT false` to `core.auth_passkeys`. Neither migration creates tables. Applied migration files are immutable. The [schema reference](../database/SCHEMA_REFERENCE.en.md) lists the current stored snapshot, including 50 Core and three runtime tables.

## Session and token contract

Core resumes an active session after reloading the same tab using the [browser refresh contract](../../contracts/openapi/core-auth-session.yaml). The refresh cookie is scoped to the refresh route and uses `Secure`, `HttpOnly`, and `SameSite=Strict`. The tab identifier is not a credential. When optional recovery finds no active session, Core returns `204`, clears the tab's cookie, and the UI opens the sign-in form. Ordinary refresh requests still receive `401` on rejection. Session eligibility, revocation, and MFA checks are unchanged.

- Access and refresh tokens each have at least 256 bits of cryptographic randomness. Only their SHA-256 hashes are stored server-side.
- The access token has a short, separately configurable lifetime. `expires_at` is the absolute session expiry and activity does not extend it.
- A successful refresh uses one PostgreSQL statement to compare and atomically replace both hashes and the access expiry. Replaced tokens stop working immediately.
- Revocation, absolute expiry, account status changes, a lockout, or a security stamp mismatch invalidates authentication.

## Authorization contract

Route middleware declares required permissions. Handlers do not branch on role names, and repositories do not apply hidden HTTP access checks. Missing or invalid authentication returns `401` with `WWW-Authenticate: Bearer`. A session without the required permission gets `403`. Both use the shared localized error format. Machine codes remain stable; the text and `Content-Language` come from the request locale. Do not expose raw domain exceptions or hardcoded public error strings.

Routes for people, contacts, accounts, roles, and permissions are protected. Self-service routes obtain the account only from `AuthenticatedIdentity`. Named operations assign roles to accounts. There is no generic public table editor.

## First superadmin

`php ./yii core:bootstrap-superadmin` is the only bootstrap command for the first active superadmin. It creates a Person, active Account, verified primary email, Argon2id password, and `core.superadmin` assignment in one transaction. It refuses to run when an active superadmin exists. Password entry is hidden. Automation can supply `CORE_BOOTSTRAP_PASSWORD` in the process environment, but must not store it in `.env` or send it as a CLI argument.

Only a superadmin can assign or revoke a protected role, even if an account has `core.rbac.manage`. The installation must retain at least one active superadmin.

## Credential lifecycle

Invitations and password recovery use `auth_challenges` and the transactional Communication queue. Challenge tokens are random and opaque, and only hashes are stored. Activation and reset are one-time. Reset replaces the password hash and security stamp, revokes active sessions, writes an audit event, and queues a mandatory email. A reset request returns the same `202 Accepted` for known and unknown addresses. Rate limits use hashed values and consider IP and user identifier.

`POST /api/auth/me/password/change` requires an active session, the current password, and recent identity confirmation. It updates the Argon2id password and security stamp, revokes other sessions, and writes the audit and email. With `must_change_password`, Core issues a short-lived `password_change_required` challenge instead of a normal session. `POST /api/auth/password/change-required` consumes it once.

Core supports MFA, step-up and recent authentication, and self-service session management. Commercial implements its own password recovery, TOTP, recovery codes, recent authentication, step-up, and sessions. The sessions are never joined.

## Account lifecycle

Verification, disabling, enabling, and archiving are explicit use cases. Disabling or archiving changes the security stamp and revokes sessions. Revoking a protected role, disabling, or archiving an account locks the superadmin role during the check that at least one active superadmin remains. Do not edit sensitive fields through a generic editor.

## Security and privacy boundaries

Passwords, their hashes, raw access, refresh, and challenge tokens, and recovery secrets are not logged or audited. A sign-in failure does not reveal whether the identifier, account, verification, or credential exists. Audit may record identifier type and a one-way or keyed hash with safe `ClientContext` metadata.

Redis supplies short-lived rate-limit counters only. It is not authoritative for sessions, accounts, RBAC, challenges, or passwords. Counter keys do not hold raw identifiers. If Redis cannot enforce limits on sensitive authentication routes, those requests return `503 Service Unavailable`; protection is not disabled.

Browsers do not attach the Bearer header automatically. The Core cookie is for the [refresh endpoint](../../contracts/openapi/core-auth-session.yaml) only and does not authorize application requests.

## Out of scope

User API keys, SAML, and SMS or email one-time passwords as routine second factors are outside this contract. Service credentials have a separate [M2M boundary](M2M_SERVICE_AUTHENTICATION.en.md). The [frontend](../frontend/README.en.md) and [optional Education module](EDUCATION_BACKEND.en.md) run on Core. See [Authentication and MFA](../security/AUTHENTICATION_AND_MFA.en.md) for Google/Telegram OIDC, passkeys, TOTP, recovery codes, and email MFA recovery.
