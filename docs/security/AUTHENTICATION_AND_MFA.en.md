# Authentication, external accounts, and MFA

[Русский](AUTHENTICATION_AND_MFA.md) · English

## How Core issues a session

A password, a passkey or a linked Google or Telegram identity can prove the first factor. `AuthenticationFlowService` checks the account policy and looks for an active, verified TOTP factor. `SessionIssuer` creates the `auth_sessions` record and issues opaque access and refresh tokens.

For [personal Platform sign-in](../architecture/AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), the server verifies the user through a one-time exchange with the cabinet. Drive, chat, notifications and settings share a profile. Standalone organization accounts retain their own factors and permissions. Creating a personal profile never merges accounts by email.

```text
Without MFA: first factor → account policy → session
With MFA: first factor → account policy → MFA challenge → verification → session
Recovery: first factor → MFA challenge → recovery code verification → session
```

When TOTP is active, a successful first factor returns `status=mfa_required` and a one-time challenge. No access or refresh token is issued yet. The challenge is bound to the account, first-factor method, purpose, client and expiry time. After successful second-factor verification the session includes `mfa_verified_at` and a controlled `authentication_method` value such as `password+totp`.

## Google and Telegram OIDC

Public `GET /api/auth/providers` lists the code, display name and sign-in availability of each enabled provider except those using the `workspace` protocol. Google and Telegram Login use the authorization code flow with PKCE S256. The server configures the HTTPS endpoints. Its HTTP client disables redirects and limits connection and request times. Google uses `client_secret_post` and Telegram uses `client_secret_basic` at the token endpoint. The client secret stays on the server.

For each sign-in, Core generates `state`, `nonce` and a PKCE verifier. The database stores a digest of `state` and encrypts the nonce and verifier using XChaCha20-Poly1305. The callback validates the state, purpose, provider, client binding and the account and session when linking. It verifies the token signature, `iss`, `aud`/`azp`, `exp`, `iat`, `nonce` and a required `sub`. Core fetches JWKS from the configured HTTPS endpoint and caches the keys in Redis using a bounded `Cache-Control: max-age`.

For a full-page sign-in or recovery redirect, the client stores a one-time marker in `sessionStorage` with the non-secret `X-Client-Instance-ID`, a hash of `state`, the provider, purpose and expiry. The callback verifies the marker, restores the ID and removes the marker. Server-side client binding still applies. When linking in a popup, the original tab completes the request. The marker excludes tokens, the original `state`, the authorization code and the PKCE verifier. A normal reload without an OAuth marker generates a new client ID.

Core identifies a Google or Telegram user by provider and `sub`. The email address is a profile snapshot. A matching local address does not link identities or create an account. The default Google and Telegram records have `allow_registration=false`. The `platform` provider used for personal sign-in follows a separate policy.

## Linking and unlinking identities

`/api/auth/me/identities/*` applies to the signed-in account. Linking uses a separate `external_link` purpose bound to the account and session and requires recent authentication. Unique indexes and an atomic insert enforce one account per external identity and one identity per provider on an account. Core stores the permitted profile fields. It discards the authorization code, tokens, raw response and client secret.

Unlinking requires recent authentication and at least one other usable sign-in method. Linking and unlinking record an audit event and queue an email notification. Neither includes provider secrets.

## TOTP and recovery codes

Core uses TOTP with SHA-1, six digits, a 30-second step and a one-step window on either side (RFC 6238). Setup creates a pending factor and returns a Base32 secret and `otpauth://` URI during enrollment. Verification activates the factor. Core encrypts the secret with libsodium XChaCha20-Poly1305. The versioned 32-byte key comes from `AUTH_TOTP_ENCRYPTION_KEY` outside the database.

A partial unique index allows one verified active TOTP factor per account. The atomic update of `last_used_counter` prevents reuse of a code from the same time step.

Enrollment generates 10 random recovery codes and displays them once. PostgreSQL stores SHA-256 digests. A single `UPDATE ... WHERE used_at IS NULL AND revoked_at IS NULL` consumes a code. Regenerating the set requires recent MFA and a fresh TOTP code. It revokes the old set and shows the new codes once.

Disabling TOTP requires a session with recent MFA, a valid TOTP code and the current password if one exists. Core revokes the factor and recovery codes, rotates the security stamp and closes other sessions. The verified current session receives the new stamp.

## Resetting MFA via email

The request returns the same response regardless of account existence. Core sends recovery email only when TOTP is active and the address is an `email` row in `auth_identifiers` with `verified_at IS NOT NULL` and `can_recover=true`. A provider profile email does not qualify. The short-lived token is single use and stored as a digest. If the account has a password, confirmation requires the current password.

A successful reset atomically revokes TOTP and recovery codes, rotates `security_stamp`, revokes all sessions, cancels remaining challenges, writes a high-severity audit event and queues a notification. The user must enroll a new factor separately. Resetting the password leaves MFA enabled.

Interactive MFA email uses the request locale from `ClientContext`. Background notifications use `accounts.locale` or `APP_DEFAULT_LOCALE` when unset. The transaction records the language in the outbox event. The worker keeps that language on delivery and retry.

## Proof required for MFA recovery

### 1. Account with a password

```text
Verified recovery email + current password → MFA reset
```

Enter the current password and confirm the one-time token sent to the verified recovery address.

### 2. Account with a linked sign-in provider and no password

```text
Verified email → email token → reauthenticate with the linked provider → MFA reset
```

After email confirmation, `external_reauth_required` means the user must sign in again with an existing Google or Telegram identity. Start with `POST /api/auth/mfa/recovery/external/{provider}/start` and finish through the provider callback.

- The provider subject `sub` must map to the account being recovered (`auth_external_identities.account_id == recovery_account_id`).
- Core rejects an unrelated Google or Telegram identity. Email matching cannot create a new link during recovery.
- Successful reauthentication authorizes the reset without issuing a session or tokens.

### 3. No password or eligible linked provider

```text
Manual or additional recovery is required
```

If neither a password nor an enabled linked Google or Telegram sign-in is available, the response is `additional_recovery_required`. The email token alone cannot complete the reset. A passkey or personal Platform sign-in is not a recovery proof for this endpoint.

## Threat model and secrets

- **Compromised mailbox.** Recovery requires the current password or reauthentication with an eligible linked provider.
- **Provider binding.** The callback matches the verified `sub` against `core.auth_external_identities`. It cannot create a link or move an identity to a different account.
- **Email matching.** A provider email matching the recovery address does not prove account ownership.
- **MFA reset.** Core revokes factors, recovery codes and sessions, cancels challenges, rotates `security_stamp` and queues a notification to the verified email address.
- **Replay.** Email tokens, `state` and authorization codes are single use.
- **Session issuance.** The `mfa_recovery_reauth` purpose never calls `SessionIssuer`.
- **Retention.** Scheduled cleanup removes stale challenges, expired codes and unconfirmed TOTP enrollments while keeping active data.
- **Transport.** The browser and its developer tools can see data sent over HTTPS. The application does not implement a custom JSON encryption layer.
- **OAuth.** Core checks `state` against cross-site request forgery, `nonce` against ID token replay and PKCE against authorization code interception.
- **Provider configuration.** Endpoints and issuer come from server configuration. The request cannot replace them.
- **Audit and logs.** Passwords, raw tokens, TOTP secrets, recovery code hashes, ID tokens and client secrets stay out of logs and audit metadata.
- **Rate limits.** External sign-in, recovery initiation, callbacks, linking and passkey operations have separate limits. When required protection is unavailable, the operation fails closed.

## WebAuthn Level 3 passkeys in Core

### 1. Architecture and library

Core uses `web-auth/webauthn-lib` directly in Yii3. The exact version is pinned in the [Core composer.lock](../../apps/backend/composer.lock). Commercial has a separate [composer.lock](../../apps/control-plane/composer.lock). Migration `014_passkey_runtime.sql` extended `core.auth_passkeys` with `transports`, `backup_eligible` and `backup_state`. See the [schema reference](../database/SCHEMA_REFERENCE.en.md#inventory) for current fields and table counts.

### 2. Discoverable credentials and user privacy

With `residentKey: required` a user can select a passkey without first entering a username or email address. `WebAuthnPolicy::makeUserHandle()` uses `IdentifierDigestService` to generate an opaque 32-byte `userHandle`. Core sends a stable alias and a generic `displayName` in the request language. Changing the language leaves the handle and alias unchanged. The registration options omit the raw account UUID, personal name and email address.

### 3. Relying party and origin

Core verifies the relying party ID (`AUTH_WEBAUTHN_RP_ID`) and origin (`AUTH_WEBAUTHN_ORIGINS`). A mismatched relying party or a cross-origin ceremony is rejected.

### 4. Signature counters

- For `backupEligible = true`, Core accepts a zero counter and records usage without requiring a monotonic counter.
- For `backupEligible = false`, Core compares the counters when both the stored and incoming values are positive. A repeated or lower positive value triggers `SecurityAction::PASSKEY_COUNTER_ANOMALY` and blocks sign-in. The usage update also checks the previous stored value.

### 5. User presence and verification

User presence (UP) and user verification (UV) are required at registration and sign-in. Core requests `userVerification: required`, rejects responses without the UV flag and never downgrades the requirement to `preferred`.

### 6. MFA

A passkey proves the first factor. With an active verified TOTP factor, Core returns `status: mfa_required` and a challenge token. The user must supply a six-digit TOTP code or a recovery code before Core issues a session.

### 7. Preserving the last sign-in method

`AccountAuthenticationMethodsPolicy` and `CredentialMutationGuard` count the password, active passkeys and linked identities whose provider is enabled for sign-in. If removing a passkey would leave no usable method, `DELETE /api/auth/me/passkeys/{id}` returns `409 Conflict` with `auth.identity.last_method`.

### 8. Transactional notifications

Registration and revocation queue `auth.passkey.registered` and `auth.passkey.revoked` through `core.outbox_events`. The worker delivers HTML and plain text to the verified email address. The `ru-RU` and `en-US` HTML templates specify `viewport` and `charset`.

### 9. Audit and secrets

`SecurityAuditService` records security events in `core.audit_events`. There is no separate `core.security_audit_logs` table. Event constants include `PASSKEY_REGISTRATION_STARTED`, `PASSKEY_REGISTRATION_COMPLETED`, `PASSKEY_REGISTRATION_FAILED`, `PASSKEY_AUTHENTICATION_SUCCEEDED`, `PASSKEY_AUTHENTICATION_FAILED`, `PASSKEY_COUNTER_ANOMALY`, `PASSKEY_RENAMED` and `PASSKEY_REVOKED`. Audit metadata excludes raw credentials, public keys, signatures, `clientDataJSON`, challenge tokens and private key material.

### 10. Rate limits

If the Redis-backed rate limiter is unavailable, protected operations fail closed. `passkeyAuthStartLimit` and `passkeyAuthCompleteLimit` limit sign-in starts and completions per IP address. `passkeyRegisterCompleteLimit` applies to registration completion by IP address and by account.

### 11. Concurrency and atomic updates

- Within the transaction, Core updates `core.auth_challenges` only if `consumed_at IS NULL`, `cancelled_at IS NULL`, `expires_at > now()` and `attempts < max_attempts`. A single request can consume a given challenge.
- Registration checks `sessionId` and `clientBinding`. `AuthenticationFlowService::clientBinding()` uses the client instance ID, client type and user agent.
- For a credential without backup eligibility, `WHERE sign_count = :expected_count` prevents a late response from overwriting a concurrent change.
- Revoking a passkey and unlinking an identity both lock the account with `FOR UPDATE NOWAIT` and count the remaining sign-in methods under that lock.
- The WebAuthn JSON response limit is 32 KiB. Core checks the size before deserialization.
- Core keeps only the `internal`, `usb`, `nfc`, `ble`, `hybrid` and `smart-card` transports.

## API

- `POST /api/auth/login`, `POST /api/auth/mfa/verify`.
- Personal sign-in through `POST /api/control/me/workspace-login` and `POST /api/auth/workspace-login`. For [clients without cookies](../architecture/AUTHENTICATION_AUTHORIZATION.en.md) both paths end in `/native`.
- `GET /api/auth/providers`, `POST /api/auth/external/{provider}/start`, `GET /api/auth/external/{provider}/callback`.
- `GET /api/auth/me/identities`, `POST /api/auth/me/identities/{provider}/link/start`, `GET /api/auth/me/identities/{provider}/link/callback`, `DELETE /api/auth/me/identities/{provider}`.
- `GET /api/auth/mfa`, `POST /api/auth/mfa/totp/setup`, `POST /api/auth/mfa/totp/confirm`, `DELETE /api/auth/mfa/totp`, `POST /api/auth/mfa/recovery-codes/regenerate`.
- `POST /api/auth/mfa/recovery/request`, `POST /api/auth/mfa/recovery/confirm`.
- `POST /api/auth/mfa/recovery/external/{provider}/start`, `GET /api/auth/mfa/recovery/external/{provider}/callback`.
- `POST /api/auth/passkeys/authentication/start`, `POST /api/auth/passkeys/authentication/complete`.
- `POST /api/auth/passkeys/registration/start`, `POST /api/auth/passkeys/registration/complete`.
- `GET /api/auth/me/passkeys`, `PATCH /api/auth/me/passkeys/{id}`, `DELETE /api/auth/me/passkeys/{id}`.

Authenticated self-service routes take the account from `AuthenticatedIdentity`. They require no administrative RBAC role.
