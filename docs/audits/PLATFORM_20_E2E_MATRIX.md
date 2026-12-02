# PLATFORM_20 — матрица сквозных проверок

Подробные результаты и коды завершения записываются в [platform20-evidence.json](platform20-evidence.json). Изолированный browser gate сверяет одноразовое доказательство одновременно по прямому Core API и через прокси frontend. Историческое доказательство зафиксировано в [приёмке PLATFORM_19_R](PLATFORM_19_R_ACCEPTANCE.md).

| Область | Сценарии | Программа проверки и результат |
|---|---|---|
| Учебная цепочка | Публикация → личное уведомление → черновик и частный файл → сдача → проверка → журнал → состояние ученика и представителя | `e2e-education-roles.mjs student`, `e2e-education-learning.mjs`. PASS на свежей базе |
| Teacher и Parent | Журнал, организация, несколько детей, переключение, локали и отзыв | `e2e-education-roles.mjs teacher/parent`. PASS на свежей базе |
| Education | Расписание, материалы, посещаемость, учебная программа, журнал, чат, профиль и переключение модуля | `e2e-education.mjs`. PASS после добавления доказательства изоляции во все вызовы фикстуры |
| Classroom и Storage | Привязка устройства, временный доступ, приватный S3 | Browser Device и загрузка и скачивание в Student прошли. Windows Agent HTTP прошёл восстановление файлов, смену ученика, подтверждённую загрузку и очистку, затем достиг общего таймаута на следующей фазе |
| Core | Активация, аутентификация, MFA, credentials, privacy, роли | Security и Profile PASS. Auth, Credentials и Privacy потребовали дополнительной проверки. Точные результаты по каждому набору в evidence |
| Commercial | Account, workspace, billing, paid provider wire, operators и продление | Нулевая стоимость, уведомления Mailpit и lifecycle подписки PASS. Отдельные результаты paid/operator и cross-plane в evidence |
| Activity, Chat, Realtime, Workspace | Исторические сквозные наборы PLATFORM_09–16, текущие foundation и browser suites | PLATFORM_10 Realtime, PLATFORM_13_B Activity Runner и PLATFORM_15_B Messenger прошли с реальным backend. Activity Runner подтвердил ровно одну сдачу и оценку ответа, сохранённого до истечения срока. Восемь исторических скриптов прошли проверку отказа без изолированного контура |
| Workspace PLATFORM_12 | Dashboard, смена организации, поиск, ACL, S3, корзина и отмена операций | SC-01–SC-11 PASS. SC-12 остановился на ожидании поля второго вопроса в пошаговом Activity Runner. Поздние сценарии текущего прогона остались без результата |

Подлинная Windows Logon VM и внешний платёжный провайдер требуют отдельной среды. Синтетические данные и исторический upgrade evidence вместе покрывают импорт уведомлений, а Windows протокол и named-pipe проверяются на Windows без установки Credential Provider.
