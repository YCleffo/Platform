# PLATFORM_21_R2 — матрица проверок

Обозначения exit и счётчики взяты из фактических локальных запусков. Артефакты лежат под runtime/platform21-r2 и в каталоге локальных скриншотов. [Пути, хеши и коды завершения](platform21-r2-evidence.json)

## Браузер и интеграция

| Набор | Результат | Покрытие |
| --- | --- | --- |
| Core Auth | PASS · exit 0 | 13 сценариев. Реальные HTTP, Chromium, Mailpit и локальные поставщики OIDC. Дополнительно 20 публичных состояний на ширине 320, 393, 768 и 1440 px с axe A/AA и проверкой переполнения. |
| Core Credentials | PASS · exit 0 | 100 запросов при конкуренции 20, p95 335 мс, 0 ошибок. MFA, ключи и passkeys с виртуальным аутентификатором. |
| Core Privacy и Privacy Operator | PASS · exit 0 в обоих | Учетные записи, процедуры Privacy и ограниченный операторский контекст. |
| Workspace | PASS · exit 0 | 22 сценария и успешное удаление созданной тестовой фикстуры. |
| Education Teacher, Student, Parent, Device, Classroom, Storage | PASS · exit 0 в каждом | Отдельные браузерные прогоны соответствующих ролей и функций. |
| Education общий | PASS · exit 0 | Базовые учебные цепочки, переключение модуля и актуальность контекста. |
| 16_A Teacher и 16_C Parent | PASS · exit 0 в обоих | Действующие расширенные сценарии кабинетов. |
| PLATFORM_09_R2 | PASS · exit 0 | 5/5, домашнее задание и оценка, голос и видео, проверка ACL медиа, конкурентное сохранение и истечение срока. |
| PLATFORM_11 | PASS · exit 0 | 6/6, Activity Studio, пять плагинов, Messenger и восстановление WebSocket. 40 параллельных записей, 0 ошибок, p95 759,08 мс. |
| Activity Runner | PASS · exit 0 | 11 проверок, сохранение, лимит попыток и истечение таймера. |
| Realtime и Messenger | PASS · exit 0 в обоих | Realtime 3/3, два браузера и настоящий WebSocket. PLATFORM_15_B_E2E_PASS для Messenger. |
| Commercial Paid Billing | PASS · exit 0 | 6 разделов, реальные API, SQL, Mailpit и тестовый шлюз платежей. |
| Commercial Operators | PASS · exit 0 | 5 разделов, два отдельных оператора с MFA. |
| Commercial Periodic Billing | PASS · exit 0 | 3/3. Понижение тарифа на границе, повтор оплаты после отказа, истечение grace и позднее проведение платежа. Планировщик, PHP и PostgreSQL работали с общим тестовым временем, Chromium использовал свой обычный ход времени. В логе сохранены HTTP 401 и 502 тестового контура. |
| Web Push | PARTIAL | Очередь, предпочтения и ACL проверены на PostgreSQL. Приём уведомления через внешний Push endpoint отсутствует. |
| Реальный YooKassa | BLOCKED_ENVIRONMENT | В распоряжении есть изолированный тестовый шлюз. |
| Windows Credential Provider VM Logon | BLOCKED_ENVIRONMENT | Доступ к Hyper-V для VM-приёмки отсутствует. |

## Backend, frontend и Windows

| Проверка | Результат | Тесты / assertions |
| --- | --- | --- |
| Core-only Codeception Unit | PASS · exit 0 | 393 / 12 821 |
| Core-only Codeception Console | PASS · exit 0 | 2 / 9 |
| Core-only Codeception Functional | PASS · exit 0 | 94 / 933 |
| Core-only Codeception API | PASS · exit 0 | 75 / 776 |
| Notifications Core-only | PASS · exit 0 | Отдельный smoke на базе без схемы Education |
| Foundation | PASS · exit 0 | 156 / 3 293 |
| Education | PASS · exit 0 | 17 / 276 |
| Storage02 | PASS · exit 0 | 17 / 380 |
| Classroom | PASS · exit 0 | 30 / 807 |
| Commercial PHPUnit и PHPStan | PASS · exit 0 в обоих | 470 / 5 045. PHPStan подтверждён после регистрации команд обработки сигнала Symfony. |
| Core ↔ Commercial | PASS · exit 0 | 8 / 331. HTTP и tenant runtime, оплаченные и бесплатные смены тарифа, продление, рестарт и отключённое автопродление. |
| Backend Psalm и PHP CS Fixer | PASS · exit 0 в обоих | Psalm после исправления типов и обновления изолированной копии |
| Backend Composer validate и audit | PASS · exit 0 в обоих | Проверены manifest и lockfile |
| npm ci, lint, typecheck, build, формат, токены, стили, иконки и i18n | PASS · exit 0 в каждом | Повторный frontend build и audit после исправления lockfile |
| Frontend Vitest | PASS · exit 0 | 646 тестов / 134 файла |
| Windows Managed Release | PASS · exit 0 | Сборка и 69 проверок в трёх наборах |
| Windows IPC и Agent HTTP/S3 | PASS · exit 0 в обоих | Named pipe, 6 фаз HTTP/S3, 70,7 с |
| Windows Credential Provider v143 | BLOCKED_ENVIRONMENT · exit 1 | MSB8020, отсутствует штатный toolset |
| Windows Credential Provider v145 | PASS · exit 0 | Сборка с явно выбранным установленным toolset |
| Миграции и DBML, Education и Notifications | PASS · exit 0 | Экспорт из тестовой PostgreSQL, 59 и 5 таблиц соответственно |
| Штатный PostgreSQL drill | PASS · exit 0 | Архив, manifest, отдельная база восстановления |
| Совместное восстановление PostgreSQL и S3 | PASS · exit 0 | 11 объектов в новом хранилище с полной проверкой SHA-256. Владелец скачал файл из восстановленного S3, другой ученик получил 404, потерянных ссылок на текущие версии нет. |
| Production smoke Core и Commercial | PASS · exit 0 в обоих | Собраны штатные production-стадии. HTTP live и ready подтверждены без монтирования checkout. Фоновые процессы проверяются отдельно. |
| Commercial worker readiness | PASS · exit 0 | HTTP ready вернул 503 при остановленных worker, затем 200 с heartbeat реального планировщика и outbox. |
| Генераторы документации и ссылки | PASS · exit 0 | Сверка покрытия, справочника схем, ссылок и OpenAPI/Commercial lint |

Внешние провайдеры, нативный вход Windows, текущий CI, полная приёмка UI, долговременная нагрузка и согласованный production restore входят в условия завершения. [Матрица функций](PLATFORM_21_R2_FEATURE_MATRIX.md)
