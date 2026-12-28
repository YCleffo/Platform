# Роли PostgreSQL и минимальные привилегии

Русский · [English](DATABASE_ROLES.en.md)

В локальном Compose `scripts/database/migrate.py` подключается от владельца базы для миграций. `scripts/database/provision-runtime-roles.py` выдаёт отдельным ролям HTTP-приложений, обработчиков и планировщиков права на существующие объекты. Сервисы Core и Commercial используют собственные подключения.

## Разделение ролей

| Роль | Назначение | Права |
| --- | --- | --- |
| Владелец (`owner`) | Владение базой и управление ролями | `CREATEDB`, управление членствами; не используется приложением |
| Мигратор (`migrator`) | Применение миграций | `CREATE`/`USAGE` на схемах, владение объектами, `ALTER DEFAULT PRIVILEGES` |
| Прикладная (`runtime`) | HTTP, обработчики и планировщик | `CONNECT`, `USAGE` на схемах, `SELECT/INSERT/UPDATE/DELETE`, `USAGE/SELECT` на последовательностях, `EXECUTE` на прикладных функциях |
| Служебная (`maintenance`) | Контролируемые команды жизненного цикла и очистки | Отдельные учётные данные; наследует прикладную роль и получает ограниченные права жизненного цикла аудита; не владелец или мигратор |
| Резервная (`backup`) | Резервное копирование | `CONNECT`, чтение; отдельные учётные данные |

Прикладная роль не получает `CREATE`, `TRUNCATE`, `REFERENCES`, `REPLICATION`, `BYPASSRLS`, членство в
роли владельца/мигратора, доступ к `pg_read_file`, изменение `doctrine_migration_versions` и таблиц истории
миграций. Скрипт явно отзывает все членства прикладной роли и требует
`RUNTIME_ROLE != MIGRATION_ROLE`.

`MAINTENANCE_ROLE` и `MAINTENANCE_PASSWORD` задаются вместе и отдельно от прикладной роли и владельца.
Обычная прикладная роль не получает UPDATE/DELETE/TRUNCATE для неизменяемого аудита; служебный доступ используется только с проверками политики жизненного цикла и полномочий CLI.
Назначать и отзывать полномочия в `commercial.catalog_operators`, `commercial.financial_operators` и `commercial.privacy_operators` может администратор БД. Приложение читает назначения. Для `SELECT FOR SHARE` при финансовых операциях и работе с персональными данными оно получает `UPDATE(control_user_id)` на двух соответствующих таблицах. Триггеры `operator_identity_immutable` запрещают запись в этот столбец даже без изменения значения. Для `commercial.refund_late_conflicts` приложению доступны только чтение и добавление свидетельств.

## Новая база Commercial

1. Создать базу и роли владельца, мигратора и приложения средствами администратора.
2. Выдать мигратору членство во владельце схемы и выполнить миграции.
3. Проверить и при необходимости отозвать `SECURITY DEFINER` у функций, созданных не мигратором.
4. Запустить `scripts/operations/provision-db-role.sh` для схем `commercial` и `public`.
   `public` содержит `doctrine_migration_versions`; прикладная роль получает на неё только `USAGE`
   и `SELECT`, без DML и DDL.
5. Подключить приложение с прикладной ролью, мигратор — только для шага миграции.

Пример:

```bash
PGHOST=db PGPORT=5432 PGADMIN_USER=platform_owner PGDATABASE=platform_commercial \
SCHEMAS=commercial,public RUNTIME_ROLE=platform_commercial_runtime \
RUNTIME_PASSWORD='...' MIGRATION_ROLE=platform_commercial_migrator \
bash ./scripts/operations/provision-db-role.sh
```

Для Core используются схемы `core,platform_runtime,public,storage,media,activity,realtime,notifications,chat,workspace` и отдельные роли. Пароли и
членства не хранятся в репозитории; `RUNTIME_PASSWORD` передаётся из хранилища секретов. Скрипт
читает пароль внутри `psql` через `\getenv`, а не аргументами процесса; промышленные журналы DDL не должны
включать текст `CREATE/ALTER ROLE ... PASSWORD`.

После установки Education добавить `education,device_management` в `SCHEMAS` и повторить
выдачу разрешений с прежними учётными данными владельца, прикладной и служебной ролей.
Прикладная роль получает доступ только на чтение ко всем журналам `module_migrations`. Порядок установки:
[серверная часть Education](../architecture/EDUCATION_BACKEND.md).

## Проверка отказа

На изолированной копии выполнить от прикладной роли:

```sql
CREATE TABLE commercial.should_fail (id int); -- ОШИБКА: нет прав на схему commercial
TRUNCATE commercial.commercial_accounts;       -- ОШИБКА: нет прав
ALTER TABLE commercial.commercial_accounts ADD COLUMN x int; -- ОШИБКА
DELETE FROM public.doctrine_migration_versions; -- ОШИБКА
SELECT pg_read_file('/etc/passwd');            -- ОШИБКА
```

Затем повторить бизнес-операции (создание аккаунта, приглашения, членства, расчёты) от прикладной роли.
Результат фиксируется в доказательствах выпуска, а не в рабочей базе.

Скрипт проверен на отдельной базе Commercial: `SELECT` из `commercial` проходит, а `CREATE TABLE`,
`TRUNCATE` и `DELETE FROM public.doctrine_migration_versions` завершаются `permission denied`.
Проверка CI `scripts/ci/db-role-gate.sh core|commercial` выполняет это на одноразовых БД:
создаёт отдельную прикладную роль, проверяет `rolsuper/rolcreatedb/rolcreaterole/rolbypassrls = 0`,
явно проверяет `has_schema_privilege`/`has_database_privilege`/`has_table_privilege`,
разрешает чтение прикладной таблицы и требует отказа для DDL, `TRUNCATE`, удаления истории
миграций (`public.platform_migrations` в Core, `public.doctrine_migration_versions`
в Commercial) и `pg_read_file`. Каждый отказ обязан быть `SQLSTATE 42501` и выполняется
в откатываемой транзакции; `0A000` (например, FK-ограничение), ошибки синтаксиса/соединения
и неожиданный успех делают проверку неуспешной. Это проверка ролей, а не доказательство всех
сценариев HTTP/обработчиков; полный жизненный цикл под прикладной ролью остаётся обязательной
проверкой выпуска.

## Ограничения

- Если настройка ролей завершается с `already owns database objects`, проверьте `pg_namespace.nspowner` и `pg_class.relowner`, включая `workspace.module_migrations`. После резервирования и остановки писателей передайте только подтверждённые объекты мигратору или владельцу в транзакции. Повторите настройку ролей и убедитесь, что приложение может читать журнал, но не менять его.
- Скрипт не переключает рабочую установку автоматически: это осознанная операция оператора.
- Существующие объекты должны принадлежать мигратору или владельцу; `REASSIGN OWNED` не выполняется
  автоматически.
- Пароль пользователя начальной настройки Compose остаётся локальным секретом и не должен использоваться
  промышленным приложением.
