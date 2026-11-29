# Архитектура баз данных

| Владелец | База | Схемы | Миграции |
| --- | --- | --- | --- |
| Yii Core | `platform` | `core`, `platform_runtime`, `storage`, `media`, `activity`, `realtime`, `notifications`, `chat`, `workspace` | `php yii runtime:migrations:apply` |
| Yii Education и DeviceManagement | `platform` | `education`, `device_management` | Тот же запуск с `EDUCATION_ENABLED=1` |
| Symfony Commercial | `platform_commercial` | `commercial` | `apps/control-plane/migrations` |

Core хранит Person, Account, организации, права, сессии, коммуникации и персональные данные. `platform_runtime` хранит идентичность установки и проверенные документы прав. Commercial хранит собственные учётные записи, коммерческие аккаунты, каталог, подписки, счета, платежи, возвраты и операции установки.

Базы не имеют общих транзакций, межбазовых внешних ключей или прямых запросов друг к другу. Совпадение почты и UUID не связывает учётные записи. Межсервисные операции используют аутентифицированные API, версионированные события и подписанные документы.

PostgreSQL определяет постоянное состояние. Redis хранит временные счётчики, блокировки и кэш. Потеря Redis не должна менять финансовую историю или подписанные права.

План Core начинается с `sql`. В режиме Education после него применяются Education 001–023a и DeviceManagement, чтобы общие схемы могли перенести сохранённую историю. Затем устанавливаются Storage и Media, Activity, Realtime, Notifications, Chat и Workspace. Миграции Education начиная с 024 выполняются после Activity и Workspace. Ссылки домашних заданий закреплены внешними ключами к Activity.

`public.platform_migrations` хранит историю Core, а журналы `module_migrations` сохраняют SHA-256 каждого файла модуля. Блокировка PostgreSQL сериализует запуск. Сбой откатывает весь текущий запуск вместе с записями журнала. Commercial применяет собственную последовательность Doctrine.

Закрытые файлы Education хранятся вне БД. При восстановлении нужно согласовать снимки метаданных и объектного хранилища. Опциональная схема `education` имеет собственный каталог, DBML и покрытие.
[Education](EDUCATION_BACKEND.md), [каталоги](../database/README.md),
[покрытие Education](../education-database-coverage.md),
[следующие этапы](../roadmap/SCALING_PLAN.md).

Уникальность, проверки CHECK, отложенные триггеры ограничений и защита неизменяемых записей являются частью модели. Они сохраняются в JSON-каталогах; DBML отражает физические таблицы и внешние ключи, но не заменяет исполнение миграций.

[DBML и каталоги](../database/README.md) · [Справочник столбцов](../database/SCHEMA_REFERENCE.md) · [Обновление](../operations/SAFE_DATABASE_UPGRADE.md) · [Инварианты](CORE_INVARIANTS.md)
