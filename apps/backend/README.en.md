# Core backend

[Русский](README.md) · English

Core is the PHP/Yii backend for shared accounts, organizations, permissions, and workspace modules. It serves `/api/*` except `/api/control/*`. Optional Education uses Core accounts. Commercial runs separately.

## What is here

| Path | Purpose |
| --- | --- |
| `src/Core` | People, accounts, authentication, permissions, and email delivery |
| `src/PlatformRuntime` | Installation identity and integration with Commercial |
| `src/Education`, `src/DeviceManagement` | Optional education workspace and devices |
| `src/Workspace`, `src/Storage`, `src/Chat` and adjacent modules | Shared application features |
| `config/`, `public/`, `yii` | Configuration, HTTP and CLI entry points |
| `migrations/`, `tests/` | Module SQL migrations and tests |

Follow the [root README](../../README.en.md#getting-started) for first-time setup. To check a running Core instance from the repository root:

```powershell
docker compose exec backend php yii db:check
```

In development, Core reads PHP and its Composer dependencies from the container filesystem. Compose Watch synchronizes checkout edits and refreshes the Yii configuration. Restart the relevant worker container after changing its code. Run `composer test:unit`, `composer test:functional`, `composer test:api`, and `composer test:console` in an isolated test environment.

[Architecture](../../docs/architecture/CORE_BACKEND.en.md) · [Admin setup](../../docs/operations/ADMIN_CONSOLE.en.md) · [Education setup](../../docs/architecture/EDUCATION_BACKEND.en.md) · [Database schemas](../../docs/database/README.en.md)
