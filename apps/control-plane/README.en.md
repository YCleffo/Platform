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

The [root README](../../README.en.md#getting-started) starts Commercial through the `control` Compose profile. Check HTTP health on [local port 8090](http://127.0.0.1:8090/health). The customer portal is at `/cabinet`, and operators sign in separately at `/operator`. A Core session does not grant operator access.

`composer analyse` runs PHPStan. Run `composer test` only with an isolated test configuration. Follow the [safe upgrade procedure](../../docs/operations/SAFE_DATABASE_UPGRADE.en.md) for an existing database.

[Architecture](../../docs/architecture/COMMERCIAL_CONTROL_PLANE.en.md) · [Security](../../docs/architecture/COMMERCIAL_SECURITY.en.md) · [Configuration](../../docs/operations/ENVIRONMENT.en.md)
