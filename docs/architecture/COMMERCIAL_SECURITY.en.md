# Security of Commercial Control Plane

[Русский](COMMERCIAL_SECURITY.md) · English

Commercial uses its own `control_users`, sessions and memberships. The Core superadmin role, ownership of a customer account and a matching email do not grant operator access by themselves.

## Account data and sessions

Passwords are hashed by Symfony PasswordHasher. Normalized email is unique; the displayed version is stored separately. Statuses: `pending_verification`, `active`, `suspended`, `disabled`.

One-time email confirmation and reset have a duration and are stored as hashes. Ill-defined access tokens are short-lived; the update token changes every time it is used. Reusing a reused token cancels the session family. Exit is idempotent; overdue data is cleared by a controlled console command.

User activity, cancellation, and both session durations are checked on each access token request. `last_used_at` is approximate: first entry writes time, subsequent requests — no more than once per minute. Token update writes immediately. This reduces competition for a single line entry; authentication and MFA evidence are not cached.

The TOTP secret is encrypted with a 32-byte key. Connection switch from `pending` to `active` after code verification; reusing TOTP or used backup code is prohibited. Password reset cancels sessions and verification data by lifecycle.

Fresh TOTP or backup code raises the password session to `password_totp`/`password_recovery` and atomically writes `mfa_authenticated_at`. Token update preserves the certificate, but does not create a new MFA verification.

## Platform owner access

Verify the Platform owner's Core identity and their separate, active Commercial user. The Commercial database administrator runs the grant with the two verified UUIDs.

```bash
psql "$COMMERCIAL_ADMIN_DSN" -X -v control_user_id="$commercial_user_id" \
  -v core_account_id="$core_account_id" -f scripts/operations/grant-commercial-owner.sql
```

The script adds the missing catalog, privacy and finance grants in one audited transaction. It preserves existing grants, does nothing on a successful repeat and does not restore revoked grants. The Commercial password and session, MFA and the second financial operator requirement are unchanged.

## Authentication and sensitive actions

`AccountAuthorization` checks active membership and permission to each resource of the account. The UUID of the access path itself does not provide it. Commercial roles: `owner`, `admin`, `billing`, `technical`. Downgrade/delete by owner blocks the account; pending restrictions prohibit the absence of an active owner.

Sensitive calculations, refunds, signatures, and saved methods require recent primary confirmation and MFA. Additional external compensation requires two different separately authorized financial operators.

## HTTP and Audit

Registration, login, re-submission, token update, and account creation are restricted by expiring counters with HMAC keys. The API body is up to 64 KiB. Errors do not reveal SQL, tracing, paths, or secrets.

Bearer tokens are used, no cookie authentication. CORS is disabled by default. Sensitive responses have `no-store, private`; protective headers prohibit embedding, type recognition from content, and limit the source of transition. Audit stores chain ID, identifiers, and permitted typed fields; passwords, original tokens, Authorization, and arbitrary snapshots are excluded.

YooKassa notification does not trust JSON or redirected IP as proof of payment. The result is confirmed by a server request to the provider and a local contract. The public route is limited by IP; in production environments, `CONTROL_YOOKASSA_WEBHOOK_IPS` with a CIDR list and correct trusted proxies are recommended, excluding external parties from entering the incoming event and provider request.

## Configuration and execution

`CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET`, correct `CONTROL_TOTP_ENCRYPTION_KEY`; payment — active HTTPS return and setup address of the seller. Demo secrets are not substituted.

Production model operates as `www-data`, has no development dependencies, `.env`, Git metadata, and tests. Writing is allowed in working directories. Applications have separate database and network secrets; HTTP Commercial does not receive Docker socket, Core — closed commercial signing key.

`/health` checks availability limitedly; `/health/ready` additionally considers dependencies and mandatory activity. Successful HTTP does not prove minimum DB rights or production resilience.

[Secrets and replacement](../operations/ENVIRONMENT.en.md) · [Invariants](CORE_INVARIANTS.en.md) · [API contract](COMMERCIAL_CONTROL_PLANE.en.md)

## Invitations

- Token: 256-bit domain-divided HMAC `i1.<id>.<version>.<mac>`; only SHA-256 in the database. Re-upload changes version, old links stop working. Default 7 days: `CONTROL_INVITATION_TTL_SECONDS`.
- `/invitation#token=…` link: a fragment of a normal request does not escape to the server. The interface holds the token in memory, clears it via `history.replaceState`, does not write to storage, request string, analytics, or logs; applied `Referrer-Policy: no-referrer`.
- Preview does not require login and does not change data. Acceptance/rejection requires login, confirmed matching normalized email. Creation is idempotent; creation/re-upload is limited in frequency; creation, re-upload, and feedback require `requireSensitiveMfa`.
- Outgoing email: destination `control_account_invitation`, categories `contact_email`, `invitation_link`, `organization_name`. Without operator approval, the send is rejected; readiness requires such approval.
- bypassing RBAC in `MembershipService::add()` is closed: permissions are checked after account blocking, considering the current role; changing via addition gives 409.
