# Роли PostgreSQL и минимальные привилегии

Русский · [English](DATABASE_ROLES.en.md)

В локальном Compose `scripts/database/migrate.py` подключается от владельца базы для миграций. `scripts/database/provision-runtime-roles.py` выдаёт отдельным ролям HTTP-приложений, обработчиков и планировщиков права на существующие объекты. Сервисы Core и Commercial используют собственные подключения.

## Разделение ролей

| Роль | Назначение | Права |
| --- | --- | --- |
| Владелец (`owner`) | Администрирование базы и ролей | Управление объектами и членствами |
| Мигратор (`migrator`) | Применение миграций | `CREATE` и `USAGE` на схемах, владение объектами, `ALTER DEFAULT PRIVILEGES` |
| Прикладная (`runtime`) | HTTP и обработчики | `CONNECT`, `USAGE` на схемах, чтение и изменение прикладных таблиц с указанными ниже ограничениями, `USAGE/SELECT` на последовательностях, `EXECUTE` на прикладных функциях |
| Служебная (`maintenance`) | Планировщики и команды жизненного цикла | Наследует прикладную роль и получает ограниченный доступ к аудиту |
| Резервная (`backup`) | Резервное копирование | Отдельно настроенные `CONNECT` и чтение |

В локальном Compose владелец выполняет и миграции. Скрипт отзывает прежние членства прикладной роли, проверяет `RUNTIME_ROLE != MIGRATION_ROLE` и запрещает использовать для приложения роль администратора. У прикладной роли нет `CREATE`, `TRUNCATE`, `REFERENCES`, `REPLICATION`, `BYPASSRLS`, доступа к `pg_read_file` и прав на изменение истории миграций.

Задайте `MAINTENANCE_ROLE` и `MAINTENANCE_PASSWORD` вместе. Используйте отдельные учётные данные. В `core.audit_events` и `commercial.audit_events` прикладной роли доступны чтение и добавление. Служебная роль дополнительно получает `DELETE` для регламентной очистки и `UPDATE(id)` для блокировки `FOR UPDATE`. Триггеры по-прежнему запрещают фактическое изменение записей. Команды CLI проверяют полномочия и политику хранения.

Назначать и отзывать полномочия в `commercial.catalog_operators`, `commercial.financial_operators` и `commercial.privacy_operators` может администратор БД. Приложение читает назначения. Для `SELECT FOR SHARE` при финансовых операциях и работе с персональными данными оно получает `UPDATE(control_user_id)` на двух соответствующих таблицах. Триггеры `operator_identity_immutable` запрещают запись в этот столбец даже без изменения значения. Для `commercial.refund_late_conflicts` приложению доступны только чтение и добавление свидетельств.

## Новая база Commercial

1. Создайте базу и настройте доступ владельца и мигратора. Мигратору нужны права на создание объектов и изменение принадлежащих ему объектов. Выполните миграции.
2. Проверьте функции с `SECURITY DEFINER`. Скрипт автоматически разрешает вызов только функций, работающих с правами вызывающего.
3. Запустите `scripts/operations/provision-db-role.sh` с `SCHEMAS=commercial,public`. Скрипт создаёт или настраивает роли приложения и обслуживания. В схеме `public` прикладная роль получает `USAGE` на схему и `SELECT` на таблицы.
4. Проверьте права и настройте подключения. Используйте мигратора только для обновления схемы.

Для ручного запуска заранее передайте `PGADMIN_PASSWORD`, `RUNTIME_PASSWORD` и `MAINTENANCE_PASSWORD` через защищённое окружение. Ниже приведён пример с отдельным мигратором.

```bash
PGHOST=db PGPORT=5432 PGADMIN_USER=platform_owner PGDATABASE=platform_commercial \
SCHEMAS=commercial,public RUNTIME_ROLE=platform_commercial_runtime \
MAINTENANCE_ROLE=platform_commercial_maintenance MIGRATION_ROLE=platform_commercial_migrator \
bash ./scripts/operations/provision-db-role.sh
```

Для Core укажите `SCHEMAS=core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace`. Если установлена [Education](../architecture/EDUCATION_BACKEND.md), добавьте `education,device_management`. В локальном Compose `python scripts/database/provision-runtime-roles.py core` обнаруживает эти схемы автоматически. Используйте `commercial` для отдельной базы Commercial или `all` для обеих. Повторяйте выдачу прав после миграций.

Скрипт Bash передаёт пароли ролей в `psql` через `\getenv`. Не записывайте в журналы параметры запуска Docker, развёрнутую конфигурацию Compose или текст `CREATE/ALTER ROLE ... PASSWORD`.

## Проверка отказа

На изолированной копии Commercial подключитесь от прикладной роли. В результате этого запроса только `can_read` должно быть истинным.

```sql
SELECT has_schema_privilege(current_user, 'commercial', 'CREATE') AS can_create,
       has_table_privilege(current_user, 'commercial.commercial_accounts', 'SELECT') AS can_read,
       has_table_privilege(current_user, 'commercial.commercial_accounts', 'TRUNCATE') AS can_truncate,
       has_table_privilege(current_user, 'public.doctrine_migration_versions', 'DELETE') AS can_delete_history;
```

Для полной проверки прав CI запускает `scripts/ci/db-role-gate.sh core` и `scripts/ci/db-role-gate.sh commercial` на одноразовых БД. Скрипт сверяет атрибуты роли и фактические права. Для `public.platform_migrations`, `public.doctrine_migration_versions` и каждого установленного `module_migrations` требуется чтение. Запись, в том числе на уровне столбцов, создание триггеров и внешних ключей запрещены. Для Education и DeviceManagement включите `EDUCATION_ENABLED=1`.

Каждая отрицательная проверка проходит в отдельной транзакции с откатом. Для DDL, `TRUNCATE`, удаления истории, изменения аудита прикладной ролью, повышения привилегий и `pg_read_file` требуется отказ с `SQLSTATE 42501`. Другой код ошибки, например `0A000` из-за внешнего ключа, тоже означает провал. Отдельно проверяются служебная роль, права операторов Commercial и добавление свидетельств о возвратах.

Перед выпуском повторите бизнес-сценарии создания аккаунта, приглашений, членства и расчётов через HTTP и обработчики с реальными ролями приложения на изолированном стенде.

## Ограничения

- Если настройка ролей завершается с `already owns database objects`, проверьте `pg_namespace.nspowner` и `pg_class.relowner`, включая `workspace.module_migrations`. После резервирования и остановки писателей передайте только подтверждённые объекты мигратору или владельцу в транзакции. Повторите настройку ролей и убедитесь, что приложение может читать журнал, но не менять его.
- Переключение подключений приложения выполняет оператор. Скрипт не выполняет `REASSIGN OWNED`. Объекты должны принадлежать мигратору или владельцу.
- Храните пароль начальной настройки Compose отдельно от учётных данных приложения. Не передавайте его HTTP-сервисам и обработчикам.
