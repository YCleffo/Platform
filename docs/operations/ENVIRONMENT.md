# Конфигурация и секреты

Русский · [English](ENVIRONMENT.en.md)

Корневой `.env` хранит локальную конфигурацию и исключён из Git и проектного архива. Для `scripts/init-env.ps1` используйте формат `NAME=value` без пробелов вокруг знака равенства, по одной переменной на строку. Скрипт генерирует отсутствующие секреты и ограничивает доступ к файлу текущим пользователем Windows и SYSTEM.

При повторном запуске скрипт собирает файл по `.env.example`. Он сохраняет заполненные значения, но заново задаёт `DB_USER` и `DB_PASSWORD` из `CORE_RUNTIME_ROLE` и `CORE_RUNTIME_PASSWORD`, устанавливает `BACKUP_ENABLED=false` и пропускает дополнительные переменные с префиксами `CONTROL_TEST_` и `POSTGRES_TEST_`. Для пустых полей применяется значение шаблона. При автономном запуске Core задайте пустой `WORKSPACE_IDENTITY_ORIGIN` после подготовки файла.

Для staging и production используйте шаблон [.env.prod.example](../../.env.prod.example) вместе с переопределением [compose.prod.yaml](../../compose.prod.yaml) (неизменяемые `prod`/`app` образы, `APP_DEBUG=0`, отключённый Mailpit, снятые host-порты БД/Redis, Redis с обязательным паролем и ограничения CPU/RAM/pids) и примером обратного прокси [infra/proxy/Caddyfile.example](../../infra/proxy/Caddyfile.example) с HSTS, CSP и лимитами тела. Не переносите development-ключи, `TRUSTED_PROXIES=""` или `LOCAL_MAIL_ENABLED=true` в промышленное окружение.

| Параметры | Назначение |
| --- | --- |
| `BACKEND_PORT`, `CONTROL_PORT`, `REALTIME_PORT` | Локальные порты Core, Commercial и Realtime. По умолчанию используются `8080`, `8090`, `8084`. Vite берёт первые два из корневого `.env`. Запросы `/ws` идут через Core к `backend-realtime:8084` внутри Docker |
| `APP_DEFAULT_LOCALE` | Последний источник языка Core при обработке запроса и язык фонового письма при отсутствии предпочтений получателя. По умолчанию `ru-RU`, английский — `en-US`. [Правила выбора языка](../architecture/INTERNATIONALIZATION.md) |
| `EDUCATION_ENABLED`, `VITE_EDUCATION_ENABLED` | Для Education включите серверный модуль и маршруты интерфейса отдельно. Оба флага по умолчанию выключены. [Подготовка модуля и доступ](../architecture/EDUCATION_BACKEND.md) |
| `VITE_CORE_PROXY_TARGET`, `VITE_COMMERCIAL_PROXY_TARGET`, `VITE_REALTIME_PROXY_TARGET`, `VITE_LIVEKIT_PROXY_TARGET` | Адреса прокси при локальном запуске. [Настройка Vite](../../apps/frontend/README.md#запуск-и-проверки) |
| `WORKSPACE_IDENTITY_ORIGIN` | Адрес доверенного сервера Commercial для Core API и Realtime. Укажите HTTPS-источник без пути, например `https://accounts.example.org`. Пустое значение отключает обмен при автономной работе Core. Локальный Compose использует `http://control-plane:8000`, изолированные тесты используют `http://control-plane-test:8000`. В браузере `/api/control` и `/api/auth` должны быть на одном источнике |
| `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE`, `CONTROL_PLANE_URL`, `CONTROL_PLANE_DEPLOYMENT_CREDENTIAL_REF` | Подключение управляемой установки. Для автономного Core оставьте все поля пустыми. Установка считается управляемой, если есть её запись в базе, задан идентификатор или режим развёртывания либо вместе указаны адрес Control Plane и ссылка на учётные данные. Одна ссылка без адреса ничего не включает. Для управляемой установки укажите `env:CONTROL_PLANE_DEPLOYMENT_CREDENTIAL` |
| `POSTGRES_*`, `CONTROL_POSTGRES_*` | Две независимые базы; значения PASSWORD — пароли существующих ролей PostgreSQL |
| `DB_HOST`, `DB_PORT`, `DB_NAME`, `DB_USER`, `DB_PASSWORD` | Явная конфигурация подключения Core вне Compose |
| `REDIS_HOST`, `REDIS_PORT`, `REDIS_PASSWORD`, `REDIS_DATABASE` | В разработке Compose подключает приложение к `redis:6379` и публикует `REDIS_PORT` на loopback. Локальный Redis запускается без пароля. Производственная конфигурация требует пароль и убирает порт хоста |
| `CONTROL_APP_SECRET`, `CONTROL_TOKEN_SECRET` | Независимые секреты Symfony и токенов Commercial. Первый также защищает ключи интеграций |
| `AUTH_IDENTIFIER_HMAC_KEY`, `DEVICE_FINGERPRINT_KEY` | Хеширование идентификаторов и отпечатков Core |
| `AUTH_TOTP_ENCRYPTION_KEY`, `CONTROL_TOTP_ENCRYPTION_KEY` | Отдельные ключи XChaCha20-Poly1305, base64 от 32 случайных байтов |
| `MEDIA_PLAYBACK_KEY` | Обязательный отдельный ключ билетов воспроизведения Media, Base64 от 32 случайных байтов. Один и тот же на всех узлах Media. Повторное использование ключа TOTP запрещено. |
| `MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS` | По умолчанию `false`. Для перехода со старой версии явно включите `true` только на период проверки ранее выданных билетов. В `backend-test` и `backend-production-smoke` значение принудительно равно `false` независимо от настройки установки. |
| OAuth, SMTP, ЮKassa | Значения выдаёт соответствующий провайдер. Для нового магазина ключ вводится в `/operator/payments` |
| `CONTROL_PRIVACY_PROVIDER_DECISIONS` | Решения о передаче данных конкретным получателям в Commercial |
| `CONTROL_YOOKASSA_WEBHOOK_IPS` | Необязательный список разрешённых CIDR для входящих уведомлений YooKassa. Пустое значение выключает фильтрацию по IP. Ограничение частоты и проверка у провайдера сохраняются |
| `S3_*` | Адреса, бакеты и учётные данные S3. Ключи получают только серверные контейнеры. Фронтенд и агенты работают через API платформы и разрешённые передачи |
| `MEDIA_*` | API и обработчик используют общие лимиты времени, размера файлов, длительности и параметров обработки. `MEDIA_CLEANUP_*` получает планировщик. FFmpeg и FFprobe входят в образ Core |
| `MEDIA_WORKER_ENABLED`, `MEDIA_WORKER_REQUIRED` | Используйте `true` или `false`. В разработке обработчик по умолчанию включён и не обязателен для готовности Core. При `MEDIA_WORKER_REQUIRED=true` отключённый или не отвечающий обработчик блокирует `/health/ready`. В `compose.prod.yaml` оба флага всегда включены |
| `WEB_PUSH_*` | `WEB_PUSH_ENABLED`, VAPID subject/public/private и точный allowlist браузерных Push-хостов; private key передаётся только как секрет backend |
| `WEB_PUSH_PREVIEW` | `generic` по умолчанию; `title` и `full` разрешают больше текста в системном уведомлении и требуют осознанного решения по приватности |
| `NOTIFICATIONS_EMAIL_LINK_BASE` | Абсолютный origin приложения для ссылок в продуктовых письмах уведомлений; пустое значение отключает email-канал для обычных категорий |
| `STORAGE_CLEANUP_*`, `STORAGE_ORPHAN_SCAN_*` | Независимые задачи безвозвратной очистки и инвентаризации без удаления. По умолчанию обе выключены. См. [обслуживание хранилища](STORAGE_02.md#миграция-и-уборка-объектов) |

Compose подключает Core к `postgres:5432`, Commercial к `control-postgres:5432` в отдельных сетях. Приложение Core требует свои `DB_*` и не подхватывает `POSTGRES_*` при их отсутствии. В выделенной установке можно передать `DB_PASSWORD_FILE` с закреплённым путём к секрету.

В [таблице задач](../architecture/BACKGROUND_JOBS.md) указаны значения по умолчанию. Следующие настройки читают сами процессы планировщиков. Базовый Compose их не передаёт, поэтому одной записи в корневом `.env` недостаточно.

- Core использует `CORE_BILLING_NOTIFICATIONS_ENABLED`, `CORE_BILLING_NOTIFICATIONS_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_INTERVAL_SECONDS`, `CORE_NOTIFICATIONS_CLEANUP_BATCH_LIMIT` для синхронизации биллинга и очистки закрытых Push-доставок и отозванных подписок. Лимит очистки применяется отдельно к каждой таблице.
- Workspace использует `WORKSPACE_OPERATIONS_ENABLED`, `WORKSPACE_OPERATIONS_INTERVAL_SECONDS`, `WORKSPACE_OPERATIONS_BATCH_LIMIT`, `WORKSPACE_TRASH_CLEANUP_ENABLED`, `WORKSPACE_TRASH_CLEANUP_INTERVAL_SECONDS`, `WORKSPACE_TRASH_CLEANUP_BATCH_LIMIT`.
- Commercial использует `CONTROL_PLAN_CHANGES_ENABLED`, `CONTROL_PLAN_CHANGES_INTERVAL_SECONDS`, `CONTROL_PLAN_CHANGE_REFUND_FINALIZATION_ENABLED`, `CONTROL_PLAN_CHANGE_REFUND_FINALIZATION_INTERVAL_SECONDS`, `CONTROL_PLAN_CHANGE_RECOVERY_ENABLED`, `CONTROL_PLAN_CHANGE_RECOVERY_INTERVAL_SECONDS`. В тестовой конфигурации с управляемым временем биллинга `CONTROL_PLAN_CHANGES_INTERVAL_SECONDS` равен одной секунде.

Для `APP_ENV=prod` учитывайте [проверки запуска](../architecture/SECURITY_HARDENING.md#проверка-производственной-конфигурации) для аутентификации, БД, Media, звонков и Web Push. Промышленная конфигурация Compose требует `REDIS_PASSWORD`. Задайте для установки `REALTIME_ALLOWED_ORIGINS`, `TRUSTED_PROXIES` и `AUTH_PUBLIC_BASE_URL`. Проверьте доступ с `S3_ACCESS_KEY_ID` и `S3_SECRET_ACCESS_KEY` через `/health/storage`. Сам запуск PHP эти подключения не подтверждает. Задайте `S3_PUBLIC_ORIGIN` в окружении Caddy и согласуйте `MAX_UPLOAD_SIZE` с лимитами Storage и Media.

Локальная почта поступает в Mailpit: SMTP `mailpit:1025`, просмотр писем — `http://localhost:8025`. `LOCAL_MAIL_ENABLED=true` и `LOCAL_MAIL_COUNTRY=RU` регистрируют этот приёмник только в конфигурации Core `dev`; другой SMTP-хост, порт или TLS с этим флагом отклоняются. Commercial использует локальную запись `smtp` из `CONTROL_PRIVACY_PROVIDER_DECISIONS` в `.env.example`. Пароли SMTP для Mailpit не нужны. При переходе на внешний SMTP выключите локальный флаг и задайте конфигурацию реального провайдера; промышленная конфигурация Core локальный профиль не загружает.

## Переход на отдельный ключ Media

Перед обновлением создайте `MEDIA_PLAYBACK_KEY` в хранилище секретов и передайте всем узлам. При отсутствии корректного ключа production не запустится. Если действующие ссылки нужно сохранить, до переключения включите `MEDIA_ACCEPT_TOTP_PLAYBACK_TICKETS=true` и оставьте прежний ключ TOTP неизменным. Без этой настройки пользователям потребуется запросить новые ссылки.

Переключайте трафик согласованно. Старые узлы не читают билеты `v4.`. Новые узлы выдают только `v4.`, а переходный режим разрешает проверку старым ключом только билетов без префикса. Через 7200 секунд после последней выдачи прежней версией отключите переходный режим на всех узлах. Замена `MEDIA_PLAYBACK_KEY` сразу прекращает действие выпущенных с ним ссылок. На отдельном стенде Education те же параметры называются `EDUCATION_LOCAL_MEDIA_PLAYBACK_KEY` и `EDUCATION_LOCAL_MEDIA_TRANSITION`.

## Звонки Messenger

Для работы нужны [Chat и Realtime](../architecture/CHAT_ARCHITECTURE.md#звонки-messenger), HTTPS на фронтенде и работающий `backend-scheduler`. Значение `CALLS_MEDIA_PROVIDER=disabled` скрывает действия звонков. Для включения укажите `livekit` и добавьте профиль `calls` к используемым профилям Compose. Примените актуальные миграции Core перед запуском. Профиль запускает LiveKit для WebRTC и отдельный Coturn для ретрансляции.

| Параметры | Настройка |
| --- | --- |
| `LIVEKIT_API_KEY`, `LIVEKIT_API_SECRET` | Идентификатор и независимый случайный секрет от 32 символов для API LiveKit. Используйте буквы, цифры, дефис и подчёркивание. Эти поля доступны Core и медиасерверу |
| `LIVEKIT_INTERNAL_URL`, `LIVEKIT_SIGNAL_PORT` | Core обращается к `http://livekit:7880` по внутренней сети. Caddy проксирует только `/livekit/rtc` и вложенные пути к `127.0.0.1:7880`. Для другого локального порта задайте одинаковое значение переменной в Compose и окружении Caddy. Vite поддерживает `VITE_LIVEKIT_PROXY_TARGET` |
| `LIVEKIT_NODE_IP`, `LIVEKIT_MEDIA_BIND_IP` | Объявляемый IPv4-адрес SFU и адрес привязки на хосте. Укажите доступный клиентам интерфейс или настройте перенаправление портов на него. По умолчанию публикация на хосте ограничена loopback |
| `LIVEKIT_UDP_PORT`, `LIVEKIT_TCP_PORT` | Прямой WebRTC использует UDP 7882 и резервный TCP 7881. Сохраните номера портов при трансляции адресов |
| `LIVEKIT_TURN_HOST`, `LIVEKIT_TURN_PUBLIC_IP`, `LIVEKIT_TURN_BIND_IP` | DNS-имя TURN, публичный IPv4 для ретрансляции и интерфейс привязки. Клиенты и SFU должны достигать TURN. Укажите отдельный интерфейс или настройте маршрутизацию на уровне TCP и UDP |
| `LIVEKIT_TURN_SHARED_SECRET` | Второй независимый случайный ключ из 32 или более букв, цифр, дефисов и подчёркиваний. Его используют исключительно LiveKit и Coturn для выдачи временных учётных данных TURN |
| `LIVEKIT_TURN_CERT_FILE`, `LIVEKIT_TURN_KEY_FILE` | Полная цепочка сертификата для TURN-имени и закрытый ключ. Файлы должны существовать до запуска. Дайте пользователю контейнера Coturn доступ на чтение и ограничьте доступ к ключу |
| `LIVEKIT_TURN_UDP_PORT`, `LIVEKIT_TURN_TLS_PORT`, `LIVEKIT_TURN_TLS_PUBLIC_PORT` | Публичный UDP 3478, локальный TLS 5349 и объявляемый клиентам TCP 443. На выделенном TURN-адресе направьте TCP 443 к локальному TLS-порту с сохранением TLS. При общем адресе используйте TCP-прокси с маршрутизацией по SNI |
| `LIVEKIT_RELAY_MIN_PORT`, `LIVEKIT_RELAY_MAX_PORT` | Диапазон UDP для ретрансляции от 49160 до 49259. Разрешите SFU доступ к нему и обратное направление. При увеличении числа параллельных вызовов расширьте диапазон |

Для активного профиля проверьте `docker compose --profile calls config --quiet`. Запустите сервисы `docker compose --profile calls up -d livekit turn backend backend-realtime backend-scheduler` с теми же файлами конфигурации, которые использует установка. Защитите ключи в окружении и исключите из журналов параметры сигнализации. После обновления сертификата перезапустите Coturn. Проверьте два браузера с разных сетей и выбранный маршрут в диагностике.

[Настройка LiveKit](https://docs.livekit.io/transport/self-hosting/deployment/) · [Порты WebRTC](https://docs.livekit.io/transport/self-hosting/ports-firewall/) · [Параметры Coturn](https://github.com/coturn/coturn/blob/4.19.2/examples/etc/turnserver.conf)

## Подключение платежей и статистики

Настройки действуют на всю установку Commercial. Вход в `/operator` требует действующего назначения. Для платёжных систем нужен финансовый оператор, для статистики — оператор по персональным данным. Для чтения и изменения настроек подтвердите вход и MFA. При истечении срока повторите подтверждение через безопасность сеанса. [Полномочия владельца Platform](../architecture/COMMERCIAL_SECURITY.md#доступ-владельца-platform)

### Подготовка установки

1. Примените миграции Commercial, настройте HTTPS, доверенные прокси и планировщик Commercial. Проверьте адрес `CONTROL_YOOKASSA_RETURN_URL` с путём `/payments/return`. Для счётчиков используйте отдельное правило `/metrics-frame.html` из [примера Caddy](../../infra/proxy/Caddyfile.example).
2. В `CONTROL_PRIVACY_PROVIDER_DECISIONS` укажите решения для используемых получателей. Сохраните существующие записи, включая SMTP. Начальный `{}` закрывает исходящую передачу. Используйте подтверждённые страну и ссылку на основание. [Получатели и трансграничная передача](../privacy/PROCESSORS_AND_TRANSFERS.md)
3. Резервируйте `CONTROL_APP_SECRET` отдельно от базы. Commercial выводит из него ключ шифрования для секретов интеграций. Для восстановления нужен исходный секрет. Смена этого значения требует переноса зашифрованных записей или повторного ввода ключей для всех магазинов и отчётов. Для ротации ключа конкретного магазина используйте форму оператора.

| Получатель | Цели | Категории |
| --- | --- | --- |
| `yookassa` | `payment`, `refund`, `fiscal_receipt` | `payment_reference`, `billing_contact`, `fiscal_details` |
| `yandex_metrica`, `google_analytics` | `site_analytics` для сбора, `analytics_report` для отчётов | `public_page`, `browser_identifier`, `network_metadata` для сбора, `counter_reference` для отчётов |

Структура записи для магазина в РФ. Замените ссылку на действующее решение вашей организации.

```json
{
  "yookassa": {
    "status": "allowed",
    "country": "RU",
    "evidence_reference": "vault://privacy/merchant-contract",
    "purposes": ["payment", "refund", "fiscal_receipt"],
    "data_categories": ["payment_reference", "billing_contact", "fiscal_details"]
  }
}
```

Для передачи за пределы РФ укажите `adequacy_status` (`adequate` или `non_adequate`), `notification_submitted_at` с датой и временем, `notification_evidence_reference` и `regulator_decision` (`pending` или `no_restriction`). Для страны без адекватной защиты обязателен также `regulator_review_until`. Проверьте реальную маршрутизацию, применимость уведомления и ограничения до подключения. [Статья 12 закона № 152-ФЗ](https://www.consultant.ru/document/cons_doc_LAW_61801/e4ebbe1780de623c7cf32a59ca82a7bb523a25dd/)

### Магазин ЮKassa

1. До получения ключа откройте `/operator/payments`, заполните реквизиты и подтвердите публикацию. Нажмите «Опубликовать документы до подключения магазина». Проверьте тарифы и шесть документов на `/legal`. Согласуйте редакцию с продавцом, договором и кассой. [Требования ЮKassa к сайту](https://yookassa.ru/docs/support/payments/onboarding/arrangement)
2. В личном кабинете ЮKassa подключите карту и/или СБП, фискализацию с отправкой отдельных чеков после оплаты и при необходимости автоплатежи. Проверьте адрес расчёта и признак расчёта в интернете. Для HTTP-уведомлений укажите `https://<домен>/api/control/webhooks/yookassa` и события `payment.succeeded`, `payment.canceled`, `refund.succeeded`. [Уведомления](https://yookassa.ru/developers/using-api/webhooks) [Отдельные чеки](https://yookassa.ru/developers/payment-acceptance/receipts/54fz/other-services/basics)
3. В `/operator/payments` выберите ЮKassa. Введите ID магазина и секретный ключ, укажите тестовый или боевой режим, систему налогообложения, ставку НДС и предмет расчёта. Заполните наименование, ИНН, ОГРН или ОГРНИП, адрес, телефон с кодом страны, почту и HTTPS-адрес сайта без пути. Если для установки уже опубликованы единые реквизиты, форма подставит их. Подтвердите публикацию.
4. Нажмите «Проверить и включить». Сервер проверит `GET /v3/me`, режим, статус, доступные методы, фискализацию и ИНН, если он передан. Ключ хранится зашифрованным. После сохранения доступны способы оплаты и ссылка на публикацию. Для повторной проверки того же магазина оставьте поле ключа пустым. [API ЮKassa](https://yookassa.ru/developers/api)
5. В изолированной установке проведите тестовую оплату, проверьте состояние в кабинете и отдельный чек, затем сделайте возврат. Для реальных продаж используйте отдельный боевой магазин. При его смене сохраняйте доступ к прежнему магазину для сверки и возвратов. «Отключить платежи» прекращает новые операции. [Тестовые платежи](https://yookassa.ru/developers/payment-acceptance/testing-and-going-live/testing)

Схема `full_payment` рассчитана на полный расчёт при передаче услуги. Для предоплаты, аванса или отдельного зачёта требуется соответствующая схема фискализации. Согласуйте с бухгалтерией признак способа расчёта для каждого тарифа и продления. Ставки 22% и 22/122 соответствуют кодам `11` и `12`. [Формат фискальных данных](https://yookassa.ru/docs/support/payments/tax-sync/ffd-updates) [НДС с 2026 года](https://www.nalog.gov.ru/rn77/promo/new2026/)

Для прежнего магазина с `secret_ref=env:YOOKASSA_SECRET_KEY` сохраните переменную до переноса ключа в операторскую форму. Налоговые параметры магазина с платёжными попытками зафиксированы. Для другой схемы используйте отдельный магазин.

### Статистика сайта

В `/operator/analytics` выберите сервис и введите ID счётчика Яндекс Метрики или идентификатор потока GA4 вида `G-…`. Проверьте реквизиты и подтвердите публикацию. Указанный HTTPS-адрес должен совпадать с источником сайта. Без ключа отчётов сервер проверяет формат ID и разрешение на сбор. Счётчики включаются и отключаются по отдельности.

Для статистики в админке укажите OAuth-токен с правом `metrika:read`. Для GA4 дополнительно нужны числовой ID ресурса и JSON-ключ сервисного аккаунта с правом чтения либо действующий OAuth-токен. Разрешите доступ к ресурсу в Google Analytics и включите Analytics Data API. При сохранении ключа выполняется пробный запрос. При истечении OAuth-токена введите новый. [Авторизация Метрики](https://yandex.ru/dev/metrika/ru/intro/authorization) [Google Analytics Data API](https://developers.google.com/analytics/devguides/reporting/data/v1/rest/v1beta/properties/runReport) [Сервисный аккаунт](https://developers.google.com/identity/protocols/oauth2/service-account)

Отчёт показывает визиты, посетителей, просмотры, динамику, источники и публичные страницы за 7, 30, 90 или 365 дней. Период включает текущую дату UTC. Смена ID или удаление ключа отключает доступ к прежним отчётам. Посетитель отдельно выбирает счётчики в настройках cookie. [Яндекс Метрика](https://yandex.ru/support/metrica/ru/objects/hit.html) [Просмотры страниц GA4](https://developers.google.com/analytics/devguides/collection/ga4/views)

### Правовые основания и публикация

В `/legal` доступны шесть документов, а при покупке отображаются ссылки на принятую редакцию. До публикации проверьте соответствие текста фактическим услугам и реквизитам. Согласуйте сроки хранения, получателей и процедуру рассмотрения обращений для вашей установки.

- Для оферты и акцепта применяются [статья 437 ГК РФ](https://www.consultant.ru/document/cons_doc_LAW_5142/1a77b2ec302d6a384a228dff59e53680ccffaaca/) и [статья 438 ГК РФ](https://www.consultant.ru/document/cons_doc_LAW_5142/912ecd30f8655752c373ce4bde835b3832154b11/).
- Предусмотрите обращение о возврате и электронный отказ от использования сохранённых реквизитов. После получения отказа прекратите новые списания по этому поручению. [Статья 32 закона о защите прав потребителей](https://www.consultant.ru/document/cons_doc_LAW_305/758e2cfdf136a621c8f66dcb3372b772c7b5e6e8/) [Разъяснение Роспотребнадзора об онлайн-подписках](https://86.rospotrebnadzor.ru/news/kak-upravlyat-onlajn-podpiskami.html)
- За формирование и передачу фискального документа отвечает подключённая касса. HTML в кабинете воспроизводит полученные реквизиты. [Статья 4.7 закона № 54-ФЗ](https://www.consultant.ru/document/cons_doc_LAW_42359/7a607e9ee7058b0c3bcb22e564e88190964aee72/)
- Публикуйте политику, оформляйте согласие на необязательную статистику отдельно и проверьте локализацию первичного сбора. [Статья 9 закона № 152-ФЗ](https://www.consultant.ru/document/Cons_doc_LAW_61801/6c94959bc017ac80140621762d2ac59f6006b08c/) [Статья 18](https://www.consultant.ru/document/cons_doc_LAW_61801/cbf4e15b7c330f9372e876cdf2bc928bad7950ef/) [Статья 18.1](https://www.consultant.ru/document/cons_doc_LAW_61801/eeeebe22bf738fd65bb66b95cc278911ae2525ee/)

## Переменные по службам

Значения для разработки берите из [.env.example](../../.env.example). Сверяйте их с [базовым Compose](../../compose.yaml) и подключёнными переопределениями. Приложение видит только переданные ему переменные. Для Vite используйте [свой шаблон](../../apps/frontend/.env.example). Файлы `.env` с заполненными секретами храните вне Git.

Суффиксы `_SECONDS`, `_DAYS` и `_BYTES` обозначают секунды, дни и байты. Для периодических задач `_ENABLED` включает выполнение, `_INTERVAL_SECONDS` задаёт интервал, `_BATCH_LIMIT` ограничивает объём одного прохода.

### Процессы и подключение к БД

| Параметры | Назначение |
| --- | --- |
| `BACKEND_APP_ENV`, `BACKEND_APP_DEBUG`, `BACKEND_XDEBUG_MODE`, `CONTROL_APP_ENV` | Compose передаёт Core значения `APP_ENV`, `APP_DEBUG`, `XDEBUG_MODE`, а Commercial — `APP_ENV`. Промышленное переопределение фиксирует режим `prod` и выключает отладку. |
| `TZ`, `APP_DEFAULT_TIMEZONE` | Часовой пояс контейнера PostgreSQL Core и резервный часовой пояс приложения Core. Для обоих по умолчанию используется UTC. |
| `POSTGRES_DB`, `POSTGRES_USER`, `POSTGRES_PASSWORD`, `POSTGRES_PORT` | Имя БД Core, владелец, пароль и порт на хосте для локального подключения. |
| `CONTROL_POSTGRES_DB`, `CONTROL_POSTGRES_USER`, `CONTROL_POSTGRES_PASSWORD`, `CONTROL_POSTGRES_PORT` | Аналогичные поля отдельного PostgreSQL Commercial. |
| `CORE_RUNTIME_ROLE`, `CORE_RUNTIME_PASSWORD`, `CORE_MAINTENANCE_ROLE`, `CORE_MAINTENANCE_PASSWORD` | Прикладная роль Core и роль планировщика с отдельными паролями. См. [роли БД](DATABASE_ROLES.md). |
| `CONTROL_RUNTIME_ROLE`, `CONTROL_RUNTIME_PASSWORD`, `CONTROL_MAINTENANCE_ROLE`, `CONTROL_MAINTENANCE_PASSWORD` | Прикладная роль Commercial для API и исходящей очереди, отдельная роль для планировщика. |
| `POSTGRES_TEST_DB`, `POSTGRES_TEST_PORT`, `REDIS_TEST_PORT`, `BACKEND_TEST_PORT` | Имя тестовой БД и порты PostgreSQL, Redis и Core в профиле `test` файла [compose.ci.yaml](../../compose.ci.yaml). |
| `GEOIP_DATABASE_PATH`, `REDIS_RATE_LIMIT_PREFIX` | Путь к локальной базе GeoIP внутри контейнера Core и префикс ключей ограничения частоты в Redis. |

### Сеансы и лимиты Core

| Параметры | Назначение |
| --- | --- |
| `ACCESS_TOKEN_TTL_SECONDS`, `SESSION_TTL_SECONDS`, `SESSION_TOUCH_INTERVAL_SECONDS`, `AUTH_RECENT_AUTH_SECONDS` | Срок действия токена доступа, срок сессии, интервал обновления активности и срок актуальности повторной аутентификации. |
| `AUTH_ACTIVATION_TTL_SECONDS`, `AUTH_ACTIVATION_RESEND_LIMIT`, `AUTH_ACTIVATION_RESEND_WINDOW_SECONDS` | Время действия ссылки активации, число повторных отправок и окно подсчёта. |
| `AUTH_PASSWORD_RESET_TTL_SECONDS`, `AUTH_PASSWORD_RESET_LIMIT`, `AUTH_PASSWORD_RESET_WINDOW_SECONDS` | Срок сброса пароля, предел числа запросов и окно их подсчёта. |
| `AUTH_LOGIN_IP_LIMIT`, `AUTH_LOGIN_IDENTIFIER_LIMIT`, `AUTH_LOGIN_COMBINED_LIMIT`, `AUTH_LOGIN_WINDOW_SECONDS` | Попытки входа на IP, на идентификатор и на их сочетание за общее окно. |
| `AUTH_GOOGLE_CLIENT_ID`, `AUTH_GOOGLE_CLIENT_SECRET`, `AUTH_GOOGLE_REDIRECT_URI` | Идентификатор и секрет клиента Google, адрес возврата OIDC. |
| `AUTH_TELEGRAM_CLIENT_ID`, `AUTH_TELEGRAM_CLIENT_SECRET`, `AUTH_TELEGRAM_REDIRECT_URI` | Идентификатор и секрет клиента Telegram, адрес возврата OIDC. |
| `AUTH_SECURITY_WINDOW_SECONDS`, `AUTH_EXTERNAL_START_IP_LIMIT`, `AUTH_EXTERNAL_CALLBACK_LIMIT`, `AUTH_PROVIDER_LINK_LIMIT` | Общее окно защитных ограничений. Лимиты начала внешнего входа с IP, обработки возврата и привязки провайдера. |
| `AUTH_MFA_CHALLENGE_TTL_SECONDS`, `AUTH_MFA_VERIFY_CHALLENGE_LIMIT`, `AUTH_MFA_VERIFY_IP_LIMIT` | Время действия запроса второго фактора и лимиты проверки на запрос и IP. |
| `AUTH_TOTP_ISSUER`, `AUTH_TOTP_SETUP_TTL_SECONDS`, `AUTH_TOTP_SETUP_CONFIRM_LIMIT`, `AUTH_RECOVERY_CODE_LIMIT` | Название в приложении-аутентификаторе, время на подключение TOTP, лимиты подтверждения и применения резервного кода. |
| `AUTH_MFA_RECOVERY_TTL_SECONDS`, `AUTH_MFA_RECOVERY_IDENTIFIER_LIMIT`, `AUTH_MFA_RECOVERY_IP_LIMIT`, `AUTH_MFA_RECOVERY_CONFIRM_LIMIT` | Срок восстановления MFA, пределы запросов по идентификатору и IP и предел подтверждений. |
| `AUTH_MFA_RECOVERY_EXTERNAL_START_IP_LIMIT`, `AUTH_MFA_RECOVERY_EXTERNAL_TRANSACTION_LIMIT`, `AUTH_MFA_RECOVERY_EXTERNAL_CALLBACK_LIMIT` | Начало восстановления через провайдера по IP, попытки в одной транзакции и обработка возврата. |
| `AUTH_WEBAUTHN_CHALLENGE_TTL_SECONDS`, `AUTH_PASSKEY_AUTH_START_LIMIT`, `AUTH_PASSKEY_AUTH_COMPLETE_LIMIT`, `AUTH_PASSKEY_REGISTER_COMPLETE_LIMIT` | Время действия запроса WebAuthn, лимиты начала и завершения входа и завершения регистрации ключа. |

### Commercial и почта

| Параметры | Назначение |
| --- | --- |
| `CONTROL_ACCESS_TOKEN_TTL_SECONDS`, `CONTROL_SESSION_TTL_SECONDS`, `CONTROL_RECENT_AUTH_TTL_SECONDS` | Сроки токена доступа, сессии и подтверждения недавнего входа в Commercial. |
| `CONTROL_VERIFICATION_TTL_SECONDS`, `CONTROL_PASSWORD_RESET_TTL_SECONDS`, `CONTROL_TOTP_SETUP_TTL_SECONDS` | Сроки проверки почты, сброса пароля и подключения TOTP в Commercial. |
| `CONTROL_VERIFICATION_URL`, `CONTROL_INVITATION_URL`, `CONTROL_PASSWORD_RESET_URL` | Адреса страниц подтверждения почты, приглашения и восстановления доступа, из которых Commercial строит ссылки для писем. |
| `CONTROL_MAILER_DSN`, `CONTROL_MAIL_FROM`, `CONTROL_MESSAGE_ID_DOMAIN` | Транспорт Commercial, адрес отправителя и домен для заголовка `Message-ID`. |
| `SMTP_USERNAME`, `SMTP_PASSWORD`, `MAIL_FROM_ADDRESS`, `MAIL_FROM_NAME`, `MAILPIT_SMTP_PORT` | Учётные данные SMTP и отправитель Core. Последний параметр публикует локальный SMTP-порт Mailpit на хосте. |
| `PLATFORM_BASE_DOMAIN`, `CONTROL_ENTITLEMENT_SECRET_FILES` | Базовый домен установок и JSON-объект, сопоставляющий ссылки на ключи подписи прав с путями к файлам. |

### S3 и обработка Media

| Параметры | Назначение |
| --- | --- |
| `S3_ENDPOINT_INTERNAL`, `S3_PUBLIC_ENDPOINT`, `S3_REGION`, `S3_PATH_STYLE` | Служебный и публичный адреса S3, регион подписи и размещение имени бакета в пути. Публичный адрес используется в подписанных ссылках. |
| `S3_BUCKET_STORAGE`, `S3_BUCKET_EDUCATION` | Бакеты Storage и Education. Проверьте доступ сервисов к каждому бакету. |
| `S3_PRESIGN_TTL_SECONDS`, `S3_MULTIPART_PART_SIZE`, `S3_TRANSFER_CONCURRENCY` | Срок подписанной ссылки от 15 до 900 секунд, размер части в байтах и число параллельных передач от 1 до 16. [Настройки S3](../../apps/backend/src/Storage/Infrastructure/S3Config.php). |
| `MEDIA_WORKER_POLL_SECONDS`, `MEDIA_WORKER_BATCH_LIMIT`, `MEDIA_WORKER_HEALTH_TIMEOUT_SECONDS` | Пауза между проверками очереди, размер пачки и допустимый возраст последнего сигнала обработчика. |
| `MEDIA_JOB_LEASE_SECONDS`, `MEDIA_JOB_MAX_ATTEMPTS`, `MEDIA_PROBE_TIMEOUT_SECONDS`, `MEDIA_FFMPEG_TIMEOUT_SECONDS` | Срок резервирования задания, число попыток и отдельные тайм-ауты анализа и конвертации. |
| `MEDIA_MAX_INPUT_BYTES`, `MEDIA_MAX_OUTPUT_BYTES`, `MEDIA_MAX_DURATION_SECONDS`, `MEDIA_MAX_PIXELS` | Пределы размера входного и выходного файлов, длительности и числа пикселей. `MEDIA_MAX_PIXELS` читается [процессом](../../apps/backend/src/Media/Infrastructure/MediaRuntimeConfig.php) напрямую. Базовый Compose оставляет 100 000 000 пикселей. |
| `MEDIA_MAX_WAVEFORM_SECONDS`, `MEDIA_WAVEFORM_PEAKS` | Предельная длительность для построения звуковой волны и число пиков. |
| `MEDIA_THUMBNAIL_MAX_DIMENSION`, `MEDIA_PREVIEW_MAX_DIMENSION`, `MEDIA_PLAYBACK_MAX_WIDTH`, `MEDIA_PLAYBACK_MAX_HEIGHT` | Ограничения в пикселях для большей стороны миниатюры и предпросмотра, ширины и высоты видео для воспроизведения. |

### Персональные данные

| Параметры | Назначение |
| --- | --- |
| `PRIVACY_PRIMARY_DB_COUNTRY`, `PRIVACY_OBJECT_STORAGE_COUNTRY`, `PRIVACY_BACKUP_COUNTRY`, `PRIVACY_LOG_STORAGE_COUNTRY`, `PRIVACY_CACHE_COUNTRY` | Страны размещения БД Core, объектов, копий, журналов и кеша. Эти поля фиксируют сведения об установке. Перенос хранилища выполняется отдельно. |
| `PRIVACY_RESIDENCY_VERIFICATION_REFERENCE`, `PRIVACY_RESIDENCY_VERIFIED_AT` | Ссылка на подтверждение размещения данных и время проверки. |
| `PRIVACY_THREAT_MODEL_REFERENCE`, `PRIVACY_HARM_ASSESSMENT_REFERENCE`, `PRIVACY_ISPDN_PROTECTION_LEVEL` | Ссылки на модель угроз и оценку вреда, уровень защищённости ИСПДн. |
| `PRIVACY_RESPONSIBLE_PERSON_REFERENCE`, `PRIVACY_SECURITY_APPROVAL_REFERENCE` | Ссылки на назначение ответственного и согласование мер защиты. |
| `PRIVACY_OUTBOX_RETENTION_DAYS`, `PRIVACY_INBOX_RETENTION_DAYS`, `PRIVACY_SESSION_RETENTION_DAYS` | Сроки хранения исходящих и входящих событий и сессий Core в днях. Пустое значение не разрешает удаление. |
| `PRIVACY_DSAR_RETENTION_DAYS`, `PRIVACY_BLOCK_RETENTION_DAYS`, `PRIVACY_HOLD_RETENTION_DAYS`, `PRIVACY_DECISION_RETENTION_DAYS` | Сроки для обращений субъектов, блокировок, запретов на удаление и решений. См. [хранение и удаление](../architecture/RETENTION_ERASURE.md). |
| `CONTROL_PRIVACY_OPERATOR_NOTIFICATION` | Сведения о подаче уведомления или подтверждённом исключении. [Поля JSON](../../deployment/privacy/README.md). |
| `CONTROL_PRIVACY_RESIDENCY`, `CONTROL_PRIVACY_SECURITY_REFERENCES` | JSON-объекты размещения данных и ссылок на документы защиты для проверки готовности Commercial. |
| `CONTROL_PRIVACY_ERASURE_POLICY_APPROVED`, `CONTROL_PRIVACY_IDENTITY_RETENTION_DAYS`, `CONTROL_PRIVACY_BILLING_CONTACT_RETENTION_DAYS` | Утверждение политики и отдельные сроки для идентификационных данных и изменяемых контактов плательщика. Отрицательный срок блокирует удаление. [Правила Commercial](../privacy/CONTROL_PLANE_PRIVACY.md). |

### Обработчики и расписание

| Параметры | Назначение |
| --- | --- |
| `CORE_SCHEDULER_ENABLED`, `CORE_SCHEDULER_HEALTH_TIMEOUT_SECONDS`, `CONTROL_SCHEDULER_ENABLED`, `CONTROL_SCHEDULER_HEALTH_TIMEOUT_SECONDS` | Включение задач и допустимый возраст сигнала каждого планировщика. Интервалы и назначение задач приведены в [расписании](../architecture/BACKGROUND_JOBS.md). |
| `CORE_EMAIL_WORKER_ENABLED`, `CORE_EMAIL_WORKER_HEALTH_TIMEOUT_SECONDS`, `CONTROL_OUTBOX_WORKER_ENABLED`, `CONTROL_OUTBOX_WORKER_HEALTH_TIMEOUT_SECONDS` | Включают проверку сигналов почтового обработчика Core и исходящей очереди Commercial и задают допустимый возраст сигнала. Запуском и остановкой контейнеров управляет Compose. |
| `CORE_AUTH_CLEANUP_ENABLED`, `CORE_AUTH_CLEANUP_INTERVAL_SECONDS`, `CORE_AUTH_CLEANUP_BATCH_LIMIT` | Включение, интервал и верхняя граница размера **каждой** выборки планировщика. См. [очистку данных аутентификации](../architecture/CORE_BACKEND.md#очистка-данных-аутентификации). |
| `AUTH_CHALLENGE_RETENTION_DAYS`, `AUTH_RECOVERY_CODE_RETENTION_DAYS`, `AUTH_CLEANUP_BATCH_SIZE` | Сроки хранения проверочных запросов и резервных кодов в днях и размер одной порции для команды и планировщика. |
| `CORE_PRIVACY_RETENTION_ENABLED`, `CORE_PRIVACY_RETENTION_INTERVAL_SECONDS`, `CORE_PRIVACY_RETENTION_BATCH_LIMIT` | Проверка сроков хранения Core, интервал и лимит выборки. |
| `CORE_PRIVACY_ERASURE_ENABLED`, `CORE_PRIVACY_ERASURE_INTERVAL_SECONDS`, `CORE_PRIVACY_ERASURE_BATCH_LIMIT`, `CORE_PRIVACY_ERASURE_ITEM_LIMIT` | Обработка запросов удаления, интервал, лимит дел и лимит элементов. Для выполнения требуется назначенный исполнитель. |
| `CORE_PRIVACY_CLEANUP_ENABLED`, `CORE_PRIVACY_CLEANUP_INTERVAL_SECONDS`, `CORE_PRIVACY_CLEANUP_BATCH_LIMIT` | Очистка по политике Core, интервал и лимит записей. |
| `CORE_ENTITLEMENT_SYNC_ENABLED`, `CORE_ENTITLEMENT_SYNC_INTERVAL_SECONDS` | Обновление прав управляемой установки и интервал синхронизации. |
| `MEDIA_CLEANUP_ENABLED`, `MEDIA_CLEANUP_INTERVAL_SECONDS`, `MEDIA_CLEANUP_BATCH_LIMIT` | Очистка Media, интервал и размер пачки. |
| `CONTROL_PRIVACY_CLEANUP_ENABLED`, `CONTROL_PRIVACY_CLEANUP_INTERVAL_SECONDS`, `CONTROL_PRIVACY_CLEANUP_BATCH_LIMIT` | Очистка по политике Commercial, интервал и лимит записей. |

### Подписки и платежи Commercial

| Параметры | Назначение |
| --- | --- |
| `CONTROL_SUBSCRIPTION_BATCH_LIMIT`, `CONTROL_RECONCILIATION_BATCH_LIMIT` | Раздельные размеры пачек для изменений подписок и для сверки платежей, возвратов и чеков. |
| `CONTROL_RENEWALS_ENABLED`, `CONTROL_RENEWALS_INTERVAL_SECONDS`, `CONTROL_RENEWAL_LEAD_DAYS` | Подготовка продлений, интервал и число дней до конца периода, за которое можно начинать подготовку. |
| `CONTROL_RENEWAL_COLLECTION_ENABLED`, `CONTROL_RENEWAL_COLLECTION_INTERVAL_SECONDS` | Сбор оплаты подготовленных продлений и интервал запуска. |
| `CONTROL_SUBSCRIPTIONS_ENABLED`, `CONTROL_SUBSCRIPTIONS_INTERVAL_SECONDS`, `CONTROL_EXPIRATION_ENABLED`, `CONTROL_EXPIRATION_INTERVAL_SECONDS` | Переход на оплаченный период и завершение просроченных подписок запускаются независимо. |
| `CONTROL_DUNNING_ENABLED`, `CONTROL_DUNNING_INTERVAL_SECONDS`, `CONTROL_DUNNING_GRACE_SECONDS` | Обработка задолженности, период запуска и длительность льготного срока от конца оплаченного периода. |
| `CONTROL_DUNNING_MAX_ATTEMPTS`, `CONTROL_DUNNING_RETRY_DELAYS_SECONDS`, `CONTROL_DUNNING_UNCERTAIN_RETRY_SECONDS` | Задайте от 1 до 20 попыток. Укажите через запятую на одну задержку меньше числа попыток. Задержки в секундах положительны, строго возрастают и не превышают льготный срок. Последний параметр задаёт паузу при неизвестном результате. [Правила повторов](../../apps/control-plane/src/Billing/Application/RenewalDunningPolicy.php). |
| `CONTROL_PAYMENT_RECONCILIATION_ENABLED`, `CONTROL_PAYMENT_RECONCILIATION_INTERVAL_SECONDS` | Сверка платежей и интервал запуска. |
| `CONTROL_REFUND_RECONCILIATION_ENABLED`, `CONTROL_REFUND_RECONCILIATION_INTERVAL_SECONDS` | Сверка возвратов и интервал запуска. |
| `CONTROL_RECEIPT_RECONCILIATION_ENABLED`, `CONTROL_RECEIPT_RECONCILIATION_INTERVAL_SECONDS` | Сверка чеков и интервал запуска. |

### Копии и выделенные установки

| Параметры | Назначение |
| --- | --- |
| `BACKUP_ENABLED`, `BACKUP_INTERVAL_SECONDS`, `BACKUP_RETENTION_DAYS`, `BACKUP_MIN_SUCCESSFUL_SETS`, `BACKUP_HEALTH_TIMEOUT_SECONDS` | В профиле `backup` файла [compose.ci.yaml](../../compose.ci.yaml) задайте расписание копий платформы, срок хранения, минимум успешных комплектов и допустимый возраст последней успешной копии. |
| `DEPLOYMENT_BACKUP_ENABLED`, `DEPLOYMENT_BACKUP_INTERVAL_SECONDS`, `DEPLOYMENT_BACKUP_BATCH_SIZE`, `DEPLOYMENT_BACKUP_HEALTH_TIMEOUT_SECONDS` | В том же профиле отдельно включается обход выделенных установок. Настройки задают периодичность, размер пачки и порог проверки состояния. |
| `DEPLOYMENT_BACKUP_RETENTION_DAYS`, `DEPLOYMENT_BACKUP_MIN_SUCCESSFUL_SETS`, `DECOMMISSIONED_DEPLOYMENT_BACKUP_RETENTION_DAYS` | Для действующих установок применяются срок хранения и минимум комплектов. Для выведенных из эксплуатации срок отсчитывается от `archived_at`. Пустое значение последнего поля оставляет автоматическую очистку архивов выключенной. |
| `PROVISIONER_ENABLED`, `PROVISIONER_PROVIDER`, `PROVISIONER_BATCH_SIZE`, `PROVISIONER_POLL_INTERVAL_SECONDS` | Для [обработчика установок](PROVISIONING.md) подключите профиль `provisioner` из [compose.ci.yaml](../../compose.ci.yaml). Укажите провайдера, размер пачки и паузу между проверками очереди. |
| `PROVISIONER_MAX_ATTEMPTS`, `PROVISIONER_RETRY_BASE_SECONDS`, `PROVISIONER_HEALTH_TIMEOUT_SECONDS` | Предел попыток, базовая пауза перед повтором и допустимый возраст сигнала обработчика. |
| `PROVISIONER_CONTROL_NETWORK`, `PROVISIONER_BACKUP_NETWORK`, `PROVISIONER_CONTROL_PLANE_URL` | Сети Control Plane и резервирования и адрес Control Plane, доступный из установки. |
| `PROVISIONER_MIGRATOR_IMAGE`, `PROVISIONER_RUNTIME_REDIS_IMAGE` | Образы для миграций и Redis выделенной установки. |
| `UPDATE_BACKUP_CHECK_INTERVAL_SECONDS`, `DECOMMISSION_BACKUP_CHECK_INTERVAL_SECONDS` | Интервалы ожидания подтверждённой резервной копии перед обновлением и выводом из эксплуатации. |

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

Следующие параметры передаются только нужному процессу. В рабочем `.env` их дублировать не нужно.

| Параметр | Назначение и пример |
| --- | --- |
| `CORE_ROTATED_PASSWORD` | Одноразовый секрет процесса `php yii core:rotate-password`. Для ручной смены оставьте переменную незаданной и используйте скрытый ввод. |
| `POSTGRES_PASSWORD_FILE` | Provisioner монтирует файл пароля, например `/run/provisioning-secrets/db_password`. Мигратор сначала проверяет `DB_PASSWORD_FILE`. |
| `CONTROL_DATABASE_URL` | Compose формирует DSN для роли конкретного процесса, например `postgresql://<role>:<password>@control-postgres:5432/<database>?serverVersion=18&charset=utf8`. |
| `PROVISIONER_SECRET_HOST_DIR` | `infra/provisioner/start.sh` вычисляет путь на узле Docker из источника монтирования. В CI используется `/tmp/provisioning-secrets`. |

| Скрипт | Когда использовать |
| --- | --- |
| `scripts/first-start.ps1` | Подготовка, миграции, запуск сервисов и Vite, проверка маршрутов единого входа через прокси |
| `scripts/start-frontend.ps1` | Запустить Vite в фоне на `127.0.0.1:5173`. Параметр `-InstallDependencies` устанавливает зависимости, если они отсутствуют |
| `scripts/init-env.ps1` | Подготовить локальный `.env` по шаблону и создать недостающие секреты |
| `scripts/db-status.ps1` | Прочитать состояние сервисов и сверить обе живые схемы, историю миграций и DBML |
| `scripts/database/migrate.py` | Применить миграции для аргумента `core`, `commercial` или `all` в одноразовых контейнерах |
| `scripts/database/provision-runtime-roles.py` | После миграций выдать [права PostgreSQL](DATABASE_ROLES.md) для `core`, `commercial` или `all`. Без аргумента обрабатываются обе базы |
| `python -m unittest scripts.operations.test_compose_runtime` | Сверить параметры Media, ключей доступа и общий каталог лицензий для сборок в конфигурациях разработки, production и тестов. Проверка использует `docker compose config` с синтетическими значениями без запуска контейнеров и чтения локального `.env` |
| `scripts/change-platform-db-password.ps1` | Согласованно сменить пароль Core и обновить зависимые сервисы |
| `scripts/change-control-db-password.ps1` | Согласованно сменить пароль Commercial и обновить зависимые сервисы |
| `scripts/restore-db.ps1` | Явно восстановить указанную БД из конкретного дампа специального формата PostgreSQL |
| `scripts/create-project-zip.ps1` | Собрать изменения или, при чистом рабочем дереве, исходники без шрифтов, SVG, изображений и других тяжёлых ресурсов. Для полного архива файлов, видимых Git, укажите `-Full -IncludeAssets` |

`common.ps1` и `rotate-db-password.ps1` — общие реализации этих команд, их не запускают самостоятельно. `scripts/ci` содержит только проверки и инфраструктуру, которые реально вызывают проверки CI. Регрессия ZIP перенесена туда и проверяется отдельной задачей Windows.

Экспорт схем и генераторы в `scripts/documentation` поддерживают DBML, справочник, покрытие, ссылки и SVG. Их команды приведены в [описании БД](../database/README.md) и [инструментах документации](../../scripts/documentation/README.md). Они не запускают дополнительные контейнеры.
