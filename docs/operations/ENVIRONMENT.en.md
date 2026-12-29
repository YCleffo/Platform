# Configuration and secrets

[Русский](ENVIRONMENT.md) · English

The root `.env` stores local configuration and is excluded from Git and the project archive. For `scripts/init-env.ps1`, use one `NAME=value` entry per line with no spaces around the equals sign. The script generates missing secrets and restricts file access to the current Windows user and SYSTEM.

On subsequent runs the script rebuilds the file from `.env.example`. It keeps populated values, but derives `DB_USER` and `DB_PASSWORD` from `CORE_RUNTIME_ROLE` and `CORE_RUNTIME_PASSWORD`, sets `BACKUP_ENABLED=false` and skips additional variables beginning with `CONTROL_TEST_` or `POSTGRES_TEST_`. Blank fields take the template defaults. For standalone Core, set `WORKSPACE_IDENTITY_ORIGIN` to an empty value after preparing the file.

For staging and production, use template [.env.prod.example](../../.env.prod.example) with override [compose.prod.yaml](../../compose.prod.yaml) (immutable `prod`/`app` images, `APP_DEBUG=0`, disabled Mailpit, removed host ports for DB/Redis, Redis with mandatory password and CPU/RAM/pids restrictions) and example reverse proxy [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) with HSTS, CSP and body limits. Do not transfer development keys, `TRUSTED_PROXIES=""` or `LOCAL_MAIL_ENABLED=true` into the production environment.

| Parameters | Purpose |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT`, `REALTIME_PORT` | Host ports for Core, Commercial and Realtime. Defaults are `8080`, `8090` and `8084`. Vite reads the first two from the root `.env`. It proxies `/ws` through Core to `backend-realtime:8084` inside Docker |
| `APP_DEFAULT_LOCALE` | Last resort for Core requests and background email when the recipient has no preferred language. The default is `ru-RU`. Use `en-US` for English. [Language selection](../architecture/INTERNATIONALIZATION.en.md) |
| `EDUCATION_ENABLED`, `VITE_EDUCATION_ENABLED` | Enable the server module and frontend routes separately. Both switches default to off. [Module setup and access](../architecture/EDUCATION_BACKEND.en.md) |
| `VITE_CORE_PROXY_TARGET`, `VITE_COMMERCIAL_PROXY_TARGET`, `VITE_REALTIME_PROXY_TARGET`, `VITE_LIVEKIT_PROXY_TARGET` | Local development proxy targets. [Configuring Vite](../../apps/frontend/README.en.md#development-and-checks) |
| `WORKSPACE_IDENTITY_ORIGIN` | Trusted Commercial server for the Core API and Realtime. Use an HTTPS origin without a path, for example `https://accounts.example.org`. Leave empty for standalone Core. Local Compose uses `http://control-plane:8000` and isolated tests use `http://control-plane-test:8000`. The browser must reach `/api/control` and `/api/auth` on the same origin |
| `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE`, `CONTROL_PLANE_URL`, `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF` | Managed installation settings. Leave all of them empty for standalone Core. An installation is managed when its database record exists, when the identifier or deployment mode is set, or when the Control Plane address and the credential reference are set together. A reference without an address enables nothing. Use `env:CONTROL_PLANE_DEPLOYMENT_CREDENTIAL` for a managed installation |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Two independent databases; PASSWORD values are passwords for existing PostgreSQL roles |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Explicit Core database connection settings outside Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | In development, Compose uses `redis:6379` internally and publishes `REDIS_PORT` on loopback. Its local Redis runs without a password. The production override requires a password and removes the host port |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Independent Symfony and Commercial token secrets. The first also protects integration credentials |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Hashing of identifiers and fingerprints |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Separate XChaCha20-Poly1305 keys, each containing 32 random bytes encoded as Base64 |
| `MEDIA_PLAYBACK_KEY` | Required independent Media playback ticket key. Encode 32 random bytes as Base64 and use the same value on every Media node. Never reuse the TOTP key. |
| `MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS` | Defaults to `false`. Explicitly enable `true` during an upgrade only while previously issued tickets must still verify. `backend-test` and `backend-production-smoke` force `false` regardless of the deployment setting. |
| OAuth, SMTP, YooKassa | The provider issues the credentials. Enter a new shop key at `/operator/payments` |
| `CONTROL_PRIVACY_PROVIDER_DECISIONS` | Commercial transfer approvals for individual recipients |
| `CONTROL_YOOKASSA_WEBHOOK_IPS` | Optional CIDR allowlist for incoming YooKassa notifications. An empty list disables IP filtering. Rate limiting and provider verification still apply |
| `S3_*` | S3 endpoints, buckets and credentials. Only server-side containers receive storage keys. The frontend and agents use the platform API and authorized transfers |
| `MEDIA_*` | The API and worker share timeouts, file size and duration limits, and processing settings. The scheduler receives `MEDIA_CLEANUP_*`. The Core image includes FFmpeg and FFprobe |
| `MEDIA_WORKER_ENABLED`, `MEDIA_WORKER_REQUIRED` | Use `true` or `false`. Development enables the worker by default and makes it optional for Core readiness. With `MEDIA_WORKER_REQUIRED=true`, a disabled or unresponsive worker blocks `/health/ready`. The production override `compose.prod.yaml` enforces both flags |
| `WEB_PUSH_*` | `WEB_PUSH_ENABLED`, VAPID subject and key pair, and an exact list of allowed browser Push hosts. Keep the private key on the server |
| `WEB_PUSH_PREVIEW` | `generic` by default. `title` and `full` can expose text on the lock screen. Review the privacy implications before enabling either mode |
| `NOTIFICATIONS_EMAIL_LINK_BASE` | Absolute application origin for links in notification emails. An empty value disables email delivery for general notification categories |
| `STORAGE_CLEANUP_*`, `STORAGE_ORPHAN_SCAN_*` | Independent scheduler jobs for permanent cleanup and read-only inventory. Both default to off. See [storage maintenance](STORAGE_02.en.md#migration-and-object-cleanup) |

Compose connects Core to `postgres:5432` and Commercial to `control-postgres:5432` on separate networks. Core requires its own `DB_*` settings. It cannot infer them from `POSTGRES_*`. A dedicated deployment can use `DB_PASSWORD_FILE` at the designated secret path.

The [job table](../architecture/BACKGROUND_JOBS.en.md) lists scheduler defaults. The base Compose file does not forward the following process settings. Putting them in the root `.env` alone leaves the defaults in effect.

- Core reads `CORE_BILLING_NOTIFICATIONS_ENABLED`, `CORE_BILLING_NOTIFICATIONS_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_BATCH_LIMIT` for billing sync and cleanup of closed Push deliveries and revoked subscriptions. The cleanup limit applies separately to each table.
- Workspace uses `WORKSPACE_OPERATIONS_ENABLED`, `WORKSPACE_OPERATIONS_INTERVAL_SECONDS`, `WORKSPACE_OPERATIONS_BATCH_LIMIT`, `WORKSPACE_TRASH_CLEANUP_ENABLED`, `WORKSPACE_TRASH_CLEANUP_INTERVAL_SECONDS`, `WORKSPACE_TRASH_CLEANUP_BATCH_LIMIT`.
- Commercial uses `CONTROL_PLAN_CHANGES_ENABLED`, `CONTROL_PLAN_CHANGES_INTERVAL_SECONDS`, `CONTROL_PLAN_CHANGE_REFUND_FINALIZATION_ENABLED`, `CONTROL_PLAN_CHANGE_REFUND_FINALIZATION_INTERVAL_SECONDS`, `CONTROL_PLAN_CHANGE_RECOVERY_ENABLED`, `CONTROL_PLAN_CHANGE_RECOVERY_INTERVAL_SECONDS`. The billing clock test override sets `CONTROL_PLAN_CHANGES_INTERVAL_SECONDS` to one second.

For `APP_ENV=prod`, follow the [startup checks](../architecture/SECURITY_HARDENING.en.md#verification-of-production-configuration) for authentication, the database, Media, calls and Web Push. The production Compose override requires `REDIS_PASSWORD`. Configure `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES` and `AUTH_PUBLIC_BASE_URL` for the deployment. Test the configured `S3_ACCESS_KEY_ID` and `S3_SECRET_ACCESS_KEY` using `/health/storage`. PHP startup alone does not validate these connections. Set `S3_PUBLIC_ORIGIN` in the Caddy environment and align `MAX_UPLOAD_SIZE` with Storage and Media limits.

Local email goes to Mailpit on SMTP `mailpit:1025`. View messages at `http://localhost:8025`. In the Core `dev` configuration, `LOCAL_MAIL_ENABLED=true` and `LOCAL_MAIL_COUNTRY=RU` register this destination. With the local flag set, a different SMTP host, port or TLS setting is rejected. Commercial uses the local `smtp` entry in `CONTROL_PRIVACY_PROVIDER_DECISIONS` from `.env.example`. Mailpit requires no SMTP password. Disable the local flag and configure the provider before using external SMTP. Production Core excludes the local profile.

## Switching Media playback keys

Before upgrading, generate `MEDIA_PLAYBACK_KEY` in the secret store and distribute it to all nodes. Production startup requires a valid independent key. To preserve active links, explicitly set `MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS=true` before switching and keep the previous TOTP key unchanged. Otherwise clients must request new links.

Coordinate the traffic switch. Old nodes cannot read `v4.` tickets. Updated nodes issue only `v4.` tickets and use the previous key solely to verify unprefixed tickets when transition mode is enabled. Turn transition mode off on every node 7200 seconds after the last old issuance. Rotating `MEDIA_PLAYBACK_KEY` immediately invalidates links issued under that key. Standalone Education uses `EDUCATION_LOCAL_MEDIA_PLAYBACK_KEY` and `EDUCATION_LOCAL_MEDIA_TRANSITION`.

## Messenger calls

Calls require [Chat and Realtime](../architecture/CHAT_ARCHITECTURE.en.md#messenger-calls), an HTTPS frontend and a running `backend-scheduler`. The default `CALLS_MEDIA_PROVIDER=disabled` hides call actions. Set it to `livekit` and add the `calls` profile to the existing Compose profiles. Apply the current Core migrations before startup. The profile runs LiveKit for WebRTC and a separate Coturn service for relaying media.

| Variables | Configuration |
| --- | --- |
| `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` | API identifier and an independent random secret of at least 32 characters. Use letters, digits, hyphens and underscores. Core and LiveKit use these values |
| `LIVEKIT_INTERNAL_URL`, `LIVEKIT_SIGNAL_PORT` | Core uses `http://livekit:7880` over the internal network. Caddy proxies `/livekit/rtc` and its subpaths to `127.0.0.1:7880`. To change the local port, set the same variable in Compose and Caddy. Vite supports `VITE_LIVEKIT_PROXY_TARGET` |
| `LIVEKIT_NODE_IP`, `LIVEKIT_MEDIA_BIND_IP` | Advertised SFU IPv4 address and host bind address. Specify an interface reachable by clients or forward the media ports to it. Host publication defaults to loopback |
| `LIVEKIT_UDP_PORT`, `LIVEKIT_TCP_PORT` | Direct WebRTC uses UDP 7882 and fallback TCP 7881. Keep the port numbers when translating addresses |
| `LIVEKIT_TURN_HOST`, `LIVEKIT_TURN_PUBLIC_IP`, `LIVEKIT_TURN_BIND_IP` | TURN hostname, public IPv4 relay address and host bind address. Clients and the SFU must reach TURN. Use a dedicated interface or configure TCP and UDP routing |
| `LIVEKIT_TURN_SHARED_SECRET` | Independent random key of at least 32 letters, digits, hyphens or underscores. LiveKit and Coturn use it to issue temporary TURN credentials |
| `LIVEKIT_TURN_CERT_FILE`, `LIVEKIT_TURN_KEY_FILE` | Full certificate chain for the TURN hostname and private key. Create the files before startup. Grant read access to the Coturn container user and restrict access to the key |
| `LIVEKIT_TURN_UDP_PORT`, `LIVEKIT_TURN_TLS_PORT`, `LIVEKIT_TURN_TLS_PUBLIC_PORT` | Public UDP 3478, local TLS 5349 and advertised TCP 443. Forward TCP 443 on the TURN address to the local TLS listener. For a shared address, use a TCP proxy with SNI routing and TLS passthrough |
| `LIVEKIT_RELAY_MIN_PORT`, `LIVEKIT_RELAY_MAX_PORT` | UDP relay ports 49160 through 49259. Allow traffic in both directions between the SFU and this range. Expand the range as concurrent usage increases |

Validate the enabled profile with `docker compose --profile calls config --quiet`. Start `docker compose --profile calls up -d livekit turn backend backend-realtime backend-scheduler` with the installation's existing configuration files. Protect environment secrets and exclude signaling parameters from logs. Restart Coturn after certificate renewal. Verify a call from two networks and inspect the selected route in the debug panel.

[LiveKit deployment](https://docs.livekit.io/transport/self-hosting/deployment/) · [WebRTC ports](https://docs.livekit.io/transport/self-hosting/ports-firewall/) · [Coturn settings](https://github.com/coturn/coturn/blob/4.19.2/examples/etc/turnserver.conf)

## Payments and website statistics

Commercial settings apply to the entire installation. Access to `/operator` requires an active assignment. Payment providers require a financial operator. Website statistics require a privacy operator. Confirm sign-in and MFA to read or change settings. Renew the confirmation in session security when it expires. [Platform owner permissions](../architecture/COMMERCIAL_SECURITY.en.md)

### Installation

1. Apply Commercial migrations, configure HTTPS and trusted proxies, and start the Commercial scheduler. Check that `CONTROL_YOOKASSA_RETURN_URL` points to `/payments/return`. Use the dedicated `/metrics-frame.html` rule for counters in the [Caddy example](../../infra/proxy/Caddyfile.example).
2. Set `CONTROL_PRIVACY_PROVIDER_DECISIONS` for each recipient. Preserve existing entries, including SMTP. The initial `{}` blocks transfers. Use the verified country and the reference to the actual approval. [Recipients and cross-border transfers](../privacy/PROCESSORS_AND_TRANSFERS.en.md)
3. Back up `CONTROL_APP_SECRET` separately from the database. Commercial derives an encryption key for integration secrets from this value. Recovery requires the original secret. Changing it requires transferring encrypted entries or re-entering credentials for all shops and reports. Rotate a single shop key in the operator form.

| Recipient | Purposes | Categories |
| --- | --- | --- |
| `yookassa` | `payment`, `refund`, `fiscal_receipt` | `payment_reference`, `billing_contact`, `fiscal_details` |
| `yandex_metrica`, `google_analytics` | `site_analytics` for collection, `analytics_report` for reports | `public_page`, `browser_identifier`, `network_metadata` for collection, `counter_reference` for reports |

Example for a shop in Russia. Replace the reference with the actual approval for your organization.

```json
{
  "yookassa": {
    "status": "allowed",
    "country": "RU",
    "evidence_reference": "vault://privacy/merchant-contract",
    "purposes": ["payment", "refund", "fiscal_receipt"],
    "data_categories": ["payment_reference", "billing_contact", "fiscal_details"]
  }
}
```

For transfers outside Russia, supply `adequacy_status` (`adequate` or `non_adequate`), a timestamp in `notification_submitted_at`, `notification_evidence_reference` and `regulator_decision` (`pending` or `no_restriction`). For a country without adequate protection, also supply `regulator_review_until`. Verify actual routing, notification requirements and applicable restrictions before enabling the service. [Article 12 of Federal Law 152-FZ](https://www.consultant.ru/document/cons_doc_LAW_61801/e4ebbe1780de623c7cf32a59ca82a7bb523a25dd/)

### YooKassa shop

1. Before getting a key, open `/operator/payments`, enter the merchant details and confirm publication. Choose **Publish documents before connecting the shop**. Check the plans and six documents at `/legal` against the merchant, agreement and cash register. [YooKassa website requirements](https://yookassa.ru/docs/support/payments/onboarding/arrangement)
2. In YooKassa, enable card payments or SBP, separate receipts after settlement and recurring payments as needed. Check the place of payment and the online settlement indicator. Configure HTTP notifications at `https://<domain>/api/control/webhooks/yookassa` for `payment.succeeded`, `payment.canceled` and `refund.succeeded`. [Webhooks](https://yookassa.ru/developers/using-api/webhooks) [Separate receipts](https://yookassa.ru/developers/payment-acceptance/receipts/54fz/other-services/basics)
3. In `/operator/payments` select YooKassa. Enter the shop ID and secret key, choose test or live mode, tax regime, VAT rate and payment subject. Supply the registered name, INN, OGRN or OGRNIP, address, phone with country code, email and HTTPS website origin. A single previously published merchant profile is prefilled. Confirm publication.
4. Choose **Verify and enable**. The server checks `GET /v3/me`, the mode, status, available methods, fiscalization and INN when supplied. Commercial encrypts the key. After saving, the page displays the available methods and publication link. Leave the key blank to recheck the same shop. [YooKassa API](https://yookassa.ru/developers/api)
5. In an isolated installation, make a test payment, inspect the status and separate receipt in the cabinet, then issue a refund. Use a separate live shop for real sales. Keep access to prior shops for reconciliation and refunds. **Disable payments** stops new transactions. [Test payments](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing)

The `full_payment` mode applies to full settlement on delivery of the service. Prepayments, advances or separate offsets need the appropriate fiscal flow. Confirm the settlement type for each plan and renewal with the accountant. The 22% and 22/122 VAT rates correspond to codes `11` and `12`. [Fiscal data](https://yookassa.ru/docs/support/payments/tax-sync/ffd-updates) [VAT from 2026](https://www.nalog.gov.ru/rn77/promo/new2026/)

For an existing `secret_ref=env:YOOKASSA_SECRET_KEY` shop, keep the variable until the operator enters the key in the form. Fiscal parameters become fixed once the shop has payment attempts. Use a separate shop for a different fiscal policy.

### Website statistics

In `/operator/analytics`, select the service and enter a Yandex Metrica counter ID or a GA4 measurement ID starting with `G-`. Check the merchant details and confirm publication. The HTTPS origin must match the website. Without a reporting credential, the server validates the identifier format and collection approval. Enable or disable each counter independently.

For operator reports, supply an OAuth token with `metrika:read`. GA4 additionally needs the numeric property ID and a read-only service account JSON key or a valid OAuth token. Grant access to the property in Google Analytics and enable the Analytics Data API. Saving a credential runs a test query. Replace expired OAuth tokens in the form. [Metrica authorization](https://yandex.ru/dev/metrika/ru/intro/authorization) [Google Analytics Data API](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/properties/runReport) [Service accounts](https://developers.google.com/identity/protocols/oauth2/service-account)

The report includes visits, visitors, page views, trends, sources and public pages over 7, 30, 90 or 365 days including today in UTC. Changing an identifier or removing the credential disables access to prior reports. Visitors choose counters independently in cookie settings. [Yandex Metrica](https://yandex.ru/support/metrica/ru/objects/hit.html) [GA4 page views](https://developers.google.com/analytics/devguides/collection/ga4/views)

### Legal basis and publication

The six documents appear at `/legal`. Checkout links to the version the customer accepts. Before publication, verify the terms against the actual services and merchant details, and confirm the installation's retention periods, recipients and request handling.

- Offers and acceptance are governed by [Article 437 of the Civil Code](https://www.consultant.ru/document/cons_doc_LAW_5142/1a77b2ec302d6a384a228dff59e53680ccffaaca/) and [Article 438](https://www.consultant.ru/document/cons_doc_LAW_5142/912ecd30f8655752c373ce4bde835b3832154b11/).
- Provide a channel for refund requests and electronic withdrawal of authorization to use saved payment details. Stop new charges under the authorization once withdrawn. [Article 32 of the Consumer Protection Law](https://www.consultant.ru/document/cons_doc_LAW_305/758e2cfdf136a621c8f66dcb3372b772c7b5e6e8/) [Rospotrebnadzor guidance on subscriptions](https://86.rospotrebnadzor.ru/news/kak-upravlyat-onlajn-podpiskami.html)
- The connected cash register issues and transmits the fiscal document. Cabinet HTML displays the received details. [Article 4.7 of Federal Law 54-FZ](https://www.consultant.ru/document/cons_doc_LAW_42359/7a607e9ee7058b0c3bcb22e564e88190964aee72/)
- Publish the privacy policy, obtain separate consent for optional statistics and verify initial data collection locality. [Article 9 of Federal Law 152-FZ](https://www.consultant.ru/document/Cons_doc_LAW_61801/6c94959bc017ac80140621762d2ac59f6006b08c/) [Article 18](https://www.consultant.ru/document/cons_doc_LAW_61801/cbf4e15b7c330f9372e876cdf2bc928bad7950ef/) [Article 18.1](https://www.consultant.ru/document/cons_doc_LAW_61801/eeeebe22bf738fd65bb66b95cc278911ae2525ee/)

## Variables by service

Use [.env.example](../../.env.example) for development defaults. Check the [base Compose file](../../compose.yaml) and any active overrides. Each application sees only the variables passed to its process. Use the [frontend template](../../apps/frontend/.env.example) for Vite. Keep populated `.env` files out of Git.

The suffixes `_SECONDS`, `_DAYS` and `_BYTES` specify seconds, days and bytes. For scheduled jobs, `_ENABLED` switches the job on, `_INTERVAL_SECONDS` sets the interval and `_BATCH_LIMIT` bounds the work in a single run.

### Services and database connections

| Settings | Purpose |
| --- | --- |
| `BACKEND_APP_ENV`, `BACKEND_APP_DEBUG`, `BACKEND_XDEBUG_MODE`, `CONTROL_APP_ENV` | Compose maps the first three to Core’s `APP_ENV`, `APP_DEBUG` and `XDEBUG_MODE`, and the last to Commercial’s `APP_ENV`. The production override enforces `prod` and disables debugging. |
| `TZ`, `APP_DEFAULT_TIMEZONE` | The time zone of Core’s PostgreSQL container and Core’s default application time zone. Both default to UTC. |
| `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD`, `POSTGRES_PORT` | Core database, owner, owner password and local host port. |
| `CONTROL_POSTGRES_DB`, `CONTROL_POSTGRES_USER`, `CONTROL_POSTGRES_PASSWORD`, `CONTROL_POSTGRES_PORT` | The corresponding settings for Commercial’s separate PostgreSQL service. |
| `CORE_RUNTIME_ROLE`, `CORE_RUNTIME_PASSWORD`, `CORE_MAINTENANCE_ROLE`, `CORE_MAINTENANCE_PASSWORD` | Core application and scheduler roles with distinct passwords. See [database roles](DATABASE_ROLES.en.md). |
| `CONTROL_RUNTIME_ROLE`, `CONTROL_RUNTIME_PASSWORD`, `CONTROL_MAINTENANCE_ROLE`, `CONTROL_MAINTENANCE_PASSWORD` | Commercial application role for the API and outbox, and a separate scheduler role. |
| `POSTGRES_TEST_DB`, `POSTGRES_TEST_PORT`, `REDIS_TEST_PORT`, `BACKEND_TEST_PORT` | Test database name and PostgreSQL, Redis and Core ports in the `test` profile of [compose.ci.yaml](../../compose.ci.yaml). |
| `GEOIP_DATABASE_PATH`, `REDIS_RATE_LIMIT_PREFIX` | Local GeoIP database path inside the Core container and the Redis prefix for rate-limit keys. |

### Core sessions and rate limits

| Settings | Purpose |
| --- | --- |
| `ACCESS_TOKEN_TTL_SECONDS`, `SESSION_TTL_SECONDS`, `SESSION_TOUCH_INTERVAL_SECONDS`, `AUTH_RECENT_AUTH_SECONDS` | Access token and session lifetimes, session activity update interval and how long recent authentication remains valid. |
| `AUTH_ACTIVATION_TTL_SECONDS`, `AUTH_ACTIVATION_RESEND_LIMIT`, `AUTH_ACTIVATION_RESEND_WINDOW_SECONDS` | Activation link lifetime, resend limit and counting window. |
| `AUTH_PASSWORD_RESET_TTL_SECONDS`, `AUTH_PASSWORD_RESET_LIMIT`, `AUTH_PASSWORD_RESET_WINDOW_SECONDS` | Password reset lifetime, request limit and counting window. |
| `AUTH_LOGIN_IP_LIMIT`, `AUTH_LOGIN_IDENTIFIER_LIMIT`, `AUTH_LOGIN_COMBINED_LIMIT`, `AUTH_LOGIN_WINDOW_SECONDS` | Login attempts per IP, per identifier and per IP and identifier pair in the same time window. |
| `AUTH_GOOGLE_CLIENT_ID`, `AUTH_GOOGLE_CLIENT_SECRET`, `AUTH_GOOGLE_REDIRECT_URI` | Google client ID, client secret and OIDC redirect URI. |
| `AUTH_TELEGRAM_CLIENT_ID`, `AUTH_TELEGRAM_CLIENT_SECRET`, `AUTH_TELEGRAM_REDIRECT_URI` | Telegram client ID, client secret and OIDC redirect URI. |
| `AUTH_SECURITY_WINDOW_SECONDS`, `AUTH_EXTERNAL_START_IP_LIMIT`, `AUTH_EXTERNAL_CALLBACK_LIMIT`, `AUTH_PROVIDER_LINK_LIMIT` | Shared security rate-limit window. Limits for starting external sign-in from an IP, processing callbacks and linking a provider. |
| `AUTH_MFA_CHALLENGE_TTL_SECONDS`, `AUTH_MFA_VERIFY_CHALLENGE_LIMIT`, `AUTH_MFA_VERIFY_IP_LIMIT` | Second-factor challenge lifetime and verification limits per challenge and IP. |
| `AUTH_TOTP_ISSUER`, `AUTH_TOTP_SETUP_TTL_SECONDS`, `AUTH_TOTP_SETUP_CONFIRM_LIMIT`, `AUTH_RECOVERY_CODE_LIMIT` | Issuer shown in the authenticator, TOTP enrollment lifetime, confirmation and recovery code limits. |
| `AUTH_MFA_RECOVERY_TTL_SECONDS`, `AUTH_MFA_RECOVERY_IDENTIFIER_LIMIT`, `AUTH_MFA_RECOVERY_IP_LIMIT`, `AUTH_MFA_RECOVERY_CONFIRM_LIMIT` | MFA recovery lifetime, request limits per identifier and IP, and the confirmation limit. |
| `AUTH_MFA_RECOVERY_EXTERNAL_START_IP_LIMIT`, `AUTH_MFA_RECOVERY_EXTERNAL_TRANSACTION_LIMIT`, `AUTH_MFA_RECOVERY_EXTERNAL_CALLBACK_LIMIT` | External recovery starts per IP, attempts per transaction and callback processing. |
| `AUTH_WEBAUTHN_CHALLENGE_TTL_SECONDS`, `AUTH_PASSKEY_AUTH_START_LIMIT`, `AUTH_PASSKEY_AUTH_COMPLETE_LIMIT`, `AUTH_PASSKEY_REGISTER_COMPLETE_LIMIT` | WebAuthn challenge lifetime and limits on starting and completing sign-in and completing passkey registration. |

### Commercial and email

| Settings | Purpose |
| --- | --- |
| `CONTROL_ACCESS_TOKEN_TTL_SECONDS`, `CONTROL_SESSION_TTL_SECONDS`, `CONTROL_RECENT_AUTH_TTL_SECONDS` | Commercial access token, session and recent authentication lifetimes. |
| `CONTROL_VERIFICATION_TTL_SECONDS`, `CONTROL_PASSWORD_RESET_TTL_SECONDS`, `CONTROL_TOTP_SETUP_TTL_SECONDS` | Commercial email verification, password reset and TOTP enrollment lifetimes. |
| `CONTROL_VERIFICATION_URL`, `CONTROL_INVITATION_URL`, `CONTROL_PASSWORD_RESET_URL` | Public page URLs used by Commercial to build verification, invitation and password reset links. |
| `CONTROL_MAILER_DSN`, `CONTROL_MAIL_FROM`, `CONTROL_MESSAGE_ID_DOMAIN` | Commercial mail transport, sender address and domain for the `Message-ID` header. |
| `SMTP_USERNAME`, `SMTP_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAILPIT_SMTP_PORT` | Core SMTP credentials and sender details. The last option exposes Mailpit’s local SMTP port on the host. |
| `PLATFORM_BASE_DOMAIN`, `CONTROL_ENTITLEMENT_SECRET_FILES` | Deployment base domain and a JSON object mapping entitlement signing key references to file paths. |

### S3 and media processing

| Settings | Purpose |
| --- | --- |
| `S3_ENDPOINT_INTERNAL`, `S3_PUBLIC_ENDPOINT`, `S3_REGION`, `S3_PATH_STYLE` | Internal and public S3 endpoints, signing region and path-style bucket addressing. Signed URLs use the public endpoint. |
| `S3_BUCKET_STORAGE`, `S3_BUCKET_EDUCATION` | Storage and Education buckets. Check service access to each bucket. |
| `S3_PRESIGN_TTL_SECONDS`, `S3_MULTIPART_PART_SIZE`, `S3_TRANSFER_CONCURRENCY` | Signed URL lifetime of 15–900 seconds, multipart part size in bytes and 1–16 concurrent transfers. See [S3 settings](../../apps/backend/src/Storage/Infrastructure/S3Config.php). |
| `MEDIA_WORKER_POLL_SECONDS`, `MEDIA_WORKER_BATCH_LIMIT`, `MEDIA_WORKER_HEALTH_TIMEOUT_SECONDS` | Queue polling delay, batch size and maximum worker heartbeat age. |
| `MEDIA_JOB_LEASE_SECONDS`, `MEDIA_JOB_MAX_ATTEMPTS`, `MEDIA_PROBE_TIMEOUT_SECONDS`, `MEDIA_FFMPEG_TIMEOUT_SECONDS` | Job lease, attempt limit and separate timeouts for probing and transcoding. |
| `MEDIA_MAX_INPUT_BYTES`, `MEDIA_MAX_OUTPUT_BYTES`, `MEDIA_MAX_DURATION_SECONDS`, `MEDIA_MAX_PIXELS` | Limits on input and output file size, duration and pixel count. The [process](../../apps/backend/src/Media/Infrastructure/MediaRuntimeConfig.php) reads `MEDIA_MAX_PIXELS` directly. Base Compose leaves the 100,000,000 pixel default in effect. |
| `MEDIA_MAX_WAVEFORM_SECONDS`, `MEDIA_WAVEFORM_PEAKS` | Maximum duration for waveform extraction and number of peaks. |
| `MEDIA_THUMBNAIL_MAX_DIMENSION`, `MEDIA_PREVIEW_MAX_DIMENSION`, `MEDIA_PLAYBACK_MAX_WIDTH`, `MEDIA_PLAYBACK_MAX_HEIGHT` | Pixel limits for the longest side of thumbnails and previews, then playback video width and height. |

### Personal data

| Settings | Purpose |
| --- | --- |
| `PRIVACY_PRIMARY_DB_COUNTRY`, `PRIVACY_OBJECT_STORAGE_COUNTRY`, `PRIVACY_BACKUP_COUNTRY`, `PRIVACY_LOG_STORAGE_COUNTRY`, `PRIVACY_CACHE_COUNTRY` | Countries hosting the Core database, objects, backups, logs and cache. These fields record deployment details. Moving data requires a separate operation. |
| `PRIVACY_RESIDENCY_VERIFICATION_REFERENCE`, `PRIVACY_RESIDENCY_VERIFIED_AT` | Reference to data location evidence and verification time. |
| `PRIVACY_THREAT_MODEL_REFERENCE`, `PRIVACY_HARM_ASSESSMENT_REFERENCE`, `PRIVACY_ISPDN_PROTECTION_LEVEL` | References to the threat model and harm assessment, and the protection level of the personal data information system. |
| `PRIVACY_RESPONSIBLE_PERSON_REFERENCE`, `PRIVACY_SECURITY_APPROVAL_REFERENCE` | References to the appointment of the responsible person and approval of safeguards. |
| `PRIVACY_OUTBOX_RETENTION_DAYS`, `PRIVACY_INBOX_RETENTION_DAYS`, `PRIVACY_SESSION_RETENTION_DAYS` | Core outbox, inbox and session retention in days. An empty value does not authorize deletion. |
| `PRIVACY_DSAR_RETENTION_DAYS`, `PRIVACY_BLOCK_RETENTION_DAYS`, `PRIVACY_HOLD_RETENTION_DAYS`, `PRIVACY_DECISION_RETENTION_DAYS` | Retention periods for data subject requests, processing blocks, holds and decisions. See [retention and erasure](../architecture/RETENTION_ERASURE.en.md). |
| `CONTROL_PRIVACY_OPERATOR_NOTIFICATION` | Evidence of a submitted notification or a verified exemption. See the [JSON fields](../../deployment/privacy/README.en.md). |
| `CONTROL_PRIVACY_RESIDENCY`, `CONTROL_PRIVACY_SECURITY_REFERENCES` | JSON objects with data location details and security evidence references for Commercial readiness checks. |
| `CONTROL_PRIVACY_ERASURE_POLICY_APPROVED`, `CONTROL_PRIVACY_IDENTITY_RETENTION_DAYS`, `CONTROL_PRIVACY_BILLING_CONTACT_RETENTION_DAYS` | Policy approval and independent retention periods for identity and editable billing contact data. Negative periods block erasure. See [Commercial privacy](../privacy/CONTROL_PLANE_PRIVACY.en.md). |

### Workers and scheduling

| Settings | Purpose |
| --- | --- |
| `CORE_SCHEDULER_ENABLED`, `CORE_SCHEDULER_HEALTH_TIMEOUT_SECONDS`, `CONTROL_SCHEDULER_ENABLED`, `CONTROL_SCHEDULER_HEALTH_TIMEOUT_SECONDS` | Job switches and maximum scheduler heartbeat ages. See the [job schedule](../architecture/BACKGROUND_JOBS.en.md) for intervals and responsibilities. |
| `CORE_EMAIL_WORKER_ENABLED`, `CORE_EMAIL_WORKER_HEALTH_TIMEOUT_SECONDS`, `CONTROL_OUTBOX_WORKER_ENABLED`, `CONTROL_OUTBOX_WORKER_HEALTH_TIMEOUT_SECONDS` | Enable heartbeat checks for Core email and Commercial outbox workers and set the maximum heartbeat age. Compose starts and stops the containers. |
| `CORE_AUTH_CLEANUP_ENABLED`, `CORE_AUTH_CLEANUP_INTERVAL_SECONDS`, `CORE_AUTH_CLEANUP_BATCH_LIMIT` | Scheduler switch, interval and upper limit for **each** batch. See [authentication data cleanup](../architecture/CORE_BACKEND.en.md#authentication-data-cleanup). |
| `AUTH_CHALLENGE_RETENTION_DAYS`, `AUTH_RECOVERY_CODE_RETENTION_DAYS`, `AUTH_CLEANUP_BATCH_SIZE` | Challenge and recovery code retention in days and the batch size used by the command and scheduler. |
| `CORE_PRIVACY_RETENTION_ENABLED`, `CORE_PRIVACY_RETENTION_INTERVAL_SECONDS`, `CORE_PRIVACY_RETENTION_BATCH_LIMIT` | Core retention scans, interval and batch limit. |
| `CORE_PRIVACY_ERASURE_ENABLED`, `CORE_PRIVACY_ERASURE_INTERVAL_SECONDS`, `CORE_PRIVACY_ERASURE_BATCH_LIMIT`, `CORE_PRIVACY_ERASURE_ITEM_LIMIT` | Erasure processing, interval, case limit and item limit. Execution requires a designated actor. |
| `CORE_PRIVACY_CLEANUP_ENABLED`, `CORE_PRIVACY_CLEANUP_INTERVAL_SECONDS`, `CORE_PRIVACY_CLEANUP_BATCH_LIMIT` | Core policy cleanup, interval and batch limit. |
| `CORE_ENTITLEMENT_SYNC_ENABLED`, `CORE_ENTITLEMENT_SYNC_INTERVAL_SECONDS` | Managed deployment entitlement refresh and sync interval. |
| `MEDIA_CLEANUP_ENABLED`, `MEDIA_CLEANUP_INTERVAL_SECONDS`, `MEDIA_CLEANUP_BATCH_LIMIT` | Media cleanup, interval and batch size. |
| `CONTROL_PRIVACY_CLEANUP_ENABLED`, `CONTROL_PRIVACY_CLEANUP_INTERVAL_SECONDS`, `CONTROL_PRIVACY_CLEANUP_BATCH_LIMIT` | Commercial policy cleanup, interval and batch limit. |

### Commercial subscriptions and payments

| Settings | Purpose |
| --- | --- |
| `CONTROL_SUBSCRIPTION_BATCH_LIMIT`, `CONTROL_RECONCILIATION_BATCH_LIMIT` | Separate batch limits for subscription processing and for payment, refund and receipt reconciliation. |
| `CONTROL_RENEWALS_ENABLED`, `CONTROL_RENEWALS_INTERVAL_SECONDS`, `CONTROL_RENEWAL_LEAD_DAYS` | Renewal preparation, run interval and lead time in days before the end of the period. |
| `CONTROL_RENEWAL_COLLECTION_ENABLED`, `CONTROL_RENEWAL_COLLECTION_INTERVAL_SECONDS` | Collection of prepared renewals and run interval. |
| `CONTROL_SUBSCRIPTIONS_ENABLED`, `CONTROL_SUBSCRIPTIONS_INTERVAL_SECONDS`, `CONTROL_EXPIRATION_ENABLED`, `CONTROL_EXPIRATION_INTERVAL_SECONDS` | Advancing subscriptions to paid periods and expiring overdue subscriptions run independently. |
| `CONTROL_DUNNING_ENABLED`, `CONTROL_DUNNING_INTERVAL_SECONDS`, `CONTROL_DUNNING_GRACE_SECONDS` | Dunning, run interval and grace period duration from the end of the paid period. |
| `CONTROL_DUNNING_MAX_ATTEMPTS`, `CONTROL_DUNNING_RETRY_DELAYS_SECONDS`, `CONTROL_DUNNING_UNCERTAIN_RETRY_SECONDS` | Set 1–20 attempts. The comma-separated list must contain one fewer delay than attempts. Delays in seconds must be positive, strictly increasing and within the grace period. The last setting controls the wait after an uncertain outcome. See the [retry policy](../../apps/control-plane/src/Billing/Application/RenewalDunningPolicy.php). |
| `CONTROL_PAYMENT_RECONCILIATION_ENABLED`, `CONTROL_PAYMENT_RECONCILIATION_INTERVAL_SECONDS` | Payment reconciliation and run interval. |
| `CONTROL_REFUND_RECONCILIATION_ENABLED`, `CONTROL_REFUND_RECONCILIATION_INTERVAL_SECONDS` | Refund reconciliation and run interval. |
| `CONTROL_RECEIPT_RECONCILIATION_ENABLED`, `CONTROL_RECEIPT_RECONCILIATION_INTERVAL_SECONDS` | Receipt reconciliation and run interval. |

### Backups and dedicated deployments

| Settings | Purpose |
| --- | --- |
| `BACKUP_ENABLED`, `BACKUP_INTERVAL_SECONDS`, `BACKUP_RETENTION_DAYS`, `BACKUP_MIN_SUCCESSFUL_SETS`, `BACKUP_HEALTH_TIMEOUT_SECONDS` | Use the `backup` profile in [compose.ci.yaml](../../compose.ci.yaml) for the platform backup schedule, retention period, minimum number of successful sets and maximum age of the last successful backup. |
| `DEPLOYMENT_BACKUP_ENABLED`, `DEPLOYMENT_BACKUP_INTERVAL_SECONDS`, `DEPLOYMENT_BACKUP_BATCH_SIZE`, `DEPLOYMENT_BACKUP_HEALTH_TIMEOUT_SECONDS` | The same profile separately enables backups of dedicated deployments. Options control the interval, batch size and health threshold. |
| `DEPLOYMENT_BACKUP_RETENTION_DAYS`, `DEPLOYMENT_BACKUP_MIN_SUCCESSFUL_SETS`, `DECOMMISSIONED_DEPLOYMENT_BACKUP_RETENTION_DAYS` | Active deployments use a retention period and minimum set count. The period for decommissioned deployments starts at `archived_at`. Leaving the last setting empty disables automatic purging of those archives. |
| `PROVISIONER_ENABLED`, `PROVISIONER_PROVIDER`, `PROVISIONER_BATCH_SIZE`, `PROVISIONER_POLL_INTERVAL_SECONDS` | Use the `provisioner` profile in [compose.ci.yaml](../../compose.ci.yaml) for the [provisioning worker](PROVISIONING.en.md). Specify the provider, batch size and polling interval. |
| `PROVISIONER_MAX_ATTEMPTS`, `PROVISIONER_RETRY_BASE_SECONDS`, `PROVISIONER_HEALTH_TIMEOUT_SECONDS` | Attempt limit, base retry delay and maximum worker heartbeat age. |
| `PROVISIONER_CONTROL_NETWORK`, `PROVISIONER_BACKUP_NETWORK`, `PROVISIONER_CONTROL_PLANE_URL` | Control Plane and backup networks and the Control Plane URL reachable from the deployment. |
| `PROVISIONER_MIGRATOR_IMAGE`, `PROVISIONER_RUNTIME_REDIS_IMAGE` | Migrator and Redis images for a dedicated deployment. |
| `UPDATE_BACKUP_CHECK_INTERVAL_SECONDS`, `DECOMMISSION_BACKUP_CHECK_INTERVAL_SECONDS` | Intervals between checks for a verified backup before update and decommissioning. |

## Change

```powershell
./scripts/init-env.ps1
docker compose --profile control config --quiet
```

The generator does not change existing passwords or MFA keys. Changing the MFA key without re-encrypting the saved data will deprive users of the ability to verify their saved factors.

For synchronized password change in PostgreSQL:

```powershell
./scripts/change-platform-db-password.ps1
./scripts/change-control-db-password.ps1
```

Scripts update the role, verify TCP authentication, write `.env` and recreate dependent persistent services. Secret values are not output. On error before writing `.env` the previous role password is restored.

CI generates its own values for each task, masks them in logs, and does not use local `.env`. Fixed fake keys in isolated data of module tests are not settings of the working application.

## Local port checks

After recreating containers, compare `docker compose --profile control ps` with responses from the host. Open `/health/ready` on the published Core and Commercial ports at `127.0.0.1`. Both should return HTTP 200. Then check `/health/ready`, `/health/storage` and `/api/control/catalog/plans` through Vite. Test WebSocket at `/ws` with upgrade headers. A client without a session should be denied access.

If the container reports `healthy` and `curl.exe --noproxy "*" -i` against its host address reports `Empty reply from server`, check the published port and its listener. If the binding fails, set the corresponding key in the root `.env` to an available local port and recreate just the affected service. For Core, run `docker compose --profile control up -d --no-deps --force-recreate --wait backend`. Use `control-plane` for Commercial and `backend-realtime` for direct Realtime connections. Restart Vite after changing the proxy address. Explicit `VITE_CORE_PROXY_TARGET` and `VITE_COMMERCIAL_PROXY_TARGET` take precedence. Repeat the checks from the host.

## Manual commands

Pass these parameters to the relevant process only. The deployment `.env` does not need extra copies.

| Parameter | Use and example |
| --- | --- |
| `CORE_ROTATED_PASSWORD` | One-time secret for `php yii core:rotate-password`. For interactive rotation leave it unset and use the hidden prompt. |
| `POSTGRES_PASSWORD_FILE` | Provisioning mounts a password file such as `/run/provisioning-secrets/db_password`. The migrator checks `DB_PASSWORD_FILE` first. |
| `CONTROL_DATABASE_URL` | Compose builds a role-specific DSN, e.g. `postgresql://<role>:<password>@control-postgres:5432/<database>?serverVersion=18&charset=utf8`. |
| `PROVISIONER_SECRET_HOST_DIR` | `infra/provisioner/start.sh` derives the Docker host path from the mount source. CI uses `/tmp/provisioning-secrets`. |

| Script | When to Use |
| --- | --- |
| `scripts/first-start.ps1` | Setup, migrations, service and Vite startup, and a check of the sign-in routes through the proxy |
| `scripts/start-frontend.ps1` | Run Vite in the background at `127.0.0.1:5173`. The `-InstallDependencies` parameter sets dependencies if they are missing |
| `scripts/init-env.ps1` | Prepare the local `.env` from the template and generate missing secrets |
| `scripts/db-status.ps1` | Read the service status and compare both live diagrams, migration history, and DBML. |
| `scripts/database/migrate.py` | Apply migrations for the arguments `core`, `commercial` or `all` in one-time containers |
| `scripts/database/provision-runtime-roles.py` | After migrations, provision [PostgreSQL roles](DATABASE_ROLES.en.md) for `core`, `commercial` or `all`. Omitting the argument selects both databases |
| `python -m unittest scripts.operations.test_compose_runtime` | Check Media and passkey settings and the shared license directory for development, production and test builds. The checks run `docker compose config` with synthetic values without starting containers or reading the local `.env` |
| `scripts/change-platform-db-password.ps1` | Agree to change the password and update the dependent services. |
| `scripts/change-control-db-password.ps1` | Agreed to change the password for Commercial and update the dependent services. |
| `scripts/restore-db.ps1` | Clearly restore the specified database from a specific dump in a special format of PostgreSQL. |
| `scripts/create-project-zip.ps1` | Archive changes or, for a clean working tree, source files excluding fonts, SVGs, images and other large assets. Use `-Full -IncludeAssets` for a complete archive of Git-visible files |

`common.ps1` and `rotate-db-password.ps1` — common implementations of these commands, they are not run independently. `scripts/ci` contains only checks and infrastructure that actually trigger CI checks. The ZIP regression has been moved there and is verified by a separate Windows task.

Export of schemas and generators in `scripts/documentation` support DBML, reference, coverage, links, and SVG. Their commands are provided in [description of the database](../database/README.en.md) and [documentation tools](../../scripts/documentation/README.en.md). They do not run additional containers.
