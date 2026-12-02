# PLATFORM_21_R2 — матрица функций

Статус относится к проверенному объёму в каждой строке. PASS подтверждён запуском, PARTIAL отмечает пробел в реализации или проверке, FAIL означает воспроизведённый сбой. NOT_RUN и BLOCKED_ENVIRONMENT указывают на отсутствие результата. [Матрица запусков](PLATFORM_21_R2_E2E_MATRIX.md)

| № | Направление | Владелец | Статус | Фактический результат и граница |
| --- | --- | --- | --- | --- |
| 00 | Порядок работы | Platform | PASS | Использованы отдельные Compose-проекты, адресные проверки и общий набор регрессии. |
| 01 | Восстановление контекста | Platform | PARTIAL | Сопоставлены рабочее дерево, история, маршруты, контракты, тесты и предшествующие отчёты. Полная инвентаризация каждой пользовательской кнопки требует дополнительной приёмки. |
| 02 | Архитектурная консолидация | Core и модули | PARTIAL | Проверен Core-only без Education. Education использует Activity, Chat, Notifications и Storage через платформенные границы. Исторические адаптеры действуют. |
| 03 | Auth, сессии, RBAC | Core | PASS | Браузерный Core Auth, Codeception Core-only и повтор защищённого маршрута при OAuth. |
| 04 | MFA, passkeys, Credentials | Core | PASS | 100 одновременных по партиям запросов при конкуренции 20. Проверены MFA, passkeys виртуальным аутентификатором и сценарии ключей. |
| 05 | Privacy | Core и Commercial | PASS | Изолированные Core Privacy и операторская проекция, акторы из фикстур, Mailpit и два локальных OIDC. |
| 06 | Кабинет преподавателя | Education | PASS | Базовый кабинет, действия преподавателя в Workspace и отдельный браузерный 16_A. |
| 07 | Кабинет ученика | Education | PASS | Браузерная цепочка активации, навигации, работы и опубликованных результатов на тестовых данных. |
| 08 | Кабинет родителя | Education | PASS | Education Parent и 16_C, отзыв связи, оценки после публикации и снятия. |
| 09 | Универсальный Activity Engine | Activity | PASS | Канонические попытки, сохранение, ревизия проверки, проекция и идемпотентность публикации проверены. |
| 10 | Assessment Constructor | Activity | PARTIAL | Создание, настройка и публикация через Workspace. Полная матрица всех типов вопросов и размеров viewport остаётся открытой. |
| 11 | Assessment Runner | Activity | PASS | Два шага, правильная попытка после перезагрузки, сдача и режим без опубликованного результата. |
| 12 | Homework, результаты и журнал | Education и Activity | PASS | Реальная связка ученик → преподаватель → журнал → родитель. Проверено восстановление предыдущей ручной оценки. |
| 13 | Typing, Logic и другие плагины | Activity | PASS | PLATFORM_11 проверил публикацию, назначение, открытие и выполнение в браузере, встроенные карточки Messenger и запись результата. |
| 14 | Messenger | Chat и Media | PARTIAL | Backend проверяет комнаты, участников, read-state и ограничения. Покрытие пользовательских ролей ограничено фактически пройденными браузерными сценариями. |
| 15 | WebSocket и Realtime | Realtime | PARTIAL | Регрессии устаревших билетов, контекстов и повторов закрыты. Длительная многопользовательская нагрузка остаётся открытой. |
| 16 | Универсальные уведомления | Notifications | PASS | Общий центр, уведомления родителя и отдельный сценарий Core-only без Education. |
| 17 | Настройки и Web Push | Notifications | PARTIAL | PostgreSQL очередь, настройки, браузерный service worker и отправитель реализованы. Внешний приём Push и единое применение всех каналов остаются открытыми. |
| 18 | Workspace и Dashboard | Workspace | PASS | 22 браузерных сценария. Ошибка необязательного провайдера изолируется. |
| 19 | Поиск | Workspace | PARTIAL | Проверены выдача и ACL на фикстурах Workspace, остаётся охват больших выборок и ранжирования по всей коллекции. |
| 20 | Trash и Operations | Workspace | PARTIAL | Workspace и Vitest покрывают основные операции и смену контекста. Полная матрица параллельных операций требует проверки. |
| 21 | Storage и Media | Storage и Media | PARTIAL | Storage02 17/380, Education Storage браузером, Agent HTTP/S3, согласованный restore 11 объектов. Полная приёмка производственных объёмов открыта. |
| 22 | Windows Agent | Device Management | PARTIAL | Release, 69 managed, IPC, реальный HTTP/S3. Штатный v143 и VM Logon требуют окружения. |
| 23 | Classroom и Device Management | Device Management | PASS | Classroom 30/807, браузерные Education Device и Classroom, HTTP сценарий. |
| 24 | Commercial и Billing | Commercial | PARTIAL | Paid, Operators, Periodic Billing и Core ↔ Commercial прошли. Для внешнего YooKassa использовался изолированный тестовый шлюз. |
| 25 | Ревизия UI | Frontend | PARTIAL | Сборка, локализация, токены, иконки, типы и проверенные кабинеты. Полная ручная матрица размеров, доступности и тем открыта. |
| 26 | Производительность Frontend | Frontend | PARTIAL | Сборка и проверенные интерактивные потоки. Длительные прикладные замеры и полная матрица метрик открыты. |
| 27 | Производительность Backend | Core и Device Management | PARTIAL | Credentials p95 335 мс, 40 записей Messenger p95 759,08 мс, Agent HTTP 70,7 с. Полноценный нагрузочный профиль платформы открыт. |
| 28 | PostgreSQL и миграции | Infrastructure | PARTIAL | Применены новые миграции и создан отдельный Core-only без Education. Живые схемы Education и Notifications экспортированы. Представительное полное обновление исторических данных открыто. |
| 29 | Legacy | Platform | PARTIAL | Устранена дублирующая проекция прогресса. Исторические таблицы и потребители перечислены в инвентаризации. |
| 30 | Мёртвый код и качество | Platform | PARTIAL | Удаление старого notification-клиента входит в совокупный diff до R2. PHP и frontend прошли статические проверки. Полный поиск по всем модулям не исчерпан. |
| 31 | Security и ACL | Platform | PARTIAL | Целевые негативные проверки, no cross-scope publish, изоляция сокетов, composer/npm audit. Полный security review незавершён. |
| 32 | Фоновые процессы | Infrastructure | PARTIAL | Реальные outbox, SMTP и планировщик. Commercial readiness проверяет 503 без рабочих процессов и 200 со свежим heartbeat. Гонки всех процессов не исчерпаны. |
| 33 | Docker и runtime | Infrastructure | PASS | Изолированные тестовые Compose, реальный HTTP Core и Commercial, сборка и live/ready production-образов без checkout. |
| 34 | Backup и Restore | Infrastructure | PARTIAL | Отдельный PostgreSQL drill и согласованный зашифрованный restore PostgreSQL/S3, 11 объектов, контроль ACL скачивания и отсутствие потерянных ссылок на текущие версии. Проверка PITR и рабочей копии открыта. |
| 35 | Observability | Infrastructure | PARTIAL | Проверены heartbeat Commercial outbox и результаты работающих процессов. Алерты, долговременные нагрузки и дашборды открыты. |
| 36 | CI/CD | Infrastructure | NOT_RUN | Нет CI на текущем кандидате. Зелёный базовый SHA относится к историческому прогону. |
| 37 | Полная регрессия | Platform | PARTIAL | Пройдены Core-only, Foundation, Education, Storage, frontend, Agent и браузерные наборы. Исключения перечислены в матрице. |
| 38 | Реальная приёмка | Platform | PARTIAL | Core Admin, Commercial Account, Operators, Teacher, Student и Parent проверялись на локальных сервисах. Не все пользовательские цепочки исчерпаны. |
| 39 | Документация | Platform | PASS | Отчёты R2, актуализированная архитектура, OpenAPI и живые схемы затронутых модулей. |
| 40 | Release Candidate | Platform | PARTIAL | Кандидат в локальном рабочем дереве. Публикация и проверка точного SHA не выполнялись. |
| 41 | Критерии закрытия | Platform | PARTIAL | Отдельные внешние среды, полный restore, регрессия и CI остаются открытыми. |
| 42 | Итоговый отчёт | Platform | PASS | Отчёт, реестр исправлений, матрицы, ACL и машиночитаемое evidence. |

[Отчёт приёмки](PLATFORM_21_R2_ACCEPTANCE.md) · [Legacy](PLATFORM_21_R2_LEGACY_INVENTORY.md) · [ACL](PLATFORM_21_R2_SECURITY_AND_ACL.md) · [Доказательства](platform21-r2-evidence.json)
