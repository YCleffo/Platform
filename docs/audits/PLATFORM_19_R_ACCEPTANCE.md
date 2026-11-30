# PLATFORM_19_R Recovery, Consolidation & Stabilization

## 1. Verdict

**PLATFORM_19_R_READY**. Все 19 задач GitHub Actions прошли на одном кандидате ветки `platform-19-r-recovery`. [Машиночитаемые результаты](platform19-r-evidence.json).

## 2. Baseline

На старте `main` и `origin/main` указывали на `085fabbcb3bd0cc85d9366bfb319de24d245c629` (7.4.4.1, PLATFORM_19_A). В [запуске 46028330645, попытка 1](https://github.com/YCleffo/Platform/actions/runs/46028330645) завершились 19 задач, 8 успешно и 11 с ошибкой. Последний успешный запуск основной ветки на момент проверки — [45421507361](https://github.com/YCleffo/Platform/actions/runs/45421507361), SHA `8cd4437e610f208e4a866c2affbf989c075ac034`.

В рабочем дереве до начала работы уже были изменения обоих Composer lock-файлов и локальное дополнение инструкции по обслуживанию Docker.

## 3. Root causes

- Исходные lock-файлы удерживали версии Symfony с 4 advisories у Core и 15 у Commercial. Обязательные проверки останавливали последующие шаги PHP.
- Миграторы использовали разные наборы и порядок SQL. Education обращался к общим `chat.rooms` и `activity.attempts`, а провайдер Privacy export обращался к `workspace.preferences` на стенде Core, где была поднята только базовая схема.
- Education применял миграцию привязок к общей схеме до гарантированного наличия канонических объектов. На части обновлений ранее записанная миграция оставляла несогласованные внешние ключи.
- Browser jobs заранее собирали dev-образ с UID/GID по умолчанию. После запуска этого образа пользователь контейнера не мог обновить generated Codeception actors в checkout. PHPUnit по умолчанию размещал cache рядом с исполняемым файлом в vendor.
- После консолидации Activity, Media и Storage в компонентах остались жёстко заданные параметры шрифта и движения, а также ссылки на отсутствующие CSS tokens.
- Доступное имя кнопки палитры в коммерческой оболочке расходилось с видимым текстом. Отдельный Commercial также обращался к Core за оформлением.
- Общий Dropzone в документах ученика потерял метку отмены активной передачи. Browser flow не дошёл до вызова abort и истёк по времени.
- На сервере доступ к вложению при пересылке определялся наличием ссылки на исходное сообщение. Исправление связывает разрешение с фактическим вложением этого сообщения. Realtime авторизация канала Activity теперь использует политику движка, включая проверку контекста назначения.
- Генерируемый S3 env пропускал маскирование временных ключей в workflow. Сборка тестового образа Commercial сохраняла Composer token в слое окружения. Токен теперь доступен только шагу установки зависимостей через BuildKit.
- Корневой `.gitignore` скрывал шаблон `.env.prod.example`. Ссылки открывались в локальном дереве и не проходили проверку в чистом checkout.
- Для Typing и Logic с домашним заданием интерфейс брал ID общего упражнения, хотя назначение закрепляет конкретную версию другой записи. Канонический старт также применял лимит версии без учёта лимита домашнего задания.
- На ширине 1024 px строка поиска занимала место области навигации в панели Core. На этой ширине остаётся ссылка на поиск, а текстовый ввод появляется на широких экранах.
- В чате поздний ответ со списком сообщений мог затереть только что отправленный ответ. При загрузке истории сохраняются новые подтверждённые и ожидающие отправки сообщения, а устаревший ответ для другой комнаты отбрасывается.
- Ответы назначения активности и списка достижений пропускали поля, которые требовал клиент Education. Для Typing клиент также применял фиксированные настройки упражнения к фактической длительности завершённой попытки. Ответы и проверки формата приведены к контрактам.

## 4. Implementation

| Подсистема | Изменения |
| --- | --- |
| Core и Commercial | Совместимые lock-файлы и обязательные Composer Audit. Commercial получает явную конфигурацию оформления для автономной сборки. |
| Database | Единый план миграций общих и опциональных схем с сохранением ранее опубликованных SQL и записей истории. |
| Activity и Education | Общая проверка политики и прав назначения, восстановление жизненного цикла попыток, привязка Runner к Activity из назначения и учёт лимита попыток домашнего задания. |
| Privacy | Регистрация провайдеров установленной схемы, экспорт Workspace и собственных данных пользователя из канонического Chat. |
| Chat, Realtime, Notifications | Изоляция пересылки вложений и разрешения канала Activity. Прежние сценарии уведомлений и доставки остаются в матрице проверок. |
| Storage, Media | Видимая отмена передачи в документах ученика и сохранение серверной проверки abort. Компоненты Media используют общие токены. |
| Frontend | Исправление имён кнопок, токенов и сценариев, использующих канонические Activity API. |
| Docker и GitHub Actions | Единая подготовка тестовой схемы, права checkout, перенос cache и JUnit, изолированные проекты, маскирование временных ключей и проверка восстановления резервных копий. |
| Windows | Исходные Windows задачи входят в обязательную матрицу. |
| Documentation | Каталог и DBML из PostgreSQL, справочники, 24 операции Activity в OpenAPI, действующий маршрут скачивания для родителя и условия выпуска. |

## 5. File changes

Кандидат `452fa4fa1c6356e252799b728c94c6423d0a264a` включает 191 изменённых, 13 новых и 5 удалённых файлов относительно baseline. Локальное дополнение `DOCKER_MAINTENANCE.md`, которое было в рабочем дереве до начала восстановления, сохранено отдельным коммитом.

## 6. Verification

Результаты команд и происхождение каждого доказательства указаны в [evidence JSON](platform19-r-evidence.json).

| Среда | Наблюдение |
| --- | --- |
| Composer 2.11.2, PHP 8.3 | Проверка метаданных, установка из lock, требования платформы и audit прошли для обоих приложений. В audit по этим lock-файлам 0 advisories и 0 abandoned packages. |
| Windows, SDK .NET 10.0.404 | Сборка Agent и 66 тестов прошли. Аудит восстановленных пакетов не нашёл advisories. Сборка x64 DLL прошла с локальным toolset v145. Профиль CI использует v143. |
| Windows PowerShell | Синтаксис 36 скриптов и проверка проектного архива прошли. |
| Frontend, Node 26 | 640 Vitest в 134 файлах, 20 Node contract tests, 2 теста evidence и 15 E2E guard probes прошли. В локальной проверке axe пять комбинаций страницы, темы и размера экрана прошли без нарушений. |
| Frontend, production build и Chromium | Матрица типографики прошла 68 маршрутов и 552 состояния с 13 426 проверками текста и измерением трёх локальных шрифтов. Отдельные браузерные проверки подтвердили адаптивность, доступность, настройки и административные сценарии. |
| Frontend, локальные проверки `68bf4ec6` | На production preview `/admin/settings` при 1024 × 768 px прошёл правило axe `target-size`. Панель действий не перекрывает навигацию, ссылка поиска остаётся доступной. Два теста `UniversalMessenger` и проверка TypeScript прошли. |
| Frontend, локальные проверки `452fa4fa` | TypeScript и пять проверок контракта результата Typing прошли. Клиент принимает фактические длительности 1, 15 и 75 секунд и отклоняет отрицательные и дробные значения. |
| Core и Education, изолированный Docker | Набор Education, Foundation, Storage02 и Classroom завершился с кодом 0. Пройдены 216 тестов и 4634 assertions. Один тест на ручную проверку результатов сообщил предупреждение из-за отсутствующего поля `prevPct` в заглушке SQL. |
| Изолированный PostgreSQL 18 | Чистый Core, полный Education, конкурентный повтор и обновление исторических данных прошли. Doctrine применила 43 миграции Commercial. |
| Изолированный Compose, `platform19r-restore` | Штатный архив Core с Education прошёл проверку манифеста и SHA-256, затем восстановился в новую тестовую базу. |
| Документация | Каталоги 10 контуров, 12 диаграмм DBML, справочники, локальные ссылки и Pyright прошли. |

## 7. CI matrix

Столбец baseline относится к SHA `085fabbcb3bd0cc85d9366bfb319de24d245c629`, run 46028330645, attempt 1. Результаты кандидата относятся к SHA `452fa4fa1c6356e252799b728c94c6423d0a264a`, [запуск 46359736258, попытка 1](https://github.com/YCleffo/Platform/actions/runs/46359736258).

| Задача | Baseline | Кандидат |
| --- | --- | --- |
| Core fast feedback | FAIL — Validate, install and audit locked dependencies | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965147) |
| Windows Agent | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965382) |
| Redis image security | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965420) |
| Windows tools | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965233) |
| CI configuration | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965182) |
| Frontend quality | FAIL — Verify shared style variables and animation timings | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965510) |
| Core quality and tests | FAIL — Verify Composer Platform and Security | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965099) |
| Core account browser E2E | FAIL — Verify own and representative privacy request lifecycle | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965272) |
| Commercial fast feedback | FAIL — Validate, install and audit locked dependencies | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651964854) |
| Education FRONTEND_07 | FAIL — Verify FRONTEND_07 browser release scenarios and evidence | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965201) |
| Core ↔ Commercial E2E | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965269) |
| Commercial quality and tests | FAIL — Validate and install locked dependencies | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965050) |
| Database and documentation | FAIL — Verify migration-bound metadata and generated references | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965374) |
| Commercial workspace and access E2E | FAIL — Run browser account workspace flow | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965364) |
| Education roles and storage E2E | FAIL — Install Education and verify its PostgreSQL workflows | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965417) |
| Commercial billing and operators E2E | FAIL — Verify two real operators, MFA, finance and privacy evidence | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965472) |
| Billing renewal and recovery | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965268) |
| Mailpit image security | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965325) |
| PostgreSQL image security | PASS | [PASS](https://github.com/YCleffo/Platform/actions/runs/46359736258/job/141651965118) |

## 8. Database safety

Проверки выполняются на изолированных PostgreSQL с тестовыми именами, отдельными контейнерами и сетями. Рабочая БД сохраняет исходное состояние. Гейт backup restore использует временное хранилище и отдельную тестовую базу восстановления.

После локальной проверки удалены 9 тестовых контейнеров, 5 тестовых томов и 6 тестовых образов Platform. Проверка после очистки подтвердила, что рабочие контейнеры Platform продолжили работу, а четыре рабочих тома PostgreSQL, Commercial PostgreSQL, Redis и SeaweedFS остались подключены. Общий кэш Docker сохранён в соответствии с уточнением об очистке только тестовых ресурсов.

## 9. Remaining blockers

Открытых блокеров по матрице PLATFORM_19_R нет. В [инвентаризации API](FRONTEND_07_API_COVERAGE.md) отдельно учтён долг по описанию действующих маршрутов Core. Итоговая продуктовая и промышленная приёмка входят в этапы PLATFORM_20 и PLATFORM_21.

## 10. Roadmap

| Этап | Состояние |
| --- | --- |
| PLATFORM_08–12 | Общие медиа, коммуникации, Activity и Workspace реализованы. История проверок хранится в [PLATFORM_08](PLATFORM_08_ACCEPTANCE.md), [PLATFORM_09_R2](PLATFORM_09_R2_ACCEPTANCE.md), [PLATFORM_10](PLATFORM_10_ACCEPTANCE.md), [PLATFORM_11](PLATFORM_11_ACCEPTANCE.md) и [PLATFORM_12](PLATFORM_12_ACCEPTANCE.md). |
| PLATFORM_13–15 | Реализованы конструктор, Runner, результаты Assessments, Typing Arena и общие интерфейсы Media. [Конструктор](PLATFORM_13_A_ACCEPTANCE.md) · [Runner](PLATFORM_13_B_ACCEPTANCE.md) · [Результаты](PLATFORM_13_C_ACCEPTANCE.md) · [Typing](PLATFORM_14_ACCEPTANCE.md) · [Media](PLATFORM_15_A_ACCEPTANCE.md) · [Навигация](PLATFORM_15_B_ACCEPTANCE.md). |
| PLATFORM_16–18 | Сохранены реализованные кабинеты и их историческая приёмка. [Преподаватель](PLATFORM_16_A_ACCEPTANCE.md) · [Родитель](PLATFORM_16_C_ACCEPTANCE.md) · [PLATFORM_17](PLATFORM_17_ACCEPTANCE.md) · [PLATFORM_18](PLATFORM_18_ACCEPTANCE.md). |
| PLATFORM_19_A | Консолидация Activity реализована. Исходный CI завершился с ошибкой. [Исторический отчёт](PLATFORM_19_A_ACCEPTANCE.md). |
| PLATFORM_19_B | Запланирована консолидация уведомлений. |
| PLATFORM_19_C | Запланировано завершение кабинета ученика. |
| PLATFORM_19_D | Запланирована очистка старых структур с проверкой исторических данных. |
| PLATFORM_20 | Запланирован итоговый продуктовый аудит. |
| PLATFORM_21 | Запланированы промышленная приёмка и развёртывание. |
