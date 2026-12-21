# Configuration and secrets

[Русский](ENVIRONMENT.md) · English

The root `.env` stores local configuration and is excluded from Git and the project archive. For `scripts/init-env.ps1`, use one `NAME=value` entry per line with no spaces around the equals sign. The script generates missing secrets and restricts file access to the current Windows user and SYSTEM.

On subsequent runs the script rebuilds the file from `.env.example`. It keeps populated values, but derives `DB_USER` and `DB_PASSWORD` from `CORE_RUNTIME_ROLE` and `CORE_RUNTIME_PASSWORD`, sets `BACKUP_ENABLED=false` and skips additional variables beginning with `CONTROL_TEST_` or `POSTGRES_TEST_`. Blank fields take the template defaults. For standalone Core, set `WORKSPACE_IDENTITY_ORIGIN` to an empty value after preparing the file.

For staging and production, use template [.env.prod.example](../../.env.prod.example) with override [compose.prod.yaml](../../compose.prod.yaml) (immutable `prod`/`app` images, `APP_DEBUG=0`, disabled Mailpit, removed host ports for DB/Redis, Redis with mandatory password and CPU/RAM/pids restrictions) and example reverse proxy [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) with HSTS, CSP and body limits. Do not transfer development keys, `TRUSTED_PROXIES=""` or `LOCAL_MAIL_ENABLED=true` into the production environment.

| Parameters | Purpose |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT`, `REALTIME_PORT` | Host ports for Core, Commercial and Realtime. Defaults are `8080`, `8090` and `8084`. Vite reads the first two from the root `.env`. It proxies `/ws` through Core to `backend-realtime:8084` inside Docker |
| `WORKSPACE_IDENTITY_ORIGIN` | Trusted Commercial server for the Core API and Realtime. Use an HTTPS origin without a path, for example `https://accounts.example.org`. Leave empty for standalone Core. Local Compose uses `http://control-plane:8000` and isolated tests use `http://control-plane-test:8000`. The browser must reach `/api/control` and `/api/auth` on the same origin |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Two independent databases; PASSWORD values are passwords for existing PostgreSQL roles |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | The obvious configuration of Core connection outside of Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | Redis runtime; in production, a password is required, and the service is not published online |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Independent secrets of Symfony and tokens Commercial |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Hashing of identifiers and fingerprints |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Individual keys XChaCha20-Poly1305, base64 encoded from 32 random bytes |
| OAuth, SMTP, YooKassa | The actual values are provided by the corresponding provider; the generator does not replace them. |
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
