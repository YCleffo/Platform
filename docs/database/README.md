# Схема базы данных

DBML получен из каталога PostgreSQL после применения миграций. JSON сохраняет точные типы, значения по умолчанию, ограничения, индексы, триггеры и функции. Имена полей не используются для выдумывания связей.

| Область | Диаграмма | Полный каталог |
| --- | --- | --- |
| Core | [Core_v2.dbml](core/Core_v2.dbml) | [schema.catalog.json](core/schema.catalog.json) |
| Runtime | [Platform_Runtime_v1.dbml](runtime/Platform_Runtime_v1.dbml) | Общий с Core |
| Commercial | [Commercial_ControlPlane_v2.dbml](commercial/Commercial_ControlPlane_v2.dbml) | [schema.catalog.json](commercial/schema.catalog.json) |
| Education, явно включаемый | [Education_v1.dbml](education/Education_v1.dbml) | [schema.catalog.json](education/schema.catalog.json) |
| DeviceManagement | [DeviceManagement_v1.dbml](device_management/DeviceManagement_v1.dbml) | [schema.catalog.json](device_management/schema.catalog.json) |
| Storage | [Storage_v1.dbml](storage/Storage_v1.dbml) | [schema.catalog.json](storage/schema.catalog.json) |
| Media | [Media_v1.dbml](media/Media_v1.dbml) | Общий со Storage |
| Activity | [Activity_v1.dbml](activity/Activity_v1.dbml) | [schema.catalog.json](activity/schema.catalog.json) |
| Chat | [Chat_v1.dbml](chat/Chat_v1.dbml) | [schema.catalog.json](chat/schema.catalog.json) |
| Realtime | [Realtime_v1.dbml](realtime/Realtime_v1.dbml) | [schema.catalog.json](realtime/schema.catalog.json) |
| Notifications | [Notifications_v1.dbml](notifications/Notifications_v1.dbml) | [schema.catalog.json](notifications/schema.catalog.json) |
| Workspace | [Workspace_v1.dbml](workspace/Workspace_v1.dbml) | [schema.catalog.json](workspace/schema.catalog.json) |

Core DBML описывает схему `core`; общий JSON Core содержит также `platform_runtime`. Оба файла генерируются из фактического PostgreSQL после миграций, а не поддерживаются вручную.

Сохранённый срез включает 50 таблиц Core, 3 Runtime, 62 Commercial, 59 Education, 11 DeviceManagement, 15 Storage, 3 Media, 8 Activity, 8 Chat, 3 Realtime, 4 Notifications и 5 Workspace. Числа включают расположенные в этих схемах журналы `module_migrations`.

План миграций создаёт опциональные схемы Education и DeviceManagement при `EDUCATION_ENABLED=1`. Каталог Education фиксирует четыре внешних ключа домашних заданий к каноническим назначениям и попыткам Activity.
Источник: [миграции Education](../../apps/backend/migrations/education/),
[инструкция модуля](../architecture/EDUCATION_BACKEND.md),
[покрытие Education](../education-database-coverage.md).
Следующий шаг: [этап 3 плана масштабирования](../roadmap/SCALING_PLAN.md).

[Справочник таблиц и полей](SCHEMA_REFERENCE.md) · [Модель данных](../core-data-model.md) · [Бизнес-процессы](../processes/README.md)

Для обновления по существующим рабочим PostgreSQL-контейнерам:

```powershell
python scripts/database/export_schema.py --plane core
python scripts/database/export_schema.py --plane commercial
python scripts/database/export_schema.py --plane education
python scripts/database/export_schema.py --plane device_management
python scripts/database/export_schema.py --plane storage
python scripts/database/export_schema.py --plane activity
python scripts/database/export_schema.py --plane chat
python scripts/database/export_schema.py --plane realtime
python scripts/database/export_schema.py --plane notifications
python scripts/database/export_schema.py --plane workspace
python scripts/documentation/build-reference.py
python scripts/documentation/build-coverage.py
python scripts/documentation/build-education-coverage.py
npm run check:dbml --prefix scripts/documentation
python scripts/documentation/check-links.py
```

Для изолированного стенда укажите контейнер, базу и роль через `--container`, `--database` и `--user`. Срез PLATFORM_19_R получен из отдельных чистых баз Core с Education и Commercial. DBML показывает только те столбцы внешних таблиц, на которые ссылаются FK.

При обновлении каталога проверяются имена применённых файлов и SHA-256 в журналах модулей. `--check` проверяет совпадение файлов, а `--from-snapshot --check` сверяет сохранённые DBML без подключения к PostgreSQL.

Поля `person_id`, `account_id` и `deployment_id` в разных базах не означают один и тот же объект. На диаграммах показаны только реальные внешние ключи SQL. Проверки CHECK, частичные индексы и отложенные ограничения доступны в заметках DBML и полном JSON.
