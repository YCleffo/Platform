# Сервер Core

Русский · [English](README.en.md)

Core — сервер PHP/Yii для общих учётных записей, организаций, прав и рабочих модулей. Он обслуживает `/api/*`, кроме `/api/control/*`. Опциональный Education использует общие учётные записи Core. Commercial работает отдельно.

## Что здесь находится

| Путь | Назначение |
| --- | --- |
| `src/Core` | Люди, аккаунты, аутентификация, права и почтовая доставка |
| `src/PlatformRuntime` | Идентичность установки и её связь с Commercial |
| `src/Education`, `src/DeviceManagement` | Опциональный учебный кабинет и устройства |
| `src/Workspace`, `src/Storage`, `src/Chat` и соседние модули | Общие прикладные возможности |
| `config/`, `public/`, `yii` | Конфигурация, HTTP- и CLI-точки входа |
| `migrations/`, `tests/` | SQL-миграции модулей и проверки |

Начальную установку выполните по [корневому README](../../README.md#запуск). Из корня репозитория проверить работающий Core можно так:

```powershell
docker compose exec backend php yii db:check
```

В разработке Core читает PHP и зависимости Composer из файловой системы контейнера. Compose Watch синхронизирует правки из рабочей копии и обновляет конфигурацию Yii. При изменении кода фонового процесса перезапустите соответствующий контейнер. Команды `composer test:unit`, `composer test:functional`, `composer test:api` и `composer test:console` запускаются внутри подготовленного изолированного тестового окружения.

[Архитектура](../../docs/architecture/CORE_BACKEND.md) · [Запуск админки](../../docs/operations/ADMIN_CONSOLE.md) · [Подключение Education](../../docs/architecture/EDUCATION_BACKEND.md) · [Схемы БД](../../docs/database/README.md)
