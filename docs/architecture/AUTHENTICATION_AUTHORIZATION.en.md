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

Migration `014_passkey_runtime.sql` adds `transports text[]`, `backup_eligible boolean NOT NULL DEFAULT false`, and `backup_state boolean NOT NULL DEFAULT false` to `core.auth_passkeys`. Neither migration creates tables. Applied migration files are immutable. The [schema reference](../database/SCHEMA_REFERENCE.en.md#inventory) lists the current Core and Runtime tables.

## Session and token contract

Core resumes an active session after reloading the same tab using the [browser refresh contract](../../contracts/openapi/core-auth-session.yaml). The refresh cookie is scoped to the refresh route and uses `Secure`, `HttpOnly`, and `SameSite=Strict`. The tab identifier is not a credential. When optional recovery finds no active session, Core returns `204`, clears the tab's cookie, and the UI checks for a personal sign-in. Ordinary refresh requests still receive `401` on rejection. Session eligibility, revocation, and MFA checks are unchanged.

- Access and refresh tokens each have at least 256 bits of cryptographic randomness. Only their SHA-256 hashes are stored server-side.
- The access token has a short, separately configurable lifetime. `expires_at` is the absolute session expiry and activity does not extend it.
- A successful refresh uses one PostgreSQL statement to compare and atomically replace both hashes and the access expiry. Replaced tokens stop working immediately.
- Revocation, absolute expiry, account status changes, a lockout, or a security stamp mismatch invalidates authentication.

### Personal Platform sign-in

After email verification, a browser with an active session requests a one-time code through [POST /api/control/me/workspace-login](../../contracts/openapi/control-plane.yaml) and calls `POST /api/auth/workspace-login`. The protected cookie is bound to a tab and parent session for 60 seconds. Core redeems the code at `WORKSPACE_IDENTITY_ORIGIN`, checks the expected user identifier and continues through the standard Core sign-in flow. MFA and mandatory password changes still apply. The customer service retains its own passwords and session tokens.

For both sign-in methods, Core reserves a slot for the client IP while Commercial verifies the code. Invalid codes consume a slot. Successful verification or an unavailable issuer releases the reservation. A separate counter applies to the verified user ID, so successful sign-ins on a shared network do not exhaust the IP quota. Defaults are `AUTH_EXTERNAL_START_IP_LIMIT=20` and `AUTH_SECURITY_WINDOW_SECONDS=900`. After `429`, wait for the window to end and request a new code. If session verification or Redis is unavailable, Core returns `503`.

The `platform` binding is created in a transaction on first sign-in. Concurrent tabs share a single account, profile and personal organization. Initial member permissions are granted only once. Matching email addresses never link existing organization accounts. Native organization sign-in works without Commercial.

A new member who provided no name receives a profile with `personal_name_pending` and empty strings for missing name components. The member can update them separately. The flag clears once both have been provided. `core.persons.public_name` uses the display name or the available given and family names. The UI localizes the absence of a name. Contact details and identifiers never serve as automatic public names. Administrative person creation still requires both name components. Migration 039 preserves earlier values because their provenance cannot be inferred from the text.

`core.auth_sessions.external_session_ref` holds a reference for verifying the parent session. Core checks it on API access, before token rotation, when completing a suspended sign-in and during Realtime reauthorization. Revoking the parent session cuts off linked tabs. If the issuer is unavailable, the check fails closed, the API returns `503` and the UI offers a retry.

When Commercial is offline and the browser has no personal sign-in hint, a direct link to a shared tool opens `/login` and retains the destination. Organization sign-in remains accessible there. A prior sign-in hint or failed Core restoration keeps the retry screen available. The hint cannot authorize access or replace session verification.

### Personal sign-in from a client without cookies

An Android client uses the same personal profile as the browser. Each installation signs in separately. Platform Agent credentials belong exclusively to an enrolled computer. Build the menu from the profile and permissions in [GET /api/auth/me](../../contracts/openapi/core-auth-session.yaml) and the organizations and `availableModules` in [GET /api/workspace/context](../../contracts/openapi/workspace.yaml). The server checks each operation in the selected organization. The [session list](../../contracts/openapi/auth-passkeys.yaml) marks the current session with `current`. Signing out on the phone leaves a separately signed-in browser session active.

1. The client signs in through the [Commercial API](../../contracts/openapi/control-plane.yaml) and completes MFA if required. For each Core sign-in attempt it generates a fresh UUIDv4 `request_id` and sends it with the bearer token to `POST /api/control/me/workspace-login/native`. The response contains `user_id`, a one-time `code` and `expires_in` in seconds.
2. The client matches the user to the active profile. While the access token is valid and within 60 seconds of issue, it sends `requestId`, `platformUserId` and `code` in the JSON body of [POST /api/auth/workspace-login/native](../../contracts/openapi/core-auth-session.yaml) without an Authorization header. Both steps exclude cookies and browser session headers. Only one exchange can succeed per code. If the response is lost, request a new code. Keep credentials out of URLs, logs and analytics.
3. Core returns its standard sign-in result. Mandatory password changes and MFA must complete before access is granted. Keep `User-Agent`, the client type and any initial `X-Client-Instance-ID` unchanged across these steps. The client uses Core tokens for shared modules, supplies the [organization context](ORGANIZATION_ACCESS.en.md) and rotates each pair through the issuing API. Serialize refreshes for each session, replace token pairs atomically and protect them with operating system facilities.
4. Issuance and redemption require an active Commercial access token. After redemption the linked Core session can outlive that short-lived token. Core checks the Commercial user and parent session up to its absolute expiration.
5. On sign-out, stop new requests and wait for any refresh in progress. If the access token expired, call `POST /api/control/auth/refresh` with the current `refresh_token` and no Authorization header. Call `POST /api/control/auth/logout` with a fresh bearer. Only 204 confirms revocation. A 401 for a stale credential can leave the session active. Close connections, clear both token pairs and cached profile data, discard late responses and tell the user if the server could not confirm sign-out.

## Authorization contract

Route middleware checks authentication and permissions. Protected Bearer routes return `401` with `WWW-Authenticate: Bearer` for missing or invalid authentication and `403` for insufficient permissions. Some handlers also check `core.superadmin`. For example, `ListAuditEventsAction` restricts access to audit records, `OrganizationAction` scopes the result set and `UpdatePersonAction` controls changes to one’s own job title. Both error statuses use the shared localized format. The machine code stays stable while the text and `Content-Language` reflect the request locale. Keep raw exception details and hardcoded messages out of public errors.

Routes for people, contacts, accounts, roles, and permissions are protected. Self-service routes obtain the account only from `AuthenticatedIdentity`. Named operations assign roles to accounts. There is no generic public table editor.

The permission matrix sends the original `expectedPermissions` and the new `permissions` to `PUT /api/core/roles/{id}/permissions`. The server locks the role and compares the sets regardless of order. A mismatch returns `409 rbac.conflict` without writing. On conflict or a lost response the client fetches the permissions again. The API accepts requests without `expectedPermissions`. Omitting it replaces the set without comparing its previous state. See the [RBAC contract](../../contracts/openapi/core-rbac.yaml).

## First superadmin

`php ./yii core:bootstrap-superadmin` is the only bootstrap command for the first active superadmin. It creates a Person, active Account, verified primary email, Argon2id password, and `core.superadmin` assignment in one transaction. It refuses to run when an active superadmin exists. Password entry is hidden. Automation can supply `CORE_BOOTSTRAP_PASSWORD` in the process environment, but must not store it in `.env` or send it as a CLI argument.

The first administrator counts towards the shared `limit.users` quota. Managed installations require effective entitlements and available capacity. A refusal rolls back the entire transaction. Standalone Core uses local rules.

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
