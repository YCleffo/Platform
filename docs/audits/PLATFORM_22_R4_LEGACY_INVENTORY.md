# PLATFORM_22_R4 — инвентаризация Legacy Chat

| Область | Физически удалено или переведено |
| --- | --- |
| Education API | Удалены маршруты `/api/education/threads*`, `/api/education/student/threads*`, `/api/education/parent/children/{studentId}/threads*` и старые каталоги контактов чата. Удалены диспетчеризация в `EducationAction` и `ParentAction`, методы переписки в `EducationService`, `EducationStore`, `PostgresEducationStore` и `ParentReadService`. |
| ACL | Удалён `EducationChatBridge.php`. Отзыв членства при изменении доменной связи вызывает Chat Engine. Доменная политика контактов осталась в `EducationChatContextPolicy`. |
| Клиент | Удалены `MessagesView.vue`, `ThreadView.vue` и `StudentMessagesView.vue`. Удалена форма переписки из `CreateView.vue` и чат-методы, типы и проверки ответов из двух клиентов Education. Существующие адреса кабинетов открывают общий Messenger. |
| API Chat | Удалён дублирующий POST удаления сообщения. Клиент и сценарии используют DELETE с параметром `mode`. |
| Данные | Миграции `025a` и `028` сверяют и удаляют `education.threads`, `education.thread_members`, `education.messages`, `education.message_reactions` и `education.notifications`. До фиксации транзакции сохраняются исходные строки. Исторические миграции остаются в репозитории. |
| Приватность | Удалены SQL-обращения для выгрузки и обработки старых чат-таблиц. Канонический экспорт выполняет `ChatPrivacyContributor`. |
| Core и Commercial | Core использует Chat. Коммерческие outbox, входящие события и Symfony Messenger служат очередями приложения. Коммерческий кабинет открывает общий Messenger с авторизацией Core. |
| Тесты | Удалён интеграционный тест старого Education API. Сценарии ученика и родителя переведены на Chat Engine. Сверка исторических таблиц проверяется отдельным тестом обновления на изолированной PostgreSQL. |

[Приёмка R4](PLATFORM_22_R4_ACCEPTANCE.md)
