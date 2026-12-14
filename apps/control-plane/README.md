# Сервер Commercial Control Plane

Русский · [English](README.en.md)

Отдельный сервис PHP/Symfony обслуживает `/api/control/*`, каталог тарифов, учётные записи покупателей, оплату, подписки и жизненный цикл установок. Он владеет собственной базой PostgreSQL и не читает таблицы Core напрямую.

## Что здесь находится

| Путь | Назначение |
| --- | --- |
| `src/Catalog`, `src/Billing`, `src/Subscription`, `src/Payment` | Тарифы, выставление счетов, подписки и платежи |
| `src/Identity`, `src/Account` | Учётные записи и отдельная аутентификация |
| `src/Deployment`, `src/Entitlement`, `src/Provisioning` | Установки, подписанные права и инфраструктурные задания |
| `config/`, `public/`, `bin/console` | Конфигурация и точки входа HTTP и CLI |
| `migrations/`, `tests/` | Миграции Doctrine и проверки |

[Корневой README](../../README.md#запуск) поднимает Commercial через профиль Compose `control`. Compose и Vite используют `CONTROL_PORT` из корневого `.env`. По умолчанию проверка HTTP доступна по [адресу `127.0.0.1:8090/health`](http://127.0.0.1:8090/health). Кабинет покупателей находится на `/cabinet`. Для входа через `/operator` нужны отдельная сессия Commercial и права оператора.

В локальном профиле `control-plane`, `control-scheduler` и `control-outbox-worker` используют один образ разработки. Compose Watch синхронизирует PHP из рабочей папки в файловые системы контейнеров. При изменении кода фонового процесса перезапустите соответствующий контейнер. После изменения зависимостей Composer или Dockerfile выполните эти команды.

```powershell
docker compose --profile control build control-plane
docker compose --profile control up -d --no-deps control-plane control-scheduler control-outbox-worker
```

В staging и production HTTP-сервис, планировщик и почтовый воркер запускаются из образа `app` по [промышленной конфигурации Compose](../../compose.prod.yaml).

`composer analyse` запускает PHPStan. `composer test` запускайте только с изолированной тестовой конфигурацией. Для изменения существующей базы соблюдайте [порядок обновления](../../docs/operations/SAFE_DATABASE_UPGRADE.md).

[Архитектура](../../docs/architecture/COMMERCIAL_CONTROL_PLANE.md) · [Безопасность](../../docs/architecture/COMMERCIAL_SECURITY.md) · [Конфигурация](../../docs/operations/ENVIRONMENT.md)
