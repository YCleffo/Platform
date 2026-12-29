# Схема базы данных

Русский · [English](README.en.md)

Диаграммы строятся по PostgreSQL после миграций. JSON-каталоги сохраняют типы, значения по умолчанию, ограничения, индексы, триггеры, представления и функции. Каждая связь в DBML соответствует внешнему ключу SQL. Совпадение имён столбцов в разных базах не устанавливает связь между записями.

Для вычисляемых столбцов JSON хранит режим PostgreSQL в `generated` и формулу в `generated_expression`. В DBML примечание к столбцу показывает выражение `GENERATED ALWAYS AS` и режим `VIRTUAL` или `STORED`. Значение по умолчанию для такого поля отсутствует.

При [личном входе в Platform](../architecture/AUTHENTICATION_AUTHORIZATION.md#личный-вход-в-platform) поле `commercial.control_auth_challenges.control_session_id` указывает на сессию, выдавшую одноразовый код `workspace_login`. Эта связь показана в диаграмме Commercial. В диаграмме Core запись `core.auth_external_identities` связывает подтверждённую личность провайдера `platform` с учётной записью. Поле `core.auth_sessions.external_session_ref` хранит непрозрачную ссылку для серверной проверки через API. Между базами внешнего ключа нет. Права `core.member` описаны в данных миграции Workspace, поэтому их изменение не добавляет таблиц на диаграмму.

[Полная диаграмма Core](Platform_Core.dbml) · [Диаграмма Commercial](commercial/Commercial_ControlPlane_v2.dbml)

Полная диаграмма Core включает опциональные схемы Education и DeviceManagement. Каждый внешний ключ ведёт к полному описанию таблицы в схеме владельца. Импортируйте Commercial отдельно. У каждой БД своя схема `public` и свой журнал миграций. Для работы с отдельным модулем можно использовать диаграммы ниже.

В примечании к проекту перечислены последовательности, расширения, представления и функции PostgreSQL. В JSON также сохранены настройки последовательностей и их привязки к столбцам. Экспортёр не читает текущие значения счётчиков. Функции расширений, например `pg_trgm`, определяет указанная в каталоге версия расширения. При неизвестной прикладной схеме экспорт остановится до определения её владельца.

| Область | Диаграмма | Каталог PostgreSQL |
| --- | --- | --- |
| Core | [Core_v2.dbml](core/Core_v2.dbml) | [schema.catalog.json](core/schema.catalog.json) |
| Runtime | [Platform_Runtime_v1.dbml](runtime/Platform_Runtime_v1.dbml) | Общий с Core |
| Commercial | [Commercial_ControlPlane_v2.dbml](commercial/Commercial_ControlPlane_v2.dbml) | [schema.catalog.json](commercial/schema.catalog.json) |
| Education, опционально | [Education_v1.dbml](education/Education_v1.dbml) | [schema.catalog.json](education/schema.catalog.json) |
| DeviceManagement, опционально | [DeviceManagement_v1.dbml](device_management/DeviceManagement_v1.dbml) | [schema.catalog.json](device_management/schema.catalog.json) |
| Storage | [Storage_v1.dbml](storage/Storage_v1.dbml) | [schema.catalog.json](storage/schema.catalog.json) |
| Media | [Media_v1.dbml](media/Media_v1.dbml) | Общий со Storage |
| Activity | [Activity_v1.dbml](activity/Activity_v1.dbml) | [schema.catalog.json](activity/schema.catalog.json) |
| Chat | [Chat_v1.dbml](chat/Chat_v1.dbml) | [schema.catalog.json](chat/schema.catalog.json) |
| Realtime | [Realtime_v1.dbml](realtime/Realtime_v1.dbml) | [schema.catalog.json](realtime/schema.catalog.json) |
| Notifications | [Notifications_v1.dbml](notifications/Notifications_v1.dbml) | [schema.catalog.json](notifications/schema.catalog.json) |
| Workspace | [Workspace_v1.dbml](workspace/Workspace_v1.dbml) | [schema.catalog.json](workspace/schema.catalog.json) |

[Инвентарь схем](SCHEMA_REFERENCE.md#инвентарь) показывает число таблиц, столбцов, ключей и ограничений. Список применённых миграций хранится в каждом каталоге. [Модель данных](../core-data-model.md) · [Покрытие Education](../education-database-coverage.md) · [Бизнес-процессы](../processes/README.md)

## Границы экспорта

- Параметр `--plane core` охватывает `core`, `platform_runtime` и схему `public` базы Core, а `--plane storage` охватывает `storage` и `media`. `--plane commercial` включает схемы `commercial` и `public` базы Commercial. У остальных областей имя совпадает со схемой. Education и DeviceManagement устанавливаются вместе при `EDUCATION_ENABLED=1`.
- Если внешний ключ ведёт в другую область той же базы, каталог сохраняет описание целевой таблицы в `external_tables`. В диаграмме модуля у внешней таблицы показаны только столбцы, нужные для связи. Например, Storage ссылается на `core.persons`, а четыре ключа домашних заданий Education ведут в Activity. При изменении целевой таблицы сверяйте и все ссылающиеся каталоги, даже если сами диаграммы не изменились.
- При подключении к БД экспортёр сверяет имена миграций Core и версии Doctrine в Commercial. Для `module_migrations` он также сверяет SHA-256 с учётом [допустимых исторических пар](../../apps/backend/migrations/checksum-compatibility.json). В `public.platform_migrations` и `public.doctrine_migration_versions` хешей нет. Поле `migration_sources` во всех JSON содержит хеши файлов репозитория с окончаниями строк LF.

`triggers[].enabled` хранит режим PostgreSQL. `O` — штатный, `D` — отключён, `R` — только для репликации, `A` — всегда. Для трёх последних режимов DBML показывает соответствующую команду `ALTER TABLE` рядом с определением триггера. Поле индекса `usable` учитывает `indisvalid`, `indisready` и `indislive`. Если индекс непригоден, нет обязательной схемы или целевой таблицы внешнего ключа, экспорт останавливается.

## Проверка и обновление

Запускайте из корня проекта. Для полного набора нужны отдельные базы Core с Education и Commercial после [применения миграций](../operations/SAFE_DATABASE_UPGRADE.md). Для проверки конкретной установки оставьте в списке только установленные области. По умолчанию используется Compose. Для отдельного стенда передайте `--container`, `--database` и `--user` для соответствующей базы.

```powershell
$planes = 'core', 'storage', 'activity', 'realtime', 'notifications', 'chat', 'workspace', 'education', 'device_management', 'commercial'
foreach ($plane in $planes) {
    python scripts/database/export_schema.py --plane $plane --check
    if ($LASTEXITCODE -ne 0) { throw $plane }
}
```

`--check` сравнивает JSON и DBML без записи файлов. Поле `server_version` в выводе команды показывает версию источника. В `normalized` видны поправки, применённые при сравнении и экспорте.

- Если изменилась только сборка PostgreSQL в пределах одной основной версии, каталог сохраняет версию исходного снимка. Смена основной версии или изменение схемы требуют обновления снимка.
- В простых телах SQL и PL/pgSQL окончания строк приводятся к LF. Сложные тела, включая многострочные литералы, сравниваются дословно.
- Если Workspace 001 добавил `media.assets.deleted_at` до Storage 006, столбец занимает позицию 21. Экспортёр проверяет порядок миграций в журналах, их SHA-256 и точную последовательность соседних столбцов. В JSON и DBML он показывает позицию 26, как на чистой установке. Физическая таблица остаётся без изменений. Другие перестановки и изменения определений столбцов фиксируются как расхождения.

Для проверки без БД добавьте `--from-snapshot` к `--check`. Этот режим проверяет миграции репозитория и воспроизводимость диаграмм из сохранённых каталогов, но не обнаруживает расхождения с работающей БД.

При намеренном изменении схемы повторите экспорт затронутых областей без `--check` на чистом стенде целевого выпуска. Просмотрите изменения, затем обновите справочники и проверьте ссылки.

```powershell
python scripts/documentation/build-reference.py
python scripts/documentation/build-coverage.py
python scripts/documentation/build-education-coverage.py
npm run check:dbml --prefix scripts/documentation
python scripts/documentation/check-links.py
```
