# Commercial Control Plane backend

[Русский](README.md) · English

This separate PHP/Symfony service owns `/api/control/*`, the plan catalog, customer accounts, payments, subscriptions, and the installation lifecycle. It has its own PostgreSQL database and never reads Core tables directly.

## What is here

| Path | Purpose |
| --- | --- |
| `src/Catalog`, `src/Billing`, `src/Subscription`, `src/Payment` | Plans, billing, subscriptions, and payments |
| `src/Identity`, `src/Account` | Accounts and separate authentication |
| `src/Deployment`, `src/Entitlement`, `src/Provisioning` | Installations, signed entitlements, and infrastructure jobs |
| `config/`, `public/`, `bin/console` | Configuration and HTTP and CLI entry points |
| `migrations/`, `tests/` | Doctrine migrations and tests |

The [root README](../../README.en.md#getting-started) starts Commercial through the `control` Compose profile. Compose and Vite use `CONTROL_PORT` from the root `.env`. The default health URL is [`127.0.0.1:8090/health`](http://127.0.0.1:8090/health). The customer portal is at `/cabinet`. Access to `/operator` requires a separate Commercial session and operator permissions.

Locally, `control-plane`, `control-scheduler`, and `control-outbox-worker` share one development image. Compose Watch synchronizes PHP edits from the checkout into the containers' filesystems. Restart the relevant worker container after changing its code. Run these commands after changing Composer dependencies or the Dockerfile.

```powershell
docker compose --profile control build control-plane
docker compose --profile control up -d --no-deps control-plane control-scheduler control-outbox-worker
```

On staging and production, the HTTP service, scheduler, and mail worker run from the `app` image with the [production Compose override](../../compose.prod.yaml).

`composer analyse` runs PHPStan. Run `composer test` only with an isolated test configuration. Follow the [safe upgrade procedure](../../docs/operations/SAFE_DATABASE_UPGRADE.en.md) for an existing database.

[Architecture](../../docs/architecture/COMMERCIAL_CONTROL_PLANE.en.md) · [Security](../../docs/architecture/COMMERCIAL_SECURITY.en.md) · [Configuration](../../docs/operations/ENVIRONMENT.en.md)
