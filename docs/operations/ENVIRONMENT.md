# Конфигурация и секреты

Русский · [English](ENVIRONMENT.en.md)

Корневой `.env` хранит локальную конфигурацию и исключён из Git и проектного архива. Для `scripts/init-env.ps1` используйте формат `NAME=value` без пробелов вокруг знака равенства, по одной переменной на строку. Скрипт генерирует отсутствующие секреты и ограничивает доступ к файлу текущим пользователем Windows и SYSTEM.

При повторном запуске скрипт собирает файл по `.env.example`. Он сохраняет заполненные значения, но заново задаёт `DB_USER` и `DB_PASSWORD` из `CORE_RUNTIME_ROLE` и `CORE_RUNTIME_PASSWORD`, устанавливает `BACKUP_ENABLED=false` и пропускает дополнительные переменные с префиксами `CONTROL_TEST_` и `POSTGRES_TEST_`. Для пустых полей применяется значение шаблона. При автономном запуске Core задайте пустой `WORKSPACE_IDENTITY_ORIGIN` после подготовки файла.

Для staging и production используйте шаблон [.env.prod.example](../../.env.prod.example) вместе с переопределением [compose.prod.yaml](../../compose.prod.yaml) (неизменяемые `prod`/`app` образы, `APP_DEBUG=0`, отключённый Mailpit, снятые host-порты БД/Redis, Redis с обязательным паролем и ограничения CPU/RAM/pids) и примером обратного прокси [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) с HSTS, CSP и лимитами тела. Не переносите development-ключи, `TRUSTED_PROXIES=""` или `LOCAL_MAIL_ENABLED=true` в промышленное окружение.

| Параметры | Назначение |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT`, `REALTIME_PORT` | Локальные порты Core, Commercial и Realtime. По умолчанию используются `8080`, `8090`, `8084`. Vite берёт первые два из корневого `.env`. Запросы `/ws` идут через Core к `backend-realtime:8084` внутри Docker |
| `WORKSPACE_IDENTITY_ORIGIN` | Адрес доверенного сервера Commercial для Core API и Realtime. Укажите HTTPS-источник без пути, например `https://accounts.example.org`. Пустое значение отключает обмен при автономной работе Core. Локальный Compose использует `http://control-plane:8000`, изолированные тесты используют `http://control-plane-test:8000`. В браузере `/api/control` и `/api/auth` должны быть на одном источнике |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Две независимые базы; значения PASSWORD — пароли существующих ролей PostgreSQL |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Явная конфигурация подключения Core вне Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | Redis runtime; в production пароль обязателен, сервис не публикуется в интернет |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Независимые секреты Symfony и токенов Commercial |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Хеширование идентификаторов и отпечатков Core |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Отдельные ключи XChaCha20-Poly1305, base64 от 32 случайных байтов |
| OAuth, SMTP, YooKassa | Реальные значения выдаёт соответствующий провайдер; генератор их не подменяет |
| `CONTROL_YOOKASSA_WEBHOOK_IPS` | Необязательный CIDR-список источников уведомлений YooKassa; пустое значение оставляет только ограничение частоты |
| `S3_*` | Внутренний endpoint, bucket и ключи SeaweedFS; ключи выдаются только backend-контейнерам и не попадают во frontend или агент |
| `MEDIA_*` | API и обработчик используют общие лимиты времени, размера файлов, длительности и параметров обработки. `MEDIA_CLEANUP_*` получает планировщик. FFmpeg и FFprobe входят в образ Core |
| `MEDIA_WORKER_ENABLED`, `MEDIA_WORKER_REQUIRED` | Используйте `true` или `false`. В разработке обработчик по умолчанию включён и не обязателен для готовности Core. При `MEDIA_WORKER_REQUIRED=true` отключённый или не отвечающий обработчик блокирует `/health/ready`. В `compose.prod.yaml` оба флага всегда включены |
| `WEB_PUSH_*` | `WEB_PUSH_ENABLED`, VAPID subject/public/private и точный allowlist браузерных Push-хостов; private key передаётся только как секрет backend |
| `WEB_PUSH_PREVIEW` | `generic` по умолчанию; `title` и `full` разрешают больше текста в системном уведомлении и требуют осознанного решения по приватности |
| `NOTIFICATIONS_EMAIL_LINK_BASE` | Абсолютный origin приложения для ссылок в продуктовых письмах уведомлений; пустое значение отключает email-канал для обычных категорий |
| `CORE_NOTIFICATIONS_CLEANUP_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_BATCH_LIMIT` | Интервал и порция очистки закрытых технических доставок и отозванных подписок |

Compose передаёт Core адрес `postgres:5432`, Commercial — `control-postgres:5432`. Это имена сервисов внутри разных сетей. Приложение Core требует свои `DB_*` и не подхватывает `POSTGRES_*` при их отсутствии. Явный `DB_PASSWORD_FILE` используется только в выделенном контракте подготовки установки с закреплённым путём секрета.

При `APP_ENV=prod` backend проверяет обязательные секреты до обработки запросов: `AUTH_TOTP_ENCRYPTION_KEY`, `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY`, `REDIS_PASSWORD`, `S3_ACCESS_KEY_ID`, `S3_SECRET_ACCESS_KEY`, `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES`, `AUTH_PUBLIC_BASE_URL` и `DB_PASSWORD` или `DB_PASSWORD_FILE`. `APP_DEBUG=1` и значения с маркерами `CHANGE_ME`, `REPLACE_ME`, `TODO`, `EXAMPLE_ONLY` отклоняются; ошибка называет только переменную. Для публичного S3 origin задайте `S3_PUBLIC_ORIGIN` в окружении Caddy, а `MAX_UPLOAD_SIZE` согласуйте с фактическим лимитом Storage/Media.

Локальная почта поступает в Mailpit: SMTP `mailpit:1025`, просмотр писем — `http://localhost:8025`. `LOCAL_MAIL_ENABLED=true` и `LOCAL_MAIL_COUNTRY=RU` регистрируют этот приёмник только в конфигурации Core `dev`; другой SMTP-хост, порт или TLS с этим флагом отклоняются. Commercial использует локальную запись `smtp` из `CONTROL_PRIVACY_PROVIDER_DECISIONS` в `.env.example`. Пароли SMTP для Mailpit не нужны. При переходе на внешний SMTP выключите локальный флаг и задайте конфигурацию реального провайдера; промышленная конфигурация Core локальный профиль не загружает.

## Изменение

```powershell
./scripts/init-env.ps1
docker compose --profile control config --quiet
```

Генератор не меняет существующие пароли или ключи MFA. Смена ключа MFA без перешифрования сохранённых данных лишит пользователей возможности проверить сохранённые факторы.

Для согласованной смены пароля PostgreSQL:

```powershell
./scripts/change-platform-db-password.ps1
./scripts/change-control-db-password.ps1
```

Скрипты обновляют роль, проверяют TCP-аутентификацию, записывают `.env` и пересоздают зависимые постоянные сервисы. Значения секретов не выводятся. При ошибке до записи `.env` восстанавливается прежний пароль роли.

CI генерирует собственные значения на каждое задание, маскирует их в логе и не использует локальный `.env`. Фиксированные фиктивные ключи в изолированных данных модульных тестов не являются настройками рабочего приложения.

## Проверка локальных портов

После пересоздания контейнеров сравните `docker compose --profile control ps` с ответами с компьютера. Для Core и Commercial откройте `/health/ready` на опубликованных портах по адресу `127.0.0.1`. Оба сервиса должны вернуть HTTP 200. Затем через Vite проверьте `/health/ready`, `/health/storage` и `/api/control/catalog/plans`. WebSocket проверяйте через `/ws` с заголовками обновления соединения. Для клиента без сессии ожидается отказ в доступе.

Если контейнер показывает `healthy`, а `curl.exe --noproxy "*" -i` на его локальный адрес сообщает `Empty reply from server`, проверьте опубликованный порт и процесс, который его слушает. Если привязка не работает, укажите свободный локальный порт в соответствующем ключе корневого `.env` и пересоздайте только затронутый сервис. Например, для Core выполните `docker compose --profile control up -d --no-deps --force-recreate --wait backend`. Для Commercial имя сервиса `control-plane`, для прямого подключения Realtime — `backend-realtime`. Перезапустите Vite после смены адреса прокси. Явные `VITE_CORE_PROXY_TARGET` и `VITE_COMMERCIAL_PROXY_TARGET` имеют приоритет. Повторите проверки с компьютера.

## Ручные команды

| Скрипт | Когда использовать |
| --- | --- |
| `scripts/first-start.ps1` | Подготовка, миграции, запуск сервисов и Vite, проверка маршрутов единого входа через прокси |
| `scripts/start-frontend.ps1` | Запустить Vite в фоне на `127.0.0.1:5173`. Параметр `-InstallDependencies` устанавливает зависимости, если они отсутствуют |
| `scripts/init-env.ps1` | Подготовить локальный `.env` по шаблону и создать недостающие секреты |
| `scripts/db-status.ps1` | Прочитать состояние сервисов и сверить обе живые схемы, историю миграций и DBML |
| `scripts/database/migrate.py` | Применить миграции для аргумента `core`, `commercial` или `all` в одноразовых контейнерах |
| `scripts/database/provision-runtime-roles.py` | После миграций выдать [права PostgreSQL](DATABASE_ROLES.md) для `core`, `commercial` или `all`. Без аргумента обрабатываются обе базы |
| `python -m unittest scripts.operations.test_compose_runtime` | Сверить параметры Media и ключей доступа в конфигурациях разработки, production и тестов. Проверка использует `docker compose config` с синтетическими значениями без запуска контейнеров и чтения локального `.env` |
| `scripts/change-platform-db-password.ps1` | Согласованно сменить пароль Core и обновить зависимые сервисы |
| `scripts/change-control-db-password.ps1` | Согласованно сменить пароль Commercial и обновить зависимые сервисы |
| `scripts/restore-db.ps1` | Явно восстановить указанную БД из конкретного дампа специального формата PostgreSQL |
| `scripts/create-project-zip.ps1` | Собрать изменения или, при чистом рабочем дереве, исходники без шрифтов, SVG, изображений и других тяжёлых ресурсов. Для полного архива файлов, видимых Git, укажите `-Full -IncludeAssets` |

`common.ps1` и `rotate-db-password.ps1` — общие реализации этих команд, их не запускают самостоятельно. `scripts/ci` содержит только проверки и инфраструктуру, которые реально вызывают проверки CI. Регрессия ZIP перенесена туда и проверяется отдельной задачей Windows.

Экспорт схем и генераторы в `scripts/documentation` поддерживают DBML, справочник, покрытие, ссылки и SVG. Их команды приведены в [описании БД](../database/README.md) и [инструментах документации](../../scripts/documentation/README.md). Они не запускают дополнительные контейнеры.
