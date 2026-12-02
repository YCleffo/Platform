# Аудит Platform

Последние локальные проверки, исправления и открытые условия выпуска приведены в [приёмке PLATFORM_21_R2](audits/PLATFORM_21_R2_ACCEPTANCE.md). Матрица GitHub Actions предшествующего кандидата сохранена в [приёмке PLATFORM_19_R](audits/PLATFORM_19_R_ACCEPTANCE.md). Сверка ниже описывает состояние на 20 ноября 2026 года.

Дата сверки: **20 ноября 2026**. База: `main`, `ce52c9c62a14b76c9edb7496e16169733946ef66`, плюс изменения CLASSROOM_03.

**Статус: INTEGRATED_LOCAL — локальная интеграция и контракты полностью подтверждены; промышленная эксплуатация и нативная Windows VM требуют целевых сред.** Core, Commercial, Education, DeviceManagement, Storage, Windows Agent и Frontend проверены сквозными тестами. Промышленное окружение (SMTP, YooKassa, внешний DNS/TLS) и нативная гостевая Windows VM LogonUI остаются отдельными этапами приёмки.

Дальнейшие действия: [масштабирование с этапами и критериями](roadmap/SCALING_PLAN.md), [план развития продукта](roadmap/PLATFORM_ROADMAP.md), [условия выпуска](operations/READINESS.md). Открытые задачи ссылаются на документы с процедурами и следующими шагами.

## Область и способ проверки

Сверены 50 исходных Markdown-документов `docs`, корневое руководство и материалы интерфейса, Communication, API сессий, инструментов документации, конфигурации персональных данных и наблюдаемости. Учтены OpenAPI, схемы событий, JSON-каталоги БД, DBML и 13 процессных диаграмм. Утверждения сопоставлены с маршрутами, миграциями, адаптерами, маршрутизатором интерфейса, командами npm, Compose и `.github/workflows/ci.yml`. План масштабирования добавлен по этой сверке.

Это аудит состояния и документации. Полное сканирование безопасности, повтор всех PHP/браузерных наборов, нагрузочная аттестация и приёмка промышленных провайдеров здесь не выполнялись. Наличие теста или задачи CI означает наличие проверки; успех конкретного SHA требует результата запуска.

## Что уже реализовано

| Область | Подтверждённое состояние исходников | Ограничения и следующие шаги |
| --- | --- | --- |
| Учётные записи и доступ Core | Person отдельно от Account; пароль, Google/Telegram OIDC, ключи доступа, TOTP, восстановление, непрозрачные сессии, RBAC, организации и сервисные данные | Реальные OAuth-секреты, перенаправления и эксплуатация ключей проверяются отдельно: [аутентификация/MFA](security/AUTHENTICATION_AND_MFA.md), [авторизация](architecture/AUTHENTICATION_AUTHORIZATION.md), [организации](architecture/ORGANIZATION_ACCESS.md) |
| Администрирование и самообслуживание Core | `/admin`, справочники, жизненные циклы, RBAC, настройки/модули/флаги, профиль, безопасность, запросы персональных данных, реестр приватности и присутствие | Нужна приёмка прикладной роли БД промышленного окружения: [консоль](operations/ADMIN_CONSOLE.md), [интерфейс](frontend/README.md), [роли](operations/DATABASE_ROLES.md) |
| Commercial | Независимые Symfony и БД; Control User, аккаунты/участники/приглашения, каталог, расчёты, счета/платежи/возвраты/чеки, смена тарифов, продление/просрочка, использование, аналитика, аудит и собственная выгрузка | Испытательная среда YooKassa, публичные уведомления и настоящий SMTP остаются открытыми: [жизненный цикл](architecture/COMMERCIAL_CONTROL_PLANE.md), [безопасность](architecture/COMMERCIAL_SECURITY.md), [выпуск](operations/READINESS.md) |
| Оператор Commercial | `/operator` с отдельной сессией в памяти; приём/исполнение запросов и инциденты персональных данных, подтверждения компенсаций с независимыми полномочиями/MFA | Нужны реальные полномочия, защищённые доказательства и внешняя проверка перевода: [компенсации](operations/EXTERNAL_COMPENSATION.md), [данные Commercial](privacy/CONTROL_PLANE_PRIVACY.md) |
| Education | `App\Education`, схема `education`, семь SQL-миграций и журнал; 66 HTTP-операций, пять разделов, шесть быстрых действий, группы/ученики/занятия/посещаемость, итоги и результаты занятий, аккаунты и приглашения учеников, активности и тренажёр, журнал группы, карточка ученика, файлы, профиль, переписка и входящие сообщения. Модули `App\DeviceManagement` (схема `device_management`) и `App\Storage` (схема `storage`) владеют компьютерами, Windows-сессиями и документами учеников; агент — отдельное приложение `apps/agent` | Флаги по умолчанию 0; обязательны членство, разрешение и назначение преподавателя или активированный аккаунт ученика. Кандидаты/основания/ограничения/уничтожение/файлы/подтверждения реализованы. Нужны общее хранилище реплик и промышленная политика: [Education](architecture/EDUCATION_BACKEND.md), [этапы 3–4](roadmap/SCALING_PLAN.md) |
| Персональные данные Core | Цели/согласия, представители/полномочия, запросы/сроки, выгрузка/исправление/прекращение, ограничения/запреты уничтожения, оценка хранения и контролируемые обработчики | Политики и покрытие ресурсов не возникают автоматически: [Core](architecture/PRIVACY_COMPLIANCE_CORE.md), [поставщики сведений](architecture/PRIVACY_MODULE_CONTRIBUTORS.md), [хранение и уничтожение](architecture/RETENTION_ERASURE.md) |
| Фоновые процессы и состояние | Планировщики, почтовые/исходящие обработчики, сигналы активности, готовность, аренда/повтор, ограниченные порции, блокировка отдельной задачи | Локальные Prometheus/Alertmanager/Grafana, экспортёры, защищённый `/metrics` и инструмент измерений реализованы. Промышленный получатель/объёмы, журналы/OTel/Sentry и высокая доступность не подтверждены: [задачи](architecture/BACKGROUND_JOBS.md), [наблюдаемость](../infra/observability/README.md), [SLO](operations/SLO.md), [этап 2](roadmap/SCALING_PLAN.md) |
| Межсервисные контракты | M2M-секреты/полномочия/замена, Ed25519-права, возрастающая последовательность, аутентифицированное получение, версии схем событий | Универсальной шины событий нет: [M2M](architecture/M2M_SERVICE_AUTHENTICATION.md), [события](architecture/EVENT_CONTRACTS.md) |
| Подготовка установок и копии | Сохранены local-docker, постоянные операции, активация/обновление/удаление и контрольная резервная копия | Только разработка/тесты/выделенный режим. Резервный обработчик и подготовка не подключены основным Compose. Промышленная/общая среда, размещение у заказчика, DNS/TLS/облако и автоматический откат не реализованы: [подготовка](operations/PROVISIONING.md), [копии](operations/BACKUP_RESTORE.md), [этап 5](roadmap/SCALING_PLAN.md) |

Core Account, Control User, Commercial Account, Person и Organization различны. Education использует Core и не переносит учебные данные в Commercial. Правила: [модульность](architecture/MODULARITY.md), [инварианты](architecture/CORE_INVARIANTS.md), [данные](core-data-model.md).

## Что устарело и исправлено в документах

| Прежнее описание | Актуальное состояние |
| --- | --- |
| Education — будущий продукт без API | Первая версия реализована за выключенными флагами: [план развития](roadmap/PLATFORM_ROADMAP.md), [интерфейс](frontend/README.md), [руководство приложения](../apps/frontend/README.md) |
| Финансовые маршруты ждут операторской модели | Модель и интерфейс есть; нужны независимые полномочия: [план](roadmap/PLATFORM_ROADMAP.md), [компенсации](operations/EXTERNAL_COMPENSATION.md) |
| Собственные сессии не зарегистрированы | Есть `GET /api/auth/sessions`, `DELETE /api/auth/sessions/{id}`, `POST /api/auth/sessions/revoke-others`: [контракт](../apps/backend/src/Core/Auth/Api/SESSIONS.md) |
| Кабинета и графиков нет | Кабинет, аналитика, графики, сравнение `/plans`, детали `/plans/:code`, редактор `/operator/catalog` с черновиками/публикацией существуют: [процессы](processes/README.md), [план](roadmap/PLATFORM_ROADMAP.md) |
| В Core 23 таблицы | Текущий каталог: Core 50, Runtime 3, Commercial 62, Education 15 с журналом; Education имеет отдельные каталог/DBML/покрытие: [БД](database/README.md), [архитектура](architecture/DATABASE.md) |
| Промышленный транспорт и будущий браузерный контракт уже развёрнуты | Уточнены целевые требования и существующая SPA с токенами в памяти: [безопасность](architecture/SECURITY_HARDENING.md) |
| Копии и подготовка включаются старым профилем Compose | Нужна отдельная конфигурация; прежние команды профилей не являются инструкцией основного Compose: [подготовка](operations/PROVISIONING.md), [копии](operations/BACKUP_RESTORE.md) |
| Прежние успешные проверки, размеры сборки, контейнеры и очистка — текущий результат | История отделена от результатов ниже; исходный отчёт сохранён в Git |

Согласованы хранилище аудита ключей доступа и безопасные ошибки, владение данными Education и персональными данными. Справочник/DBML и срез Commercial перегенерированы с `catalog_operators`; основной срез и покрытие Core не изменились.

## Проверки этого прохода

| Проверка | Результат 6 ноября 2026 |
| --- | --- |
| Срез Core и хеши миграций | Пройдено: 53 таблицы `core` + `platform_runtime` |
| Срез Commercial и хеши | Пройдено: 62 таблицы |
| Срез Education и хеши | Пройдено: 15 таблиц, включая `education.module_migrations`; 2 миграции |
| Формируемые справочник и покрытие | Пройдено: Core/Runtime, Commercial, отдельное покрытие Education |
| Парсер DBML | Пройдено: Core 50 / Runtime 3 / Commercial 62 / Education 15; внешние ключи 86 / 1 / 98 / 11 |
| TypeScript интерфейса | Пройдено: `npm run typecheck` |
| Модульные/компонентные тесты | Пройдено: **76 файлов / 389 тестов**, включая сравнение/детали тарифов, локальный QR-генератор и маршрутизатор |
| Публичные страницы тарифов | Пройдено: `/plans`, `/plans/:code`, 4 демонстрационных тарифа, мобильная типографика таблицы, axe **34 состояния**, 384 теста |
| Редактор черновиков/публикации | Пройдено: `catalog_operators`, API черновика→версии→публикации, неизменяемые опубликованные условия, `/operator/catalog`; локальный API/браузер, модульные тесты Control 148/618 |
| Соответствие Education OpenAPI, ссылок/аутентификации; путей/прав Core и языков | Пройдено: **4 теста**, 66 операций Education |
| Жизненный цикл данных Education | Пройдено: **29 тестов / 409 утверждений**; кандидаты/основания/ограничения/уничтожение метаданных и файлов, итоги и результаты занятий, журнал группы, карточка ученика, аккаунты и активности, устройства и документы Storage, регистрация зависимостей, идемпотентность ID на синтетических правилах хранения |
| Наблюдаемость | Локально пройдено: **7/7 целей Prometheus**, экспортёр узла/дисковое правило проверены отдельно, 11 правил, источник/панель Grafana, доставка Alertmanager→приёмник. Пятисекундная нагрузка не доказывает промышленную производительность |
| Ссылки и пробелы Markdown | Пройдено: 706 локальных ссылок в 56 документах; `git diff --check` без ошибок |
| CI текущего исходного SHA | Подключённый GitHub для `76759ae4…` вернул пустой список запусков; полный успешный CI **не подтверждён** |

Команды: `python scripts/database/export_schema.py --plane core --from-snapshot --check`, аналогично `--plane commercial` и `--plane education`; `python scripts/documentation/build-reference.py --check`, `python scripts/documentation/build-coverage.py --check`, `python scripts/documentation/build-education-coverage.py --check`, `npm run check:dbml --prefix scripts/documentation`, `npm run typecheck`, `npm test`, `node --test scripts/education-contract.test.mjs scripts/workbench-contracts.test.mjs` из `apps/frontend`; `vendor/bin/phpunit --bootstrap tests/bootstrap.php tests/Education` в тестовой среде сервера с `EDUCATION_ENABLED=1`.

Также: `docker compose -f compose.yaml -f compose.observability.yaml --profile control config --quiet`, `promtool check config/rules`, `amtool check-config`, `node scripts/observability/verify-alert-delivery.mjs`, `CAPACITY_* node scripts/observability/capacity-baseline.mjs`, `python scripts/documentation/check-links.py`, `git diff --check`.

Проверки срезов не обращаются к живой БД и не доказывают установку Education или схему работающего окружения; они подтверждают сохранённый каталог и хеши. Тесты персональных данных используют синтетические правила, а не утверждённую промышленную политику. Локальная наблюдаемость доказывает доставку только местному приёмнику; промышленный получатель и представительные объёмы требуют отдельного запуска.

### Исторические результаты

Прежний аудит сообщал успех PHP/браузерных наборов, интеграции Education, загрузки/скачивания, адаптивной раскладки/axe и ролей БД. Здесь эти прежние результаты не запускались повторно. Полный CI #22 относится к `ea0dc554…` **до** Education. Позднее добавлены Education и исправления CI, операторского и пользовательского интерфейса персональных данных. [Исходный отчёт и доказательства](https://github.com/YCleffo/Platform/blob/76759ae4fec37f15b233d2a6705163d92af7005e/docs/AUDIT.md). Старые хеши локальных ZIP, счётчики контейнеров и временные стенды не доказывают текущий релиз.

## Остаточный инвентарь безопасности образов

Свежий Trivy для выпускаемых хешей здесь не выполнялся. Обновление Composer и прежний успех проверки исправляемых находок не закрывают уязвимости системных пакетов. Статус **NOT_ACCEPTED — риск не принят, выпуск заблокирован**. Текущие CVE/счётчики без нового сканирования не утверждаются.

Нужны полные перечни и отдельная проверка исправляемых высоких/критических уязвимостей всех образов, затем исправление или оформленное принятие остатка: [безопасность образов](operations/IMAGE_SECURITY.md). Отчёты сохраняются с выпуском.

## Открытые задачи по приоритету

Приоритет определяет порядок приёмки, а не новую найденную уязвимость.

| Приоритет | Задача | Критерий | Дальнейшие действия |
| --- | --- | --- | --- |
| P0 | Полный CI выпускаемого SHA | Завершены Education, браузеры, периодические расчёты, межсистемные и сканирования; материалы доступны | [Готовность](operations/READINESS.md), [проверки CI](../.github/workflows/ci.yml), [этап 1](roadmap/SCALING_PLAN.md) |
| P0 | Промышленное окружение | Роли БД разделены; секреты/TLS/DNS/прокси, SMTP/OIDC/YooKassa и риски образов проверены | [Роли](operations/DATABASE_ROLES.md), [секреты](operations/ENVIRONMENT.md), [транспорт](architecture/SECURITY_HARDENING.md), [образы](operations/IMAGE_SECURITY.md) |
| P0 | Восстановление | Утверждены RPO/RTO, пройдены восстановление/PITR и файлы Education вместе с БД; уничтожение повторено до открытия доступа | [Копии](operations/BACKUP_RESTORE.md), [обновление](operations/SAFE_DATABASE_UPGRADE.md), [уничтожение](architecture/RETENTION_ERASURE.md), [этап 2](roadmap/SCALING_PLAN.md) |
| P0 | Доказательства персональных данных | Реальные цели/основания/сроки/календарь/оператор, обработчики/передачи/резидентность и хранилище; обе проверки соответствия проходят | [Политика](privacy/PRODUCTION_PROCESSING_POLICY.md), [установка](../deployment/privacy/README.md), [Commercial](privacy/CONTROL_PLANE_PRIVACY.md) |
| P1 | Промышленная наблюдаемость | Внешний получатель доставляет оповещения; SLO/RPO/RTO утверждены; отчёт на представительных объёмах | [SLO](operations/SLO.md), [наблюдаемость](../infra/observability/README.md), [задачи](architecture/BACKGROUND_JOBS.md), [этап 2](roadmap/SCALING_PLAN.md) |
| P2 | Несколько реплик | Общие закрытые файлы и постоянные данные, проверенные конкурентность/повторы, отказ реплики и совместимость миграций | [Хранилище](architecture/EDUCATION_BACKEND.md), [инварианты](architecture/CORE_INVARIANTS.md), [этап 4](roadmap/SCALING_PLAN.md) |
| P2 | Тиражирование | Промышленный провайдер, секреты/копии/прокси; создание/обновление/удаление проверены | [Подготовка](operations/PROVISIONING.md), [M2M](architecture/M2M_SERVICE_AUTHENTICATION.md), [этап 5](roadmap/SCALING_PLAN.md) |

Программная часть P1 Education выполнена: каталогизация, кандидаты/основания/ограничения, уничтожение метаданных и файлов с подтверждением элемента; тесты `9/99`. Программная и конфигурационная часть наблюдаемости выполнена: `/metrics`, Caddy 2019, Prometheus, Alertmanager, Grafana, экспортёры и [измеритель производительности](../scripts/observability/capacity-baseline.mjs); локальная доставка проверена. Промышленный получатель, реальные объёмы и утверждённые RPO/RTO/SLO остаются условиями выпуска. Статус — **NOT_READY**. Критерии продукта и нагрузки разделены в [плане развития](roadmap/PLATFORM_ROADMAP.md) и [масштабировании](roadmap/SCALING_PLAN.md).

## Карта остальных источников

| Группа | Документы |
| --- | --- |
| Вход в проект | [Руководство](../README.md), [индекс](README.md), [данные](core-data-model.md), [процессы и 13 диаграмм](processes/README.md) |
| Архитектура и хранение | [Сервер Core](architecture/CORE_BACKEND.md), [БД](architecture/DATABASE.md), [справочник](database/SCHEMA_REFERENCE.md), [покрытие Core/Runtime](core-database-coverage.md), [покрытие Education](education-database-coverage.md), [инструменты документации](../scripts/documentation/README.md) |
| Язык и сообщения | [Локализация](architecture/INTERNATIONALIZATION.md), [доставка](architecture/COMMUNICATION.md), [API доставки](../apps/backend/src/Core/Communication/Api/README.md), [уведомления](architecture/NOTIFICATIONS.md), [предпросмотр писем](operations/EMAIL_PREVIEW.md) |
| Предпочтения | [Настройки](architecture/USER_SETTINGS_PRIVACY.md), [присутствие](architecture/PRESENCE.md); не заменяют согласия или доменный доступ |
| Инвентари данных | [Core](privacy/CORE_DATA_INVENTORY.md), [Commercial](privacy/CONTROL_PLANE_PRIVACY.md); [Education](education-database-coverage.md) описывает таблицы, но не заменяет инвентарь персональных данных |
| Доказательства установки | [Резидентность](privacy/DATA_RESIDENCY.md), [обработчики/передачи](privacy/PROCESSORS_AND_TRANSFERS.md), [матрица ИСПДн](privacy/ISPDN_SECURITY_MATRIX.md), [уничтожение](privacy/PERSONAL_DATA_DESTRUCTION_EVIDENCE.md) |
| Права и публикация | [Информация об обработке](privacy/PROCESSING_INFORMATION.md), [согласие распространения](privacy/DISTRIBUTION_CONSENT.md); публичные имена и аватары требуют разрешённого пути |

Изменяя маршруты, миграции, права, топологию или владение данными, обновляйте профильный документ и аудит. Результаты фиксируйте с SHA и средой; следующие этапы поддерживайте в [масштабировании](roadmap/SCALING_PLAN.md) и [плане развития](roadmap/PLATFORM_ROADMAP.md).
