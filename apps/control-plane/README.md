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

[Корневой README](../../README.md#запуск) поднимает Commercial через профиль Compose `control`. Проверка HTTP доступна на [локальном порту 8090](http://127.0.0.1:8090/health). Интерфейс покупателей открывается по `/cabinet`, отдельный вход оператора — по `/operator`. Сессия Core не даёт операторских прав.

`composer analyse` запускает PHPStan. `composer test` запускайте только с изолированной тестовой конфигурацией. Для изменения существующей базы соблюдайте [порядок обновления](../../docs/operations/SAFE_DATABASE_UPGRADE.md).

[Архитектура](../../docs/architecture/COMMERCIAL_CONTROL_PLANE.md) · [Безопасность](../../docs/architecture/COMMERCIAL_SECURITY.md) · [Конфигурация](../../docs/operations/ENVIRONMENT.md)
