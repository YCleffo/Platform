# Authentication, external accounts, and MFA

[Русский](AUTHENTICATION_AND_MFA.md) · English

## Single session creation boundary

Password, Google, and Telegram prove the first factor and do not issue Platform tokens directly. `AuthenticationFlowService` checks account rules and the presence of an active verified TOTP. Only `SessionIssuer` creates `auth_sessions` and provides a pair of opaque tokens.

For [personal Platform sign-in](../architecture/AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), the server verifies the user through a one-time exchange with the cabinet. Drive, chat, notifications and settings share a profile. Standalone organization accounts retain their own factors and permissions. Creating a personal profile never merges accounts by email.

```text
Without MFA: first factor → account policy → session
With MFA: first factor → account policy → MFA challenge → verification → session
Recovery: first factor → MFA challenge → recovery code verification → session
```

When the active TOTP is active, the first factor returns `status=mfa_required` and a one-time verification request without access/token updates. The verification is related to the account, the first factor method, assignment, client, and duration. After the second factor, the session contains `mfa_verified_at`; `authentication_method` uses controlled values, such as `password+totp`.

## Google and Telegram OIDC

Public `GET /api/auth/providers` shows the code, display name, and accessibility. Google and modern Telegram Login use PKCE S256 for code authentication. Provider addresses are fixed by the server and use HTTPS; client URLs are not accepted. The HTTP client prohibits redirection, limits connection and request time, without creating SSRF opportunities. Google verifies the token request via `client_secret_post`, Telegram via `client_secret_basic`. The secret is only transmitted between servers and does not reach the browser.

For each login, the server creates cryptographic `state`, `nonce` and the PKCE verification secret. In the database — only the hash `state`; `nonce` and the verification secret are located in a encrypted container XChaCha20-Poly1305. The reverse call verifies `state`, purpose, provider, account/session binding upon connection, client binding, token signature, `iss`, `aud`/`azp`, `exp`, reasonable `iat`, `nonce`, mandatory `sub`. JWKS is loaded only from a fixed HTTPS address and cached in Redis by `Cache-Control: max-age` within safe limits.

The interface transfers the non-secret `X-Client-Instance-ID` through full-page redirection of login/recovery via a one-time marker `sessionStorage` together with the hash `state`, provider, assignment, and duration. After successful verification of the marker, the reverse call restores the ID and removes the marker; client server binding is required. The ID is not restored in the pop-up binding window: completion terminates the original tab. Tokens, original `state`, code, and verification secret are not written into the marker. A normal restart without an OAuth marker creates a new ID.

Google `sub` and Telegram account — the only keys for external records. Email is only a snapshot: matching local email does not link the records or create an Account automatically. Registration via social login has been disabled by the DB policy `allow_registration=false`.

## Explicit binding and unbinding

`/api/auth/me/identities/*` only works with the current Account. The binding uses a separate assignment `external_link`, associated with the account/session, and requires recent identity confirmation. Unique indices and atomic insertion prevent the external entity from belonging to two accounts and two entries from the same provider on one account. Only the permitted profile snapshot is saved; the authentication code, tokens, original response, and client secret are not saved.

Unbinding requires recent verification and is disabled if no password, other external record, or active access key remains. Both actions log an audit and email notification without provider secrets.

## TOTP and backup codes

TOTP follows RFC 6238: SHA-1, 6 digits, 30-second interval, ±1 step window. The connection start creates a waiting factor and outputs the Base32 secret and URI `otpauth://` only during connection. The factor is inactive until successful verification. The secret is stored only as libsodium XChaCha20-Poly1305 ciphertext; the versioned key 32 bytes comes from `AUTH_TOTP_ENCRYPTION_KEY` and is outside the DB.

A partial unique index allows one active verified TOTP per Account. `last_used_counter` is incremented atomically: a code cannot be accepted again at the same time step.

Verification generates 10 random backup codes. Opened codes are shown once; PostgreSQL receives SHA-256. Usage is a single atomic `UPDATE ... WHERE used_at IS NULL AND revoked_at IS NULL`. Code updates require recent MFA and new TOTP, cancels previous ones and shows the new set once.

Disabling TOTP requires a session with recent MFA, active TOTP, and the current password if it exists. The factor and backup codes are invalidated, the security tag changes, and other sessions are closed; the clearly verified current session is saved with a new tag.

## Resetting MFA via email

Zapytanie zawsze odpowiada w ten sam sposób. Kanał — tylko potwierdzony `auth_identifiers` typ `email` z `verified_at IS NOT NULL` i `can_recover=true`; zdjęcie e-mail od dostawcy usług internetowych nie pasuje. Token is used once and has a short duration and is stored as a hash. If a password is present, confirmation requires the current password.

Success atomically cancels TOTP and backup codes, changes the security tag, closes all sessions, cancels pending checks, writes a high-priority audit, and adds a transaction notification to the queue. No new TOTP is created. Password reset does not disable MFA.

Interactive MFA messages use a specific language of the current `ClientContext`. The background notification uses `accounts.locale`, otherwise `APP_DEFAULT_LOCALE`. The language is recorded in the outgoing event before transaction settlement, and is not recalculated by the processor.

## Level of MFA confirmation during restoration

### 1. Account with password

```text
Verified recovery email + current password → MFA reset
```

It is necessary to confirm the one-time token from the email on a verified email and enter the active password.

### 2. Only external access

```text
Verified email → email token → reauthenticate with the linked provider → MFA reset
```

For accounts without a password, accessing email **does not allow** disabling TOTP due to available bound external record. After email confirmation, the `external_reauth_required` state requires re-entry via `POST /api/auth/mfa/recovery/external/{provider}/start` and reverse call.

- `sub` provider must belong to the restored account: `auth_external_identities.account_id == recovery_account_id`.
- Strange Google/Telegram and automatic email binding are prohibited.
- A second check **does not create a session or issue tokens**; it only proves the right to complete the reset.

### 3. No ways to log in remaining

```text
Manual or additional recovery is required
```

Without a password and available external email provider, it is insufficient. The `additional_recovery_required` is returned to the anonymous client without revealing details.

## Threat model and secrets

- **Email compromise:** additionally, the current password or bound Google/Telegram.
- **Account provider binding:** the reverse call compares the valid `sub` with `core.auth_external_identities`; strange accounts, new bindings upon restoration, and transferring external records are prohibited.
- **Email binding:** matching the provider and recovery email addresses does not prove identity.
- **Bypassing MFA via restoration:** reset immediately cancels factors/codes, removes checks and sessions by replacing `security_stamp`, sends a mandatory notification to the verified email address.
- **Repeat of reverse call:** email tokens, `state` and authentication code are one-time; repetition is prohibited.
- **Session provisioning:** restoration is separate from login; assigning `mfa_recovery_reauth` does not trigger `SessionIssuer`.
- **Accumulation of old data:** periodic cleanup removes outdated checks, codes, and unverified TOTP connections without deleting active data.
- **Transport:** TLS does not hide content from browser and DevTools owner; self-encrypted JSON over HTTPS is prohibited.
- **OAuth:** `state` protects against CSRF, `nonce` — against token token repetition, PKCE — against code interception.
- **Addresses and provider publisher:** not taken from request, excluding SSRF and replacement of provider detection.
- **Audit, logs, API:** passwords, secret tokens, TOTP secrets, backup key hashes, ID tokens and client secrets are not logged or copied into audit metadata.
- **Frequency:** independent restrictions on external login, start of restoration, reverse call, connection verification, access keys and IP prohibit action when protection is unavailable.

## Implementation of WebAuthn Level 3 access keys

### 1. Architecture and library

Integration uses `web-auth/webauthn-lib:5.3.9` directly in Yii3, without integration packages for Symfony. The table `core.auth_passkeys` has been extended `014_passkey_runtime.sql`: `transports`, `backup_eligible`, `backup_state`. This table migration does not add; [catalog](../database/README.en.md) contains 50 tables Core and 3 Runtime.

### 2. Detected data and user privacy

`residentKey: required` allows entry without a prior login or email. `userHandle` is deterministically calculated as the first 32 bytes of `HMAC-SHA256(account.id, identifier_hmac_key)`, excluding the transmission of actual UUIDs, emails, or PD authenticators and client context.

### 3. Trusted party and source

`AUTH_WEBAUTHN_RP_ID` and allowed sources `AUTH_WEBAUTHN_ORIGINS` are strictly verified by the server. Inter-source requests and mismatched RP ID are rejected.

### 4. Counter for synchronized and hardware keys

- For synchronized keys with `backupEligible = true`, such as Apple iCloud Keychain, Google Password Manager, 1Password, the counter may remain 0 at WebAuthn Level 3.
- For hardware FIDO2 keys, such as YubiKey, `backupEligible = false` requires `counter > last_sign_count`. Overwrite or reduction is recorded as `SecurityAction::PASSKEY_COUNTER_ANOMALY` and blocks access.

### 5. Presence and user verification

User presence (UP) is mandatory. User verification (UV) by biometrics or PIN is required during both registration and every sign-in: `userVerification: required`. Do not downgrade to `preferred`. A response without the UV flag is rejected.

### 6. MFA

Access key proves the **first factor**. When configured as a confirmed TOTP, it **does not bypass MFA**: `status: mfa_required` and the verification token require a six-digit TOTP code or a backup code. The session is issued after the second factor.

### 7. The last method of login

`AccountAuthenticationMethodsPolicy` and `CredentialMutationGuard` consider keys along with passwords and external records. `DELETE /api/auth/me/passkeys/{id}` provides `409 Conflict`, `auth.identity.last_method`, if no password remains, Google/Telegram or another active key.

### 8. Transactional notifications

Registration and cancellation create `auth.passkey.registered`, `auth.passkey.revoked`. `ru-RU`/`en-US` templates contain HTML with `viewport`/`charset` and regular text; the transactional `core.outbox_events` sends them to confirmed email.

### 9. Audit and secrets

Security events go through `SecurityAuditService` in `core.audit_events`; `core.security_audit_logs` is absent. Constants: `PASSKEY_REGISTRATION_STARTED`, `PASSKEY_REGISTRATION_COMPLETED`, `PASSKEY_REGISTRATION_FAILED`, `PASSKEY_AUTHENTICATION_SUCCEEDED`, `PASSKEY_AUTHENTICATION_FAILED`, `PASSKEY_COUNTER_ANOMALY`, `PASSKEY_RENAMED`, `PASSKEY_REVOKED`. Audits do not include original data, open keys, signatures, `clientDataJSON`, verification tokens, and closed material.

### 10. Frequency limit

When Redis is unavailable, actions are prohibited. `passkeyAuthStartLimit` limits the start of login by IP; `passkeyAuthCompleteLimit` limits the end by IP; `passkeyRegisterCompleteLimit` limits the registration and account termination by IP and account.

### 11. Competition and atomic checks

- Verification consumption — the first step of the transaction: `UPDATE core.auth_challenges SET consumed_at = now() WHERE id = :id AND consumed_at IS NULL`. Only one from the competing requests changes the line, the others receive a refusal.
- Registration is linked to `sessionId` and `clientBinding: hash(clientInstanceId + clientType + userAgent)`; unauthorized sessions/client are blocked.
- The hardware counter changes at `WHERE sign_count = :expected_counter`; an outdated competitor response does not overwrite it.
- The key feedback and external record are protected by `SELECT id FROM core.accounts WHERE id = :id FOR UPDATE NOWAIT` and re-counting of methods. This eliminates TOCTOU race for removing the last login methods simultaneously.
- The WebAuthn JSON response is limited to 32 KiB in API handlers and service, protecting against large structures and DoS.
- Only transports `internal`, `usb`, `nfc`, `ble`, `hybrid`, `smart-card` are allowed; unsupported and harmful values are discarded.

## API

- `POST /api/auth/login`, `POST /api/auth/mfa/verify`.
- Personal sign-in through `POST /api/control/me/workspace-login` and `POST /api/auth/workspace-login`. For [clients without cookies](../architecture/AUTHENTICATION_AUTHORIZATION.en.md) both paths end in `/native`.
- `GET /api/auth/providers`, `POST /api/auth/external/{provider}/start` and reverse call.
- `GET /api/auth/me/identities`, start/end of linking and dislinking.
- `GET /api/auth/mfa`, start/confirmation/off TOTP, updating backup codes.
- `POST /api/auth/mfa/recovery/request`, `POST /api/auth/mfa/recovery/confirm`.
- `POST /api/auth/mfa/recovery/external/{provider}/start`, `GET /api/auth/mfa/recovery/external/{provider}/callback`.
- `POST /api/auth/passkeys/authentication/start`, `POST /api/auth/passkeys/authentication/complete`.
- `POST /api/auth/passkeys/registration/start`, `POST /api/auth/passkeys/registration/complete`.
- `GET /api/auth/me/passkeys`, `PATCH /api/auth/me/passkeys/{id}`, `DELETE /api/auth/me/passkeys/{id}`.

All self-service routes receive Account only from `AuthenticatedIdentity` and do not require RBAC administrative roles.
