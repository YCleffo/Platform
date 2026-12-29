# Platform

[Русский](README.md) · English

Platform combines an organization workspace, education portals, and subscription management. Start with the [module map](docs/PROJECT_GUIDE.en.md), the [user guide](docs/USER_GUIDE.en.md), or the [documentation index](docs/README.en.md). See [third-party components and licenses](THIRD_PARTY_NOTICES.en.md).

## Getting started

On Windows, the local setup requires Docker with Compose Watch, PowerShell, Python 3.12+, and Node.js 24 with npm. Drive uploads and downloads require S3. For local SeaweedFS, follow the [storage setup](docs/operations/STORAGE_02.en.md#local-setup), which includes starting the platform. For a standard start, run this command from the repository root.

```powershell
./scripts/first-start.ps1
```

The script fills in missing `.env` settings, builds the server images, starts infrastructure, initializes S3 when SeaweedFS is configured, applies the Core and Commercial migrations, and provisions PostgreSQL roles. It then checks the services and starts PHP synchronization through Compose Watch and the Vite server. Existing passwords and data are not reset. To sign in to a new installation, create the first administrator using the [Core instructions](docs/operations/ADMIN_CONSOLE.en.md#local-sign-in). For personal access, open `/login`, register and verify your email. Platform creates your personal workspace on first sign-in. Finally it checks that both sign-in APIs can be reached through `127.0.0.1:5173` and reject anonymous requests.

| Default address | What it opens |
| --- | --- |
| [127.0.0.1:5173](http://127.0.0.1:5173) | The site, portals, and administration |
| [127.0.0.1:8080/health/live](http://127.0.0.1:8080/health/live) | Core development server liveness |
| [127.0.0.1:8090/health](http://127.0.0.1:8090/health) | Commercial Control Plane health |
| [127.0.0.1:8025](http://127.0.0.1:8025) | Mailpit, the local mail catcher |

With the images and database schema ready, use these commands to resume local development.

```powershell
docker compose --profile control up -d --wait --no-build --pull never
docker compose --profile control ps
./scripts/start-php-watch.ps1
./scripts/start-frontend.ps1 -InstallDependencies
. ./scripts/common.ps1
Assert-PlatformWorkspaceEndpoints
```

Compose Watch copies edits from the checkout into the containers' filesystems. Its `platform-php-watch.out.log` and `platform-php-watch.err.log` files are in the system temp directory. When Composer dependencies, a Dockerfile, or the database schema changes, rebuild the affected images and follow the [safe upgrade procedure](docs/operations/SAFE_DATABASE_UPGRADE.en.md). Changes to routes, the Symfony cache or Compose networking can require recreating application containers. Check routing through the proxy using the [upgrade procedure](docs/operations/SAFE_DATABASE_UPGRADE.en.md#checks).

If Vite does not start, check whether port 5173 is free and read `platform-vite-5173.out.log` and `platform-vite-5173.err.log` in the system temp directory. For server errors, use `docker compose --profile control logs --tail 100 backend control-plane`. See the [configuration reference](docs/operations/ENVIRONMENT.en.md) for ports and optional services.

## Repository layout

| Directory | Purpose |
| --- | --- |
| [`apps/frontend`](apps/frontend/README.en.md) | Shared Vue 3, TypeScript, and Vite frontend |
| [`apps/backend`](apps/backend/README.en.md) | Yii Core, Education, chat, files, media, notifications, activities, and background processes |
| [`apps/control-plane`](apps/control-plane/README.en.md) | Symfony Commercial, catalog, subscriptions, payments, and installation lifecycle |
| [`apps/agent`](apps/agent/README.en.md) | Windows Agent, service, and user interface for devices |
| `contracts/openapi`, `contracts/events` | HTTP contracts and event schemas |
| `deployment`, `infra` | Installation configuration, containers, infrastructure, and observability |
| `scripts`, `scripts/ci` | Startup, migrations, recovery, and isolated checks |
| [`docs`](docs/README.en.md) | Guides, architecture, operations, and PostgreSQL schemas |
| `compose.yaml`, `compose.ci.yaml` | Runtime services and a separate CI overlay |

Core and Commercial have separate databases and service credentials. Education uses Core accounts and is disabled by default. Storage and Media keep originals and derivatives in object storage. PostgreSQL stores the profile avatar thumbnail in `core.persons.avatar_jpeg`. Runtime secrets, caches, and dumps do not belong in Git.

## Frontend

In development, Vite proxies `/api/control/*` to Commercial and the remaining `/api/*` routes and `/ws` to Core. Vite and Compose read both ports from the root `.env`. The defaults are `8090` for `CONTROL_PORT` and `8080` for `BACKEND_PORT`. For a different server, use the [proxy overrides](apps/frontend/.env.example). Education requires organization membership and the relevant permissions. [Set up Education](docs/architecture/EDUCATION_BACKEND.en.md)

One Platform sign-in opens the account page, Drive, chats, notifications and settings. The profile and menu persist across sections. Permissions determine access to administration, Education and subscription management. Organization sign-in is available from the same page. Only the server can establish a verified link between identities. Inter, Roboto, Space Mono, and Solar SVG icons are bundled locally. See the [frontend guide](docs/frontend/README.en.md) and [third-party notices](THIRD_PARTY_NOTICES.en.md).

For local passkey sign-in, open `http://localhost:5173` unless you configured a different WebAuthn origin. Browsers treat `localhost` and `127.0.0.1` as different origins.

## Configuration and upgrades

`./scripts/init-env.ps1` fills in missing settings without resetting existing secrets. Operators supply credentials for external providers. To rotate the password of an existing PostgreSQL role, update both the role and the configuration. Editing `.env` alone does not change the database password. Follow the [safe upgrade procedure](docs/operations/SAFE_DATABASE_UPGRADE.en.md) for an existing database, and the [release](docs/operations/RELEASE.en.md) and [recovery](docs/operations/BACKUP_RESTORE.en.md) guides for production.

## Checks

Run the Python checks from the repository root after installing Ruff and mypy in your development environment:

```powershell
$pythonSources = git ls-files --cached --others --exclude-standard -- '*.py' |
    Sort-Object -Unique | Where-Object { Test-Path -LiteralPath $_ -PathType Leaf }
python -m ruff check $pythonSources
python -m ruff format --check $pythonSources
python -m mypy $pythonSources
python -m unittest discover -s scripts/database -p 'test_*.py'
python -m unittest discover -s scripts/storage -p 'test_*.py'
```

```powershell
cd apps/frontend
npm ci
npm run check:icons
npm run check:tokens
npm run check:styles
npm run check:i18n
npm run typecheck
npm run lint
npm test
node --test scripts/*.test.mjs
npm run build
```

From the repository root, follow the [documentation checks](scripts/documentation/README.en.md#checks) for links and generated references. GitHub Actions runs Core, Commercial, cross-service, and infrastructure checks through [Platform CI](.github/workflows/ci.yml). To trigger it manually, use **Actions → Platform CI → Run workflow**. The `[skip ci]` marker skips the automatic trigger, not a manual run. Run integration tests, load tests, and resets only in disposable environments. Never use a working database. [Release criteria](docs/operations/READINESS.en.md)
