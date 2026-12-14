# Конфигурация и секреты

Русский · [English](ENVIRONMENT.en.md)

Корневой `.env` хранит локальную конфигурацию и исключён из Git и проектного архива. `scripts/init-env.ps1` сохраняет заполненные значения, генерирует отсутствующие секреты криптографическим генератором и ограничивает доступ к файлу текущим пользователем Windows и SYSTEM.

Для staging и production используйте шаблон [.env.prod.example](../../.env.prod.example) вместе с переопределением [compose.prod.yaml](../../compose.prod.yaml) (неизменяемые `prod`/`app` образы, `APP_DEBUG=0`, отключённый Mailpit, снятые host-порты БД/Redis, Redis с обязательным паролем и ограничения CPU/RAM/pids) и примером обратного прокси [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) с HSTS, CSP и лимитами тела. Не переносите development-ключи, `TRUSTED_PROXIES=""` или `LOCAL_MAIL_ENABLED=true` в промышленное окружение.

| Параметры | Назначение |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT` | Локальные HTTP-порты Core и Commercial для Compose и Vite. Значения по умолчанию — `8080` и `8090` |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Две независимые базы; значения PASSWORD — пароли существующих ролей PostgreSQL |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Явная конфигурация подключения Core вне Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | Redis runtime; в production пароль обязателен, сервис не публикуется в интернет |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Независимые секреты Symfony и токенов Commercial |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Хеширование идентификаторов и отпечатков Core |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Отдельные ключи XChaCha20-Poly1305, base64 от 32 случайных байтов |
| OAuth, SMTP, YooKassa | Реальные значения выдаёт соответствующий провайдер; генератор их не подменяет |
| `CONTROL_YOOKASSA_WEBHOOK_IPS` | Необязательный CIDR-список источников уведомлений YooKassa; пустое значение оставляет только ограничение частоты |
| `S3_*` | Внутренний endpoint, bucket и ключи SeaweedFS; ключи выдаются только backend-контейнерам и не попадают во frontend или агент |
| `MEDIA_*` | Лимиты Media Worker: таймауты FFmpeg/FFprobe, размеры входа/выхода, длительность, пиксели, профили, аренда job и batch; FFmpeg/FFprobe уже входят в backend-образ |
| `MEDIA_WORKER_ENABLED`, `MEDIA_WORKER_REQUIRED` | Отключает обработку или делает `/health/ready` зависимым от свежего heartbeat Media Worker |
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

## Ручные команды

| Скрипт | Когда использовать |
| --- | --- |
| `scripts/first-start.ps1` | Первичная подготовка, миграции, запуск постоянных сервисов и Vite |
| `scripts/start-frontend.ps1` | Запустить Vite в фоне на `127.0.0.1:5173`. Параметр `-InstallDependencies` устанавливает зависимости, если они отсутствуют |
| `scripts/init-env.ps1` | Дополнить `.env` недостающими параметрами и секретами, сохранив существующие значения |
| `scripts/db-status.ps1` | Прочитать состояние сервисов и сверить обе живые схемы, историю миграций и DBML |
| `scripts/database/migrate.py` | Применить миграции для аргумента `core`, `commercial` или `all` в одноразовых контейнерах |
| `scripts/change-platform-db-password.ps1` | Согласованно сменить пароль Core и обновить зависимые сервисы |
| `scripts/change-control-db-password.ps1` | Согласованно сменить пароль Commercial и обновить зависимые сервисы |
| `scripts/restore-db.ps1` | Явно восстановить указанную БД из конкретного дампа специального формата PostgreSQL |
| `scripts/create-project-zip.ps1` | Собрать изменения файлов, учитываемых Git в ZIP; при чистом рабочем дереве собрать все учитываемые Git файлы проекта |

`common.ps1` и `rotate-db-password.ps1` — общие реализации этих команд, их не запускают самостоятельно. `scripts/ci` содержит только проверки и инфраструктуру, которые реально вызывают проверки CI. Регрессия ZIP перенесена туда и проверяется отдельной задачей Windows.

Экспорт схем и генераторы в `scripts/documentation` поддерживают DBML, справочник, покрытие, ссылки и SVG. Их команды приведены в [описании БД](../database/README.md) и [инструментах документации](../../scripts/documentation/README.md). Они не запускают дополнительные контейнеры.
