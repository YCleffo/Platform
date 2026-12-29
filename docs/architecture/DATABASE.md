# Архитектура баз данных

Русский · [English](DATABASE.en.md)

| Мигратор | База | Схемы | Миграции |
| --- | --- | --- | --- |
| Yii Core | `platform` | `core`, `platform_runtime`, `storage`, `media`, `activity`, `realtime`, `notifications`, `chat`, `workspace` | `php yii runtime:migrations:apply` |
| Yii Education и DeviceManagement | `platform` | `education`, `device_management` | Тот же запуск с `EDUCATION_ENABLED=1` |
| Symfony Commercial | `platform_commercial` | `commercial` | `apps/control-plane/migrations` |

Это границы установки схем. За операции внутри каждой схемы отвечает [владелец данных](../core-data-model.md#владельцы-данных). Например, Chat и Activity поставляются с Core и работают без Education. В `platform_runtime` хранятся идентичность установки и проверенные документы прав.

Commercial ведёт собственные учётные записи, каталог, подписки, счета, платежи, возвраты и операции установки. У баз нет общей транзакции или межбазовых внешних ключей. Системы связываются через аутентифицированные API, версионированные события и подписанные документы. Совпадение почты или UUID само по себе не связывает учётные записи.

PostgreSQL хранит постоянное состояние. Redis используется для временных счётчиков, блокировок и кэша. Для восстановления файлов нужна согласованная копия метаданных и объектного хранилища. Аватар профиля входит в резервную копию PostgreSQL как `core.persons.avatar_jpeg`.

## Порядок миграций

[MigrationTimeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php) выполняет план Core в одной транзакции под блокировкой PostgreSQL.

1. Сначала применяются миграции `sql/`. При включённом Education затем идут его миграции до `024_` и DeviceManagement. Это подготавливает источники для переноса старых данных.
2. Устанавливаются Storage вместе с Media, Activity, Realtime, Notifications, Chat и Workspace. В Activity перед `004_` предусмотрена сверка исторического импорта при восстановлении.
3. При включённом Education после общих схем применяются его миграции с `024_`. Перед удалением прежних таблиц переписки и уведомлений план сверяет историю. Домашние задания связаны с назначениями и попытками Activity внешними ключами. Миграция Education `033` останавливает обновление, если в Activity в той же организации отсутствует перенесённый тест, назначение или попытка ученика либо расходится участник попытки.

Даже для экспорта одной схемы важен весь план. Например, [Workspace 001](../../apps/backend/migrations/workspace/001_universal_workspace.sql) добавляет `deleted_at` в `media.assets`, `activity.items` и при наличии в `education.homework_assignments`. [Education 025](../../apps/backend/migrations/education/025_workspace_and_homework_integrity.sql) учитывает более позднее включение Education. На обновлённой базе физический порядок столбцов может отличаться от чистой установки. При расхождении сравните имена, типы, значения по умолчанию и ограничения столбцов.

Журнал `public.platform_migrations` хранит имена файлов Core. Восемь модульных журналов `module_migrations` при полной установке фиксируют также SHA-256. За Media отвечает журнал Storage. При сбое откатываются изменения и записи журнала текущего запуска Core. Commercial отдельно применяет миграции Doctrine и хранит версии в `public.doctrine_migration_versions`.

Миграции Core `036`, Chat `006` и Storage `007` удаляют дубли индексов после проверки оставшихся уникальных индексов. Ограничения сохраняются.

Миграции DeviceManagement `005`, Education `036` и Commercial `Version20261229000100` выводят из эксплуатации неиспользуемые таблицы. Если в них есть данные установки, обновление останавливается для [проверки содержимого](../operations/SAFE_DATABASE_UPGRADE.md#вывод-из-эксплуатации-неиспользуемых-таблиц). История попыток и оценок, записи об удалении данных и подписанные права установок сохраняются. Education `037` удаляет дублирующий журнал прежнего локального стенда только после переноса и сверки истории. Core `044` обновляет значение по умолчанию для [версии настроек аккаунта](USER_SETTINGS_PRIVACY.md), сохраняя имеющиеся строки.

[Полная диаграмма Core](../database/Platform_Core.dbml) объединяет все схемы, включая опциональные модули. [Диаграмма Commercial](../database/commercial/Commercial_ControlPlane_v2.dbml) описывает отдельную БД. Обе включают журнал своей БД в `public`. Полные определения ограничений, триггеров и функций находятся в каталогах и миграциях.

[DBML и каталоги](../database/README.md) · [Справочник столбцов](../database/SCHEMA_REFERENCE.md) · [Обновление](../operations/SAFE_DATABASE_UPGRADE.md) · [Инварианты](CORE_INVARIANTS.md) · [Education](EDUCATION_BACKEND.md)
