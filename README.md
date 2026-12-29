# Platform

Русский · [English](README.en.md)

Platform объединяет рабочее пространство организации, учебные кабинеты и управление подписками. Откройте [карту модулей](docs/PROJECT_GUIDE.md), [руководство пользователя](docs/USER_GUIDE.md) или [каталог документации](docs/README.md). См. [сторонние компоненты и лицензии](THIRD_PARTY_NOTICES.md).

## Запуск

Для локального запуска на Windows нужны Docker с поддержкой Compose Watch, PowerShell, Python 3.12+ и Node.js 24 с npm. Для загрузки и скачивания файлов на Диске нужен S3. Если используете локальный SeaweedFS, выполните [первый запуск с хранилищем](docs/operations/STORAGE_02.md#локальный-запуск). Эта инструкция уже включает запуск платформы. Для обычного старта из корня репозитория выполните команду.

```powershell
./scripts/first-start.ps1
```

Скрипт дополняет `.env` недостающими параметрами, собирает серверные образы, поднимает инфраструктуру, инициализирует S3 при подключённом SeaweedFS, применяет миграции Core и Commercial и назначает роли PostgreSQL. После проверки сервисов он запускает синхронизацию PHP через Compose Watch и сервер Vite. Существующие пароли и данные не сбрасываются. Для входа в пустую установку создайте первого администратора по [инструкции Core](docs/operations/ADMIN_CONSOLE.md#локальный-вход). Для личного входа откройте `/login`, зарегистрируйтесь и подтвердите почту. При первом входе Platform создаёт личное рабочее пространство. В конце скрипт через `127.0.0.1:5173` проверяет, что оба API единого входа доступны и отклоняют запросы без сессии.

| Адрес по умолчанию | Что открывается |
| --- | --- |
| [127.0.0.1:5173](http://127.0.0.1:5173) | Сайт, кабинеты и администрирование |
| [127.0.0.1:8080/health/live](http://127.0.0.1:8080/health/live) | Проверка сервера Core разработки |
| [127.0.0.1:8090/health](http://127.0.0.1:8090/health) | Проверка Commercial Control Plane |
| [127.0.0.1:8025](http://127.0.0.1:8025) | Mailpit, локальный приёмник писем |

Если образы и схема БД уже подготовлены, для возобновления локальной разработки выполните следующие команды.

```powershell
docker compose --profile control up -d --wait --no-build --pull never
docker compose --profile control ps
./scripts/start-php-watch.ps1
./scripts/start-frontend.ps1 -InstallDependencies
. ./scripts/common.ps1
Assert-PlatformWorkspaceEndpoints
```

Compose Watch копирует правки из рабочей папки в файловую систему контейнеров. Журналы синхронизации `platform-php-watch.out.log` и `platform-php-watch.err.log` находятся в системном временном каталоге. Если изменились зависимости Composer, Dockerfile или схема БД, пересоберите нужные образы и примените [порядок обновления](docs/operations/SAFE_DATABASE_UPGRADE.md). Изменения маршрутов, кэша Symfony или связей сетей Compose могут потребовать пересоздания приложений. Проверяйте доступ через прокси по [инструкции обновления](docs/operations/SAFE_DATABASE_UPGRADE.md#проверка).

Если Vite не открылся, проверьте, что порт 5173 свободен, и посмотрите `platform-vite-5173.out.log` и `platform-vite-5173.err.log` в системном временном каталоге. Серверные ошибки ищите через `docker compose --profile control logs --tail 100 backend control-plane`. Порты и дополнительные сервисы описаны в [справочнике конфигурации](docs/operations/ENVIRONMENT.md).

## Структура репозитория

| Каталог | Назначение |
| --- | --- |
| [`apps/frontend`](apps/frontend/README.md) | Общий интерфейс на Vue 3, TypeScript и Vite |
| [`apps/backend`](apps/backend/README.md) | Yii Core, Education, чат, файлы, медиа, уведомления, задания и фоновые процессы |
| [`apps/control-plane`](apps/control-plane/README.md) | Symfony Commercial, каталог, подписки, платежи и жизненный цикл установок |
| [`apps/agent`](apps/agent/README.md) | Windows Agent, служба и интерфейс для устройств |
| `contracts/openapi`, `contracts/events` | HTTP-контракты и схемы событий |
| `deployment`, `infra` | Конфигурация установки, контейнеры, инфраструктура и наблюдаемость |
| `scripts`, `scripts/ci` | Запуск, миграции, восстановление и изолированные проверки |
| [`docs`](docs/README.md) | Руководства, архитектура, эксплуатация и схемы PostgreSQL |
| `compose.yaml`, `compose.ci.yaml` | Рабочие сервисы и отдельное дополнение для CI |

Core и Commercial используют разные базы и отдельные служебные учётные данные. Education работает на учётных записях Core и по умолчанию выключено. Оригиналы и производные файлы Storage и Media хранятся в объектном хранилище. Миниатюра аватара профиля хранится в PostgreSQL в `core.persons.avatar_jpeg`. Рабочие секреты, кэш и дампы в Git не входят.

## Пользовательский интерфейс

В разработке Vite проксирует `/api/control/*` в Commercial, а остальные `/api/*` и `/ws` — в Core. Vite и Compose берут порты из корневого `.env`. По умолчанию `CONTROL_PORT` равен `8090`, а `BACKEND_PORT` — `8080`. Для подключения к другим серверам используйте [переопределения прокси](apps/frontend/.env.example). Education требует членства и соответствующих прав в организации. [Подключение Education](docs/architecture/EDUCATION_BACKEND.md)

Один вход в Platform открывает личный кабинет, Диск, чаты, уведомления и настройки. Профиль и меню сохраняются при переходе между доступными разделами. Права определяют доступ к администрированию, обучению и управлению подписками. Вход организации доступен с той же страницы. Идентификаторы пользователей связываются только после проверки сервером. Интерфейс поставляет Inter, Roboto, Space Mono и Solar SVG локально. Подробности — в [руководстве по интерфейсу](docs/frontend/README.md) и [перечне сторонних компонентов](THIRD_PARTY_NOTICES.md).

Для локального входа ключом доступа откройте `http://localhost:5173`, если адрес WebAuthn не менялся. `localhost` и `127.0.0.1` — разные источники для браузера.

## Конфигурация и обновление

`./scripts/init-env.ps1` добавляет недостающие параметры, не сбрасывая имеющиеся секреты. Значения для внешних провайдеров задаёт оператор. Пароль существующей роли PostgreSQL меняют и в БД, и в конфигурации. Изменения `.env` недостаточно. Для существующей базы используйте [безопасное обновление](docs/operations/SAFE_DATABASE_UPGRADE.md), для промышленной установки — [порядок выпуска](docs/operations/RELEASE.md) и [восстановление](docs/operations/BACKUP_RESTORE.md).

## Проверки

Проверки Python из корня репозитория после установки Ruff и mypy в окружение разработки:

```powershell
$pythonSources = git ls-files --cached --others --exclude-standard -- '*.py' |
    Sort-Object -Unique | Where-Object { Test-Path -LiteralPath $_ -PathType Leaf }
python -m ruff check $pythonSources
python -m ruff format --check $pythonSources
python -m mypy $pythonSources
python -m unittest discover -s scripts/database -p 'test_*.py'
python -m unittest discover -s scripts/storage -p 'test_*.py'
```

```powershell
cd apps/frontend
npm ci
npm run check:icons
npm run check:tokens
npm run check:styles
npm run check:i18n
npm run typecheck
npm run lint
npm test
node --test scripts/*.test.mjs
npm run build
```

Из корня репозитория проверьте ссылки и сгенерированные справочники по [инструкции](scripts/documentation/README.md#проверка). GitHub Actions запускает Core, Commercial, межсервисные и инфраструктурные проверки через [Platform CI](.github/workflows/ci.yml). Вручную — **Actions → Platform CI → Run workflow**. Маркер `[skip ci]` пропускает автоматический, но не ручной запуск. Интеграционные тесты, нагрузку и сбросы выполняют только в одноразовых окружениях, не на рабочей БД. [Критерии выпуска](docs/operations/READINESS.md)
