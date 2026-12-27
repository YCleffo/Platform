# Configuration and secrets

[Русский](ENVIRONMENT.md) · English

The root `.env` stores local configuration and is excluded from Git and the project archive. For `scripts/init-env.ps1`, use one `NAME=value` entry per line with no spaces around the equals sign. The script generates missing secrets and restricts file access to the current Windows user and SYSTEM.

On subsequent runs the script rebuilds the file from `.env.example`. It keeps populated values, but derives `DB_USER` and `DB_PASSWORD` from `CORE_RUNTIME_ROLE` and `CORE_RUNTIME_PASSWORD`, sets `BACKUP_ENABLED=false` and skips additional variables beginning with `CONTROL_TEST_` or `POSTGRES_TEST_`. Blank fields take the template defaults. For standalone Core, set `WORKSPACE_IDENTITY_ORIGIN` to an empty value after preparing the file.

For staging and production, use template [.env.prod.example](../../.env.prod.example) with override [compose.prod.yaml](../../compose.prod.yaml) (immutable `prod`/`app` images, `APP_DEBUG=0`, disabled Mailpit, removed host ports for DB/Redis, Redis with mandatory password and CPU/RAM/pids restrictions) and example reverse proxy [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) with HSTS, CSP and body limits. Do not transfer development keys, `TRUSTED_PROXIES=""` or `LOCAL_MAIL_ENABLED=true` into the production environment.

| Parameters | Purpose |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT`, `REALTIME_PORT` | Host ports for Core, Commercial and Realtime. Defaults are `8080`, `8090` and `8084`. Vite reads the first two from the root `.env`. It proxies `/ws` through Core to `backend-realtime:8084` inside Docker |
| `WORKSPACE_IDENTITY_ORIGIN` | Trusted Commercial server for the Core API and Realtime. Use an HTTPS origin without a path, for example `https://accounts.example.org`. Leave empty for standalone Core. Local Compose uses `http://control-plane:8000` and isolated tests use `http://control-plane-test:8000`. The browser must reach `/api/control` and `/api/auth` on the same origin |
| `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE`, `CONTROL_PLANE_URL`, `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF` | Managed installation settings. Leave all of them empty for standalone Core. An installation is managed when its database record exists, when the identifier or deployment mode is set, or when the Control Plane address and the credential reference are set together. A reference without an address enables nothing. Use `env:CONTROL_PLANE_DEPLOYMENT_CREDENTIAL` for a managed installation |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Two independent databases; PASSWORD values are passwords for existing PostgreSQL roles |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | The obvious configuration of Core connection outside of Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | Redis runtime; in production, a password is required, and the service is not published online |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Independent Symfony and Commercial token secrets. The first also protects integration credentials |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Hashing of identifiers and fingerprints |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Individual keys XChaCha20-Poly1305, base64 encoded from 32 random bytes |
| `MEDIA_PLAYBACK_KEY` | Required independent Media playback ticket key. Encode 32 random bytes as Base64 and use the same value on every Media node. Never reuse the TOTP key. |
| `MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS` | Defaults to `false`. Explicitly enable `true` during an upgrade only while previously issued tickets must still verify. |
| OAuth, SMTP, YooKassa | The provider issues the credentials. Enter a new shop key at `/operator/payments` |
| `CONTROL_PRIVACY_PROVIDER_DECISIONS` | Commercial transfer approvals for individual recipients |
| `CONTROL_YOOKASSA_WEBHOOK_IPS` | An optional CIDR range for YooKassa notification sources; an empty value leaves only a frequency limit. |
| `S3_*` | Internal endpoint, bucket, and keys of SeaweedFS; keys are provided only to the backend containers and do not reach the frontend or agents. |
| `MEDIA_*` | The API and worker share timeouts, file size and duration limits, and processing settings. The scheduler receives `MEDIA_CLEANUP_*`. The Core image includes FFmpeg and FFprobe |
| `MEDIA_WORKER_ENABLED`, `MEDIA_WORKER_REQUIRED` | Use `true` or `false`. Development enables the worker by default and makes it optional for Core readiness. With `MEDIA_WORKER_REQUIRED=true`, a disabled or unresponsive worker blocks `/health/ready`. The production override `compose.prod.yaml` enforces both flags |
| `WEB_PUSH_*` | `WEB_PUSH_ENABLED`, VAPID subject/public/private and an accurate allowlist of browser Push hosts; the private key is transmitted only as a secret backend |
| `WEB_PUSH_PREVIEW` | `generic` by default; `title` and `full` allow more text in system notifications and require informed privacy decision |
| `NOTIFICATIONS_EMAIL_LINK_BASE` | Absolute origin for applications in product emails and notifications; a blank value disables the email channel for general categories |
| `CORE_NOTIFICATIONS_CLEANUP_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_BATCH_LIMIT` | Interval and batch size for cleaning up closed technical deliveries and revoked signatures |

Compose transmits Core address `postgres:5432`, Commercial — `control-postgres:5432`. These are service names within different networks. The Core application requires its `DB_*` and does not capture `POSTGRES_*` when they are absent. An explicit `DB_PASSWORD_FILE` is used only in the dedicated installation preparation contract with a secured secret path.

When `APP_ENV=prod`, the backend checks mandatory secrets before processing requests: `AUTH_TOTP_ENCRYPTION_KEY`, `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY`, `REDIS_PASSWORD`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`, `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `AUTH_PUBLIC_BASE_URL` and `DB_PASSWORD` or `DB_PASSWORD_FILE`. `APP_DEBUG=1` and values with markers `CHANGE_ME`, `REPLACE_ME`, `TODO`, `EXAMPLE_ONLY` are rejected; the error message mentions only the variable. For a public S3 origin set `S3_PUBLIC_ORIGIN` in Caddy environment, and `MAX_UPLOAD_SIZE` align with the actual limit Storage/Media.

Local email is sent to Mailpit: SMTP `mailpit:1025`, email viewing — `http://localhost:8025`. `LOCAL_MAIL_ENABLED=true` and `LOCAL_MAIL_COUNTRY=RU` register this receiver only in Core `dev` configuration; another SMTP host, port, or TLS with this flag is rejected. Commercial uses local write `smtp` from `CONTROL_PRIVACY_PROVIDER_DECISIONS` to `.env.example`. SMTP passwords for Mailpit are not required. When switching to an external SMTP, disable the local flag and set the configuration of the real provider; the production Core configuration does not load the local profile.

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
| `python -m unittest scripts.operations.test_compose_runtime` | Check Media and passkey settings in development, production and test configurations. The checks run `docker compose config` with synthetic values without starting containers or reading the local `.env` |
| `scripts/change-platform-db-password.ps1` | Agree to change the password and update the dependent services. |
| `scripts/change-control-db-password.ps1` | Agreed to change the password for Commercial and update the dependent services. |
| `scripts/restore-db.ps1` | Clearly restore the specified database from a specific dump in a special format of PostgreSQL. |
| `scripts/create-project-zip.ps1` | Archive changes or, for a clean working tree, source files excluding fonts, SVGs, images and other large assets. Use `-Full -IncludeAssets` for a complete archive of Git-visible files |

`common.ps1` and `rotate-db-password.ps1` — common implementations of these commands, they are not run independently. `scripts/ci` contains only checks and infrastructure that actually trigger CI checks. The ZIP regression has been moved there and is verified by a separate Windows task.

Export of schemas and generators in `scripts/documentation` support DBML, reference, coverage, links, and SVG. Their commands are provided in [description of the database](../database/README.en.md) and [documentation tools](../../scripts/documentation/README.en.md). They do not run additional containers.
