# Изолированный стенд Education

Русский · [English](README.en.md)

Стенд запускается с `compose.education-local.yaml` под именем `platform-education-local`. PostgreSQL, Redis и SeaweedFS работают в отдельных контейнерах. У PostgreSQL и SeaweedFS свои тома. Приложение получает только бакеты `education-local-test-storage` и `education-local-test-education`. Рабочая установка и операции нативного Windows Agent сюда не входят.

Используются образы `platform-backend:latest`, `postgres:18`, `redis:8-alpine` и закреплённый SeaweedFS. Сначала установите зависимости Composer в `apps/backend` и npm в `apps/frontend`, затем из корня:

```powershell
python scripts/dev/education-local.py start
```

Скрипт создаёт локальные ключи в игнорируемом `runtime/education-local`, не меняя существующие при повторе. Он ждёт инфраструктуру, создаёт бакеты и CORS, применяет миграции с проверкой имён в Core и контрольных сумм в модулях и удаляет одноразовые контейнеры. После проверки Core и Storage он заполняет учебные программы, задания и семейные связи. Повтор не сбрасывает сохранённые правки. Семейные привязки остаются неподтверждёнными до явного подтверждения.

Откройте локально `runtime/education-local/data/access.json` для входа преподавателя, коллеги или пользователя другой организации. Учётные данные ученика — в `curriculum.studentAccount`. Не публикуйте файл. В стенде есть две группы, четыре ученика, три преподавателя из двух организаций, программа с двумя разделами и четырьмя уроками, четыре занятия, посещаемость, результаты, закрытый материал, один активированный ученик и два макета устройств со статусом «не в сети». Макеты не подтверждают вход Windows.

Запустите Vite в отдельном окне PowerShell. Адреса Core и WebSocket должны вести на API учебного стенда. У этого стенда нет Commercial. Как и в CI, явное значение `VITE_COMMERCIAL_PROXY_TARGET` исключает отправку запросов на рабочий сервер Commercial.

```powershell
Set-Location C:\Platform\apps\frontend
$env:VITE_EDUCATION_ENABLED = '1'
$env:VITE_CORE_PROXY_TARGET = 'http://127.0.0.1:8088'
$env:VITE_REALTIME_PROXY_TARGET = 'ws://127.0.0.1:8088'
$env:VITE_COMMERCIAL_PROXY_TARGET = 'http://127.0.0.1:1'
npm run dev -- --host 127.0.0.1 --port 5178 --strictPort
```

Откройте [вход Education](http://127.0.0.1:5178/education/login). Войдите преподавателем, создайте группу, добавьте нового или существующего человека Core. Создайте программу, раздел и урок, назначьте программу группе и добавьте связанное занятие в расписание. После его начала отмечайте посещаемость, завершите занятие, сохраните отчёт и откройте прогресс группы и ученика. Коллега увидит только назначенную ему группу. Пользователь другой организации увидит пустой кабинет. Ученик входит отдельно и видит свой прогресс.

Бэкенд обращается к `http://seaweedfs-test:8333`, а подписанные ссылки для браузера ведут на `http://127.0.0.1:18338`. Не меняйте выданный URL. Для смены портов задайте целые `EDUCATION_LOCAL_API_PORT`, `EDUCATION_LOCAL_S3_PORT` или `EDUCATION_LOCAL_VITE_PORT` в `runtime/education-local/local.env` и перезапустите стенд. Обновите адрес прокси и порт в команде Vite. `/health/storage` сообщает безопасную причину сбоя S3. `/health/ready` проверяет зависимости сервера без S3.

## Проверки из корня

HTTP-сценарии проверяют изоляцию до создания фикстур и загрузки объектов.

```powershell
python scripts/dev/education/homework-api-smoke.py
python scripts/dev/education/parent-api-smoke.py
python scripts/dev/education/activity-api-smoke.py
python scripts/dev/storage02/backend-transfer-smoke.py
```

После успешного `homework-api-smoke.py` выполните из корня `npm --prefix apps/frontend run test -- src/modules/education/homework/liveContract.spec.ts`. Обе проверки должны пройти без пропусков. Они читают ответы из `runtime/education-local/smoke/homework-api-evidence.json`. Сценарий `test:e2e:education:student` передаёт свежие ответы напрямую из изолированного стенда и завершается ошибкой при пропуске проверки.

`python scripts/dev/storage02/backend-transfer-smoke.py --exercise-outage` перезапускает проверенный тестовый SeaweedFS и повторяет публикацию тех же байтов. Для CI используется отдельный S3 из `compose.ci.s3.yaml` со своими временными ключами. Старые генерируемые манифесты `runtime/storage02` не нужны.

```powershell
node scripts/dev/education-smoke.mjs
node scripts/dev/education-contract-smoke.mjs
docker exec platform-education-local-backend-1 php /education-tools/verify-upgrade.php
docker exec platform-education-local-backend-1 php vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/Foundation/CurriculumFoundationTest.php tests/Foundation/StudentPortalTest.php
```

Первые сценарии сверяют nonce реального API и прокси до записи через браузер. Сценарий обновления работает на новой исторической фикстуре и проверяет Activity, чаты, уведомления и состояние прочтения. Тесты PHPUnit откатывают свои записи.

На старом стенде `start` также сверяет SHA-256 из `public.education_local_migrations` с исходными SQL-файлами Core. Имена и время применения сохраняются в общем журнале. [Правила удаления дубликата](../../../docs/operations/SAFE_DATABASE_UPGRADE.md#вывод-из-эксплуатации-неиспользуемых-таблиц) применяются и к стендам, где уже есть оба журнала. В случае ошибки сохраните том и проверьте версию файлов и обе истории. Не исправляйте контрольные суммы вручную.

Для сверки после обновления выполните [reconcile-history.sql](reconcile-history.sql) через подключение к Education только на чтение. Запрос сравнивает шесть видов исторических записей с Activity. Это тесты, их версии и попытки, назначения, попытки активностей и банк вопросов. Отдельно проверьте пропуски и различия. Изменения в Activity после переноса могут быть штатными. Результат содержит только количества по видам записей.

[verify-upgrade.php](verify-upgrade.php) до миграции `028` сохраняет пять временных снимков переписки и уведомлений. После обновления и повторного запуска он выполняет обе сверки. [reconcile-messaging-fixture.sql](reconcile-messaging-fixture.sql) читает временные таблицы только в этом соединении. Миграция удаляет исходные таблицы Education после переноса в Chat и Notifications.

Результаты сценариев находятся в игнорируемом `runtime/education-local/smoke`. Проверяются четыре ширины, две темы, настоящий вход, учебные операции, закрытые файлы и изоляция ученика. Это не полный набор E2E. `--baseline` использует отдельно экспортированный фронтенд Git HEAD на 5179 с тем же API и зависимостями. Исходники не заменяются. Сравнивается готовность содержимого «Сегодня», не время открытия оболочки календаря.

```powershell
python scripts/dev/education-local.py seed
python scripts/dev/education-local.py status
python scripts/dev/education-local.py stop
```

`seed` не сбрасывает правки. `stop` сохраняет контейнеры, файлы и тома.

## Проверки родительского доступа

```powershell
docker exec platform-education-local-backend-1 php vendor/bin/phpunit --no-configuration --bootstrap tests/bootstrap.php tests/Foundation/ParentAccessTest.php
php apps/backend/vendor/bin/phpunit --no-configuration --bootstrap apps/backend/tests/bootstrap.php apps/backend/tests/Foundation/ParentContractTest.php
python scripts/dev/education/parent-api-smoke.py
docker exec platform-education-local-backend-1 php /education-tools/parent-lock-smoke.php
node scripts/dev/education/parent-contract-smoke.mjs
```

Локальный контрактный тест запускайте из корня, поскольку он читает `contracts/` вне монтирования бэкенда. HTTP-сценарий сохраняет тестовый логин только в игнорируемом `runtime/education05/local-parent-access.json`. Проверка конкурентного отзыва восстанавливает тестовую семейную связь. Эти команды не запускают браузер и полный E2E. После явного удаления одноразового тестового тома `start` заново создаёт данные. HTTP-сценарий заменяет старые тестовые учётные данные.

[Отдельная проверка Windows Agent и входа в ВМ](../../../apps/agent/VM_DEPLOYMENT.md). Сборка и тестовый адаптер не подтверждают нативный вход.
