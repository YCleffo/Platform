# PLATFORM_19_B — Universal Notifications

Вердикт `PARTIAL`. Основные пути Education, Chat и персонального центра используют `notifications.items`. Прямой сценарий Core с отключённым Education проверен на отдельном PostgreSQL. Применение настроек доставки, отдельные источники событий и браузерная матрица остаются открытыми.

## Выполнение GATE 04–08

| Gate | Статус | Результат |
|---|---|---|
| 04 Backend | PASS | Персональный read state больше не обновляет `education.notifications`. Core без схемы Education создаёт, читает и отмечает уведомление. Старые Education API читают ту же каноническую запись. |
| 05 Producers | PARTIAL | Homework, Activity, достижения, семейные связи, расписание для родителей и Chat пишут через `NotificationsService`. Фоновые операции Workspace и Storage по-прежнему используют собственные доменные события и центр операций. Отдельные сценарии приглашений и расписания требуют проверки для всех получателей. |
| 06 Migration | PARTIAL | `education/026_reconcile_notifications.sql` проверяет перенос UUID, ключи событий, поля уведомления и обязательные ссылки. Чистый и исторический апгрейды проверены на синтетических данных. Снимок рабочей БД для проверки исторических данных не использовался. |
| 07 Frontend | PARTIAL | Core, преподаватель, ученик и родитель используют `NotificationsCenterView`. Есть адаптер родительского контекста, фильтры, группировка, read/archive и обновление из Realtime. Требуется полный browser-прогон всех ролей и ширин. |
| 08 Security, privacy and delivery | PARTIAL | Родительские записи исключены из общего канала, а родительский API перепроверяет актуальные права и processing blocks. Web Push сообщает об отсутствии доставки. Не замкнуты настройки in-app, realtime, browser и sound на всех производителях. Требуется повторное испытание удаления и выгрузки для смешанных исторических данных. |

## Производители и потребители

| Источник | События и аудитория | Потребитель |
|---|---|---|
| `PostgresHomeworkExtensions`, `ParentNotifications` | Публикация, дедлайн, сдача, возврат и проверка. Персональные записи направляются получателю задания или автору. Родительские события получают подтверждённые представители. | Канонический центр и адаптер `/api/education/parent/children/{studentId}/notifications`. |
| `ActivityEngineService`, `ActivityAwardNotifications`, `ParentNotifications` | Назначение, сдача, оценка, опубликованный результат и достижение. Событие о достижении основано на сохранённой записи. | Личный центр ученика или преподавателя и родительский адаптер. |
| `ParentFamily`, `ParentNotifications` | Подтверждение, приглашение, отзыв доступа и изменения, относящиеся к конкретному ученику. | Родительский центр. Lifecycle-проекция после отзыва содержит только тип и время, без данных ребёнка. |
| `ParentNotifications` | Изменения расписания для разрешённых представителей учащихся. | Родительский центр и дневник. |
| `ChatService`, Education и Parent compatibility routes | Сообщение для активных участников комнаты. Общий ключ `chat:message:{id}` и read cursor. | Общий центр допускает записи только для действующих участников. Ссылки ведут в мессенджер соответствующего кабинета. |
| Workspace | Получение персонального счётчика и последних записей. Read/archive через Actions ограничены тем же персональным контекстом. | Dashboard, команда уведомлений, личный центр. |
| Core Security | Обязательная почта проходит через `AccountSecurityNotifier` и Core Notification preferences. | Почтовый outbox. Этот канал работает независимо от in-app. |

Realtime отправляет изменение персонального списка без содержимого уведомления. Workspace, Education и Parent получают результат повторным чтением API. Education хранит доменные правила получателей. Для экспорта зарегистрирован канонический Workspace contributor. Исторический журнал Education остаётся источником сведений для миграций и очистки сохранённых копий.

## Проверки

| Команда или сценарий | Результат |
|---|---|
| `docker compose ... run --rm --no-deps -e POSTGRES_DB=platform20_notifications_core_test -e EDUCATION_ENABLED=0 db-migrate-test` | Exit 0. Создана отдельная схема Core и канонические схемы без Education. |
| `docker exec -e DB_NAME=platform20_notifications_core_test -e EDUCATION_ENABLED=0 platform20-local-test-backend-test php tests/e2e/notifications-core-only.php` | Exit 0. Guard подтвердил disposable runtime и отсутствие схемы Education. Проверены создание, получение, прочтение и счётчик в PostgreSQL. Фикстура откатывает записи. |
| `vendor/bin/phpunit --bootstrap tests/bootstrap.php --filter '(testIdempotencyReplaysExactResponsesWithoutDuplicateVersionsReviewsOrNotifications\|testParentNotificationsUseAnExplicitAudienceAndExcludeStudentPrivateEvents\|testNotificationsBulkGroupingDedupAndHonestPushStatus)' tests/Foundation` | Exit 0. 3 теста, 42 assertions. Проверены отсутствие новых исторических записей, повтор запроса, scoped parent read, запрет после processing block и отзыва, bulk read/archive, grouping и статус Push. |
| `npm --prefix apps/frontend run test -- src/modules/workspace/WorkspaceViews.spec.ts src/modules/education/parent/ParentViews.spec.ts src/modules/workspace/useOperationsCenter.spec.ts` | Exit 0. 3 файла, 17 тестов. Проверены общие операции, локализованная проекция для родителя, переключение контекста и поведение при исчезнувшем ресурсе. |
| `docker exec platform-education-local-backend-1 php /education-tools/verify-upgrade.php` | Exit 0. 12 проверок, включая перенос канонических UUID и обнаружение расхождений. |
| PostgreSQL сверка `platform20_notify_reconcile_test` | 2 исходные записи, 2 подтверждённых UUID, 0 пропусков, 0 потерь read state, 0 событий повторной рассылки. Dry-run проверил импорт одной записи и слияние read state одной записи. Повторный запуск дал 0 вставок и 0 обновлений. Созданный в тесте семантический конфликт UUID остановил транзакцию с exit 3 у `psql`. |

## Ограничения доставки

Push API сейчас поддерживает реестр подписок и отзыв. При отсутствующих ключах возвращается `not_configured`, при наличии ключей без sender возвращается `delivery_unavailable`. Просрочка подписки от внешнего провайдера и реальная доставка браузеру не проверены. Настройки продуктовой доставки сохраняются, но нужен завершённый общий механизм их применения. Канонические уведомления о фоновых операциях Workspace и Storage, доступ родителя к нескольким организациям и восстановление подписок Realtime относятся к оставшейся интеграционной приёмке.

Сводная браузерная матрица и ограничения выпуска приведены в `PLATFORM_20_E2E_MATRIX.md` и `PLATFORM_20_ACCEPTANCE.md`.
