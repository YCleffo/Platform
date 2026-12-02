# PLATFORM_20 — консолидация и локальная приёмка

## 1. Вердикт

**`PLATFORM_20_PARTIAL`**. База рабочего дерева `d042e0fecdb91f6168f204268205c18c1c4c9fef`. Изменения остаются в рабочем дереве. CI кандидата `NOT_RUN`.

| Этап | Статус | Отчёт |
|---|---|---|
| PLATFORM_19_B | PARTIAL | [Notifications](PLATFORM_19_B_ACCEPTANCE.md) |
| PLATFORM_19_C | PARTIAL | [Кабинет ученика](PLATFORM_19_C_ACCEPTANCE.md) |
| PLATFORM_19_D | PARTIAL | [Историческая совместимость](PLATFORM_19_D_ACCEPTANCE.md) |
| PLATFORM_20 | PARTIAL | [Матрица функций](PLATFORM_20_FEATURE_MATRIX.md) |

## 2. GATE MATRIX

| GATE | Status | Изменение | Доказательство |
|---|---|---|---|
| 01 | PASS | Git baseline, владельцы модулей и исходные ограничения | База SHA и [инвентарь](PLATFORM_20_LEGACY_INVENTORY.md) |
| 02 | PARTIAL | Отдельные Compose volumes/network для именованных проектов, Core и Commercial, S3 и Mailpit на изолированном стеке | Health 200 и role gates, чистый автономный Education launcher потребовал дополнительного восстановления |
| 03 | PARTIAL | Core сохраняет Notifications без схемы Education, доменные адаптеры сохранены | Core-only PostgreSQL и [инвентарь](PLATFORM_20_LEGACY_INVENTORY.md) |
| 04 | PASS | Убрана зависимость read state от `education.notifications` | Core-only create/list/mark-read |
| 05 | PARTIAL | Домашняя работа, достижения и семья используют канонический журнал | PostgreSQL producer replay, ограничения полной матрицы событий в отчёте Notifications |
| 06 | PASS | Аддитивная `education/026_reconcile_notifications.sql` с контролем UUID, event key, семантики и ссылок | Dry run и commit, идемпотентный repeat, конфликт отклонён |
| 07 | PARTIAL | Общий центр для персонального и детского inbox с сохранением маршрутов | Адресные Vitest и [E2E](PLATFORM_20_E2E_MATRIX.md) |
| 08 | PARTIAL | Канонический Privacy, scoped guardian API, честный Web Push status | Parent ACL/Privacy тесты, доставка Push отсутствует |
| 09 | PASS | Инвентарь маршрутов Student и владельцев данных | [Матрица функций](PLATFORM_20_FEATURE_MATRIX.md) |
| 10 | PARTIAL | Строгая Workspace-проекция Student | Контракт, PHP тесты, локальное browser evidence |
| 11 | PARTIAL | Уточнён review ACL и публикация в выдаче, событиях и результатах | Activity/Foundation, историческая запись оценки требует сверки |
| 12 | PARTIAL | Typing и Logic используют текущий Activity; содержатся реальные метрики и история | Education/student browser и Foundation, дополнительные плагины не покрыты полноценно |
| 13 | PARTIAL | Последняя принятая проверка урока проецируется в журнал и читается представителем | Учебный E2E и API контракт |
| 14 | PARTIAL | Сохранены Universal Messenger и частный Student Storage, ограничены маршруты и heartbeat | [Матрица E2E](PLATFORM_20_E2E_MATRIX.md) |
| 15 | PARTIAL | Смена сессии и организации очищает Workspace; проверки ролей и context | Vitest и browser paths, полный набор viewport и auth не закрыт |
| 16 | PASS | Инвентарь исторического Activity/Chat/Notifications и Privacy consumers | [Инвентарь](PLATFORM_20_LEGACY_INVENTORY.md) |
| 17 | PARTIAL | `reconcile-history.sql` проверяет 11 проекций | 12 проверок по синтетической истории, повтору и частичному переносу. Рабочая история и её резервная копия вне прогона |
| 18 | PARTIAL | Убраны живые legacy-записи Notifications, сохранены полезные адаптеры | Поиск SQL consumers и адресные тесты |
| 19 | PARTIAL | Общий UI уведомлений, очистка browser store и корректировка Workspace Search | Vitest и статическая проверка; полный инвентарь дублирования остаётся открытым |
| 20 | PARTIAL | Проверены границы Core membership, access и права PG в изолированном контуре | Codeception и browser evidence |
| 21 | PARTIAL | Проверены миграции, API health и права Commercial | PHPUnit и browser evidence, внешние платежи исключены |
| 22 | PARTIAL | Покрыт связанный учебный путь и изменённые Parent notifications | [Матрица E2E](PLATFORM_20_E2E_MATRIX.md) |
| 23 | PARTIAL | Исправлены фильтрация, пагинация и ACL поиска, сброс Operations Center | PostgreSQL 1/22 и Workspace Vitest 12/12 |
| 24 | PARTIAL | Docker SIGTERM завершает процессы Realtime и фоновых очередей | Локальный Realtime и health, полная приёмка WebSocket остаётся открытой |
| 25 | PARTIAL | Строгая изоляция Windows HTTP harness, исправлен экспорт имени DLL | 66 managed tests и native IPC, доступный v145 build; v143/VM не подтверждены |
| 26 | PARTIAL | Текущая дизайн-система сохранена, обновлены локализация и управление страницами поиска | Frontend quality/build, результаты проверки UX в evidence |
| 27 | PARTIAL | Статические исправления ACL и контракты Workspace/Notifications/Education | [Security and ACL](PLATFORM_20_SECURITY_AND_ACL.md) |
| 28 | PARTIAL | Проверка миграций, отката, PostgreSQL roles и двух восстановлений | [Evidence](platform20-evidence.json), согласованное восстановление БД и S3 отдельно |
| 29 | PARTIAL | Локальные suites и адресные повторные проверки | [Evidence](platform20-evidence.json), в таблице отдельно учтены непройденные и отсутствующие команды |
| 30 | PARTIAL | Матрицы, отчёты, OpenAPI и конкретные границы готовности | Текущий документ и [evidence](platform20-evidence.json) |

## 3. Первопричины

- Читательские состояния Education и Notifications поддерживались параллельно. Платформенное обновление зависело от опциональной схемы Education.
- Workspace перечислял организации через прямой SQL и обходил каноническую проверку ресурсного ограничения. Старые ответы Operations Center переживали смену организации.
- Activity использовал часть путей чтения и проверки совместно. Результаты попадали в учебный журнал до их публикации, а проверка связанной домашней работы жила отдельно от журнала занятия.
- Физические имена Compose не зависели от выбранного проекта. Длительные процессы требовали согласованной обработки SIGTERM.

## 4. Реализация

| Подсистема | Изменение |
|---|---|
| Notifications | Канонические личные и детские записи, согласованное состояние чтения в Chat, общий интерфейс и отдельный маршрут с проверкой связи с ребёнком |
| Education | Стартовый экран ученика получает учебные данные из Workspace, принятая проверка домашней работы отображается в журнале преподавателя и представителя |
| Activity | Право проверки отделено от права чтения. Истёкшая попытка оценивает сохранённый ответ и учитывает политику публикации закреплённой версии |
| Workspace | Поиск учитывает доступ к организации и ресурсу. Смена контекста очищает состояние операций |
| Runtime | Compose изолирует имена ресурсов тестовых проектов. Очереди и Realtime корректно принимают SIGTERM. Мутирующие E2E требуют проверенный одноразовый контур |

## 5. Legacy cleanup

Старые Education notification endpoints сохранены как совместимые проекции. Удалён дублирующий клиент уведомлений Homework. Исторические SQL-таблицы участвуют в точном импорте, сверке и работе Privacy. [Инвентарь](PLATFORM_20_LEGACY_INVENTORY.md)

После тестов удалены 32 контейнера, 9 томов, 6 сетей, 9 тегов образов, 14 записей о сборках и 13 записей кэша BuildKit трёх тестовых контуров Platform. При повторной проверке все 13 рабочих контейнеров `platform` и 5 контейнеров `svidanie` продолжали работать с прежними идентификаторами. Очистка BuildKit применялась к отдельным подтверждённым записям тестовых сборок. [Перечень удалённых ресурсов](platform20-evidence.json)

## 6. База данных

Миграция сохраняет существующие UUID, ключи событий, привязки организации и ребёнка, а также timestamps. Чтение согласуется монотонно, архивное состояние канонической записи сохраняется. Синтетический тест подтверждает повтор и откат при конфликте. [Notifications](PLATFORM_19_B_ACCEPTANCE.md)

## 7. Результаты проверок

На свежей базе прошли браузерные Student, Teacher, Parent, общий сценарий Education с переключением модуля и 11 сценариев Activity Runner. Cross-plane прошёл 8 тестов и 331 проверку. Итоговый frontend прогон прошёл 642 теста. Commercial Unit и Integration прошли 470 тестов и 5 045 проверок. Linux Psalm завершился без ошибок после запуска в одном потоке. [Команды и коды завершения](platform20-evidence.json) · [Матрица E2E](PLATFORM_20_E2E_MATRIX.md)

Education, Foundation и Storage02 на общей свежей тестовой базе прошли соответственно 16, 154 и 17 тестов. На базе без схемы Education с origin для WebAuthn-фикстуры Core Functional прошёл 94 теста и 933 проверки, Core API — 75 тестов и 776 проверок. [Команды и коды завершения](platform20-evidence.json)

## 8. CI

Исторический прогон `46359736258` прошёл на SHA `452fa4fa1c6356e252799b728c94c6423d0a264a`. Все 19 задач текущего кандидата имеют статус `NOT_RUN`.

| Проверки CI | Задачи |
|---|---|
| Конфигурация и зависимости | CI configuration, Frontend quality, Database and documentation |
| Core | Core fast feedback, Core quality and tests, Core account browser E2E |
| Commercial | Commercial fast feedback, Commercial quality and tests, Commercial workspace and access E2E, Commercial billing and operators E2E, Billing renewal and recovery |
| Education и межконтурные проверки | Education FRONTEND_07, Education roles and storage E2E, Core ↔ Commercial E2E |
| Windows | Windows Agent, Windows tools |
| Образы | PostgreSQL image security, Redis image security, Mailpit image security |

## 9. Безопасность

Workspace проверяет доступ через Core membership, права организации и ACL источника. Тесты подтверждают изоляцию родительского доступа по ребёнку, приватные файлы и отказ PostgreSQL при превышении разрешений роли. Границы статического сканирования и остаточные риски описаны в отдельном отчёте. [Security and ACL](PLATFORM_20_SECURITY_AND_ACL.md)

## 10. Изменённые файлы

| Подсистема | Значимые файлы |
|---|---|
| Notifications и исторический импорт | `apps/backend/src/Notifications/Application/NotificationsService.php`, `apps/backend/migrations/education/026_reconcile_notifications.sql`, `contracts/openapi/notifications.yaml` |
| Education и журнал | `EducationService.php`, `PostgresHomeworkStore.php`, `JournalView.vue`, `e2e-education-learning.mjs`, `contracts/openapi/education.yaml` |
| Activity и результат | `ActivityEngineService.php`, `EducationActivityDomainPolicy.php`, `EducationActivityJournalAdapter.php` |
| Workspace и ACL | `WorkspaceAccess.php`, `WorkspaceSearchService.php`, `GlobalSearchView.vue`, `useOperationsCenter.ts`, `contracts/openapi/workspace.yaml` |
| Изолированный runtime | `compose.yaml`, `compose.observability.yaml`, Core/Commercial `GracefulShutdown.php`, `apps/backend/tests/Classroom/http-launch.py` |
| Историческая сверка | `scripts/dev/education/reconcile-history.sql`, `scripts/dev/education/verify-upgrade.php` |
| Удалённый дубликат | `apps/frontend/src/modules/education/homework/notifications.ts` |

## 11. Открытые проверки

В браузерных Core Auth, Credentials и Privacy остаются непройденные проверки. В Commercial платный сценарий и сценарий оператора остановились на получении тестового токена из Mailpit. Workspace прошёл первые 11 сценариев, затем устаревший сценарий ожидал поле второго вопроса, пока интерфейс показывал первый. Windows Agent HTTP остановился по общему таймауту после трёх успешных сессий. Доставка Web Push не реализована. Историческая сверка подтверждена на синтетических данных, для проверки утверждённой рабочей копии потребуется отдельный контур. [Матрица E2E](PLATFORM_20_E2E_MATRIX.md)

## 12. Условия перехода к PLATFORM_21

Для перехода нужны зафиксированный кандидат, закрытие непройденных локальных проверок и зелёный CI точного SHA. Промышленная приёмка отдельно подтверждает нативный Windows VM Logon, внешний платёжный провайдер и SMTP, PITR, согласованное восстановление объектов, оповещения, эксплуатационные SLO и политику персональных данных. [Security and ACL](PLATFORM_20_SECURITY_AND_ACL.md)
