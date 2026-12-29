# Security of Commercial Control Plane

[Русский](COMMERCIAL_SECURITY.md) · English

Commercial uses its own `control_users`, sessions and memberships. The `core.superadmin` role, ownership of a customer account and a matching email do not grant operator access by themselves.

## Account data and sessions

Passwords are hashed by Symfony PasswordHasher. Normalized email is unique; the displayed version is stored separately. Statuses: `pending_verification`, `active`, `suspended`, `disabled`.

One-time email verification and password reset credentials expire and are stored as hashes. Bearer access tokens are short-lived. Each refresh rotates the refresh token, and reuse revokes the session family. Browser tokens last for the session lifetime. Logout is idempotent. A console command cleans up expired records.

User activity, cancellation, and both session durations are checked on each access token request. `last_used_at` is approximate: first entry writes time, subsequent requests — no more than once per minute. Token update writes immediately. This reduces competition for a single line entry; authentication and MFA evidence are not cached.

`POST /api/control/me/workspace-login` requires the owner of a verified same-origin browser session. Its single-use cookie lasts 60 seconds, is bound to the tab and is scoped to `/api/auth/workspace-login`. The [Commercial contract](../../contracts/openapi/control-plane.yaml) defines server-side `exchange` and `status` operations. The status reference only verifies the parent session. Each Commercial resource enforces its own permissions. The `operator_access` flag on `/me` reflects operator assignments for navigation.

For [native sign-in](AUTHENTICATION_AUTHORIZATION.en.md), send a bearer credential and a new `request_id` to `POST /api/control/me/workspace-login/native`. The code is bound to the user, session, request and sign-in channel. Commercial stores its digest in `control_auth_challenges` and accepts it only on exchange for the same user. Browser and native codes are scoped to their respective channels. Token rotation preserves the link to Core. Session revocation and reuse of a rotated refresh token end access.

The TOTP secret is encrypted with a 32-byte key. Connection switch from `pending` to `active` after code verification; reusing TOTP or used backup code is prohibited. Password reset cancels sessions and verification data by lifecycle.

Fresh TOTP or backup code raises the password session to `password_totp`/`password_recovery` and atomically writes `mfa_authenticated_at`. Token update preserves the certificate, but does not create a new MFA verification.

## Commercial passkeys

Commercial users can sign in with a browser passkey. Commercial stores credentials independently of Core and uses a separate WebAuthn user handle namespace even on a shared domain. The browser discovers the credential and verifies the user on the device. The server validates the signature and requires the UV flag through WebAuthn Framework.

The sign-in origin must match the scheme, host and port in `CONTROL_VERIFICATION_URL`. Its host defines the RP ID. Use HTTPS or HTTP on `localhost` for local development. `CONTROL_MFA_CHALLENGE_TTL_SECONDS` controls single-use challenges and must be between 1 and 600 seconds. Registration binds each challenge to the current user and session.

When MFA is enabled, the server issues a session only after verifying a TOTP or a recovery code. The recorded sign-in methods are `passkey`, `passkey_totp` and `passkey_recovery`. Only the owner with recent primary authentication and, if enabled, recent MFA can register, rename or revoke a credential. Revocation invalidates its pending MFA checks. Use session management to end existing sessions. Password reset via a recovery link revokes all passkeys and sessions.

Passkeys belong to a Commercial account. For standalone sign-in the operator console uses `POST /api/control/auth/passkeys/authentication/start` and `complete` to obtain tokens. It keeps tokens in memory and sends requests without cookies. The customer workspace uses `/api/control/auth/browser/passkeys/authentication/` and HttpOnly cookies. WebAuthn and MFA challenges are bound to the session transport. An in-progress login may need to restart during an upgrade. Existing sessions remain valid.

When entering from the shared menu, `POST /api/control/me/operator-access` checks the browser session, expected user and active assignments. It issues a bearer valid for up to five minutes on `/api/control/operator/`, `/api/control/privacy/operator/` and `/api/control/finance/` only. The client keeps it in memory and discards it on leaving the section. Each operation verifies the parent session and enforces its own permissions. The original password and MFA timestamps remain in force. Profile, settings and identity confirmation use the parent session.

The operator workspace opens after a successful `GET /api/control/operator/me` check. A credential grants no operator rights. The server checks permissions on each operation.

## Platform owner access

Verify the Platform owner's Core identity and their separate, active Commercial user. The Commercial database administrator runs the grant with the two verified UUIDs.

```bash
psql "$COMMERCIAL_ADMIN_DSN" -X -v control_user_id="$commercial_user_id" \
  -v core_account_id="$core_account_id" -f scripts/operations/grant-commercial-owner.sql
```

The script adds the missing catalog, privacy and finance grants in one audited transaction. It preserves existing grants, does nothing on a successful repeat and does not restore revoked grants. The Commercial password and session, MFA and the second financial operator requirement are unchanged.

## Authentication and sensitive actions

`AccountAuthorization` checks active membership and permission for each account resource. Knowing the UUID in a URL grants no access. Commercial roles are `owner`, `admin`, `billing` and `technical`. Changing or removing an owner locks the account row during the transaction. Deferred database constraints ensure an active owner remains.

Sensitive billing, refund, subscription and saved payment method operations require recent primary authentication and MFA. Two independently authorized financial operators must confirm an external compensation.

## HTTP and Audit

Expiring counters keyed by HMAC rate-limit registration, sign-in, verification email resends, token refresh and account creation. API requests have a 64 KiB body limit. Error responses omit SQL, stack traces, file paths and secrets.

Commercial registration only requires an email address. Send `email` and optionally the message language `locale` to `POST /api/control/auth/register`. The server ignores any password supplied by older clients. Until verification, the server stores a hash of a random value it never issues and leaves `password_changed_at` unset. Both new and existing addresses incur the same hashing operation.

For valid registration requests within the general limit of five attempts per IP per hour, both new and existing addresses receive HTTP 202 with `verification_required`. For an existing address, `user_id` is a random request reference. Registration leaves the existing password unchanged, issues no token or session and does not resend verification mail.

An active, verified account holder receives a notice of the repeated attempt through `control_user.registration_attempted` in the security email outbox. A separate counter allows three notices per hourly window per normalized address across all IPs. Reaching this limit or encountering a queue error leaves the public response unchanged. The event carries only the user ID and message language. The worker rechecks that the account is active and unarchived, applies the `control_security_notification` transfer policy and sends a message without links or access codes. Resending verification for an unverified address remains a separate action.

In [API version 5](../../contracts/openapi/control-plane.yaml), the mailbox owner sets a login password when verifying the address. The client sends `token` and `password` in the body of `POST /api/control/auth/verify`. This applies to emails issued before the upgrade too. Opening the link alone does not activate the account. A missing or unsuitable password returns 422 and leaves a valid link usable. Expired, superseded or used links return 400.

New passwords for verification, reset and change must contain at least 12 Unicode code points and fit within 4096 UTF-8 bytes. C0 control characters and DEL are rejected. Login, reauthentication and the current password check still accept previously valid credentials. No password reset is required during upgrade.

Both verification and resend lock the user record first. The server checks expiry against the database clock, replaces the password hash, activates the account, consumes the link and writes the audit and outbox events in one transaction. No password carries over from an unverified registration. The user must sign in separately after verification.

For security emails the worker validates the event version before preparing the message. An unsupported version goes to `dead` with `invalid_event`. If the worker stops during the fifth attempt, the next pass after the 60-second lease expires moves the event to `dead` with `attempts_exhausted`. Check delivery with the mail provider before manually requeuing it. The provider may have accepted the message before the worker stopped.

The API supports bearer tokens. The browser cabinet receives its own session and, when required, a temporary MFA challenge in cookies with `Secure`, `HttpOnly`, and `SameSite=Strict`. These cookies require `X-Platform-Commercial-Session: 1` and `Sec-Fetch-Site: same-origin`. Protected cabinet requests also check `X-Platform-Expected-Control-User` against the active session. `GET /api/control/me` can establish the user context without that header. Operator, privacy operator, and finance operator routes use bearer authentication. [HTTP contract](../../contracts/openapi/control-plane.yaml)

CORS is disabled by default. Sensitive responses use `no-store`, with `private` where applicable. Security headers prevent embedding and content sniffing and restrict the referrer. Audit records the correlation ID, identifiers, and permitted typed fields. It excludes passwords, raw tokens, Authorization headers, and arbitrary snapshots.

YooKassa outcomes are verified through a server request to the provider and checked against local payment data. The public endpoint is rate-limited by IP. The IP allowlist applies when `CONTROL_YOOKASSA_WEBHOOK_IPS` is nonempty and uses the client address determined by the trusted proxy configuration.

## Configuration and execution

In production, both `CONTROL_APP_SECRET` and `CONTROL_TOKEN_SECRET` must be at least 32 bytes. `CONTROL_TOTP_ENCRYPTION_KEY` must decode from Base64 to exactly 32 bytes. `CONTROL_YOOKASSA_RETURN_URL` must be an absolute HTTPS URL at startup, even before a merchant is connected. Payment processing also requires merchant settings. The application supplies no demo secrets.

The production image runs as `www-data`. It excludes development dependencies, `.env`, Git metadata and tests. Writes are limited to runtime directories. The applications use separate database credentials and network secrets. The Commercial HTTP service has no Docker socket. Core has no access to the Commercial private signing key.

`/health/live` checks that the application responds. `/health` and `/health/ready` check that required tables exist and that the enabled scheduler and queue worker have fresh heartbeats. Individual job status, queue backlog, and pending financial compensation are checked separately.

[Secrets and replacement](../operations/ENVIRONMENT.en.md) · [Invariants](CORE_INVARIANTS.en.md) · [API contract](COMMERCIAL_CONTROL_PLANE.en.md)

## Invitations

- `TokenCodec` generates `i1.<id>.<version>.<mac>` using HMAC-SHA-256 with a dedicated invitation prefix. The database stores only the token’s SHA-256 digest. Resending increments the version and invalidates older links. The default lifetime is seven days (`CONTROL_INVITATION_TTL_SECONDS`).
- The browser excludes the fragment of `/invitation#token=…` from the initial HTTP request. The client keeps the token in memory and clears the fragment with `history.replaceState`. It leaves the token out of persistent storage, query strings, analytics and logs. The page uses `Referrer-Policy: no-referrer`.
- Preview is public and read-only. Accepting or declining an invitation requires sign-in with a verified email matching the normalized recipient address. Creation is idempotent. Rate limits apply to creation and resending. Creation, resending and revocation call `requireSensitiveMfa`.
- Invitation email uses the `control_account_invitation` purpose and the `contact_email`, `invitation_link` and `organization_name` data categories. Sending and readiness checks require operator approval for this transfer.
- `MembershipService::add()` locks the account row, then checks permissions against the member’s current and requested roles. Attempting to change an active member’s role by adding them again returns HTTP 409.
