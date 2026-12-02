# Platform

Platform состоит из Yii Core, опционального Yii-модуля Education и Symfony Commercial Control Plane. Core управляет идентичностями, доступом, организациями и персональными данными. Education реализует преподавательские сценарии в собственной схеме на учётных записях Core и по умолчанию выключен. Commercial управляет каталогом, подписками, платежами и жизненным циклом установок. У Core и Commercial раздельные базы и учётные данные.

[Приёмка PLATFORM_21_R2](docs/audits/PLATFORM_21_R2_ACCEPTANCE.md) · [Аудит](docs/AUDIT.md) · [Документация](docs/README.md) · [Бизнес-процессы](docs/processes/README.md) · [База данных](docs/database/README.md)

[План развития продукта](docs/roadmap/PLATFORM_ROADMAP.md) · [План масштабирования](docs/roadmap/SCALING_PLAN.md) · [Условия выпуска](docs/operations/READINESS.md)

## Структура репозитория

| Каталог | Назначение |
| --- | --- |
| `apps/backend` | Yii Core: HTTP, CLI, фоновые процессы, SQL-миграции и тесты |
| `apps/control-plane` | Symfony Commercial: учётные записи, каталог, расчёты, подготовка установок и миграции Doctrine |
| `apps/frontend` | Vue 3 SPA: Commercial, администрирование и самообслуживание Core, операторскую консоль Commercial и явно включаемый Education |
| `contracts/openapi` | HTTP-контракты, используемые проверками совместимости |
| `contracts/events` | Схемы событий между процессами |
| `deployment` | Политики персональных данных и локальные точки подключения для подписания |
| `infra` | Образы и скрипты инфраструктурных возможностей |
| `scripts` | Ручные операции запуска, диагностики, смены паролей и восстановления |
| `scripts/ci` | Изолированные сценарии только для CI |
| `scripts/database` | Применение миграций в постоянных контейнерах и экспорт метаданных |
| `scripts/documentation` | Детерминированные генераторы и проверки документации |
| `docs` | Архитектура, эксплуатация, схема БД и процессы |
| `compose.yaml` | Постоянные сервисы проекта `platform` |
| `compose.ci.yaml` | Дополнительные сервисы проверки в CI |

Создаваемые кэши, `.env`, секреты и локальные дампы не являются исходниками и не входят в Git. Рабочие PostgreSQL-тома управляются отдельно от файлов репозитория.

## Запуск

Нужны Docker Compose, PowerShell и Python 3. Запуск из корня репозитория:

```powershell
./scripts/first-start.ps1
```

Скрипт создаёт `.env`, генерирует отсутствующие секреты, собирает образы, применяет миграции и запускает постоянные сервисы проекта `platform`. Существующие пароли и данные сохраняются. Для уже настроенной установки:

```powershell
docker compose --profile control up -d --wait
docker compose --profile control ps
```

Core: `http://localhost:8080`, Commercial: `http://localhost:8090`, Mailpit: `http://localhost:8025`. Порты задаются в `.env`. Mailpit — локальный SMTP-приёмник; для внешней доставки настройте SMTP и `CONTROL_MAILER_DSN`.

Основной Compose содержит только рабочие сервисы и их зависимости. Все они сгруппированы в `platform`. Логи каждого контейнера ограничены двумя файлами по 10 МБ. Резервные копии и тестовые окружения автоматически не создаются.

## Пользовательский интерфейс

SPA на Vue 3 + TypeScript со строгой проверкой типов + Vite, подключается к Commercial Control Plane по
реальному API. Запускается отдельно от Compose (без своей БД/Redis/контейнера):

```powershell
cd apps/frontend
npm ci
npm run dev        # http://localhost:5173
```

Прокси разработки: `/api/control/*` → Commercial (`:8090`), `/api/*` → Core `backend-fast`
(`:8082`, текущее значение Vite по умолчанию). Цели задаются в `apps/frontend/.env.local`
(пример — `apps/frontend/.env.example`); обычный Core разработки доступен отдельно на `:8080`.

Проверки интерфейса:

```powershell
cd apps/frontend
npm run check:icons    # локальный SVG-спрайт соответствует исходникам
npm run check:tokens   # токены соответствуют design/design-tokens.json
npm run typecheck
npm run lint
npm run test           # Vitest, без БД
npm run build
```

Токены хранятся только в памяти (после перезагрузки нужен повторный вход). Подробности:
[руководство по интерфейсу](docs/frontend/README.md) и [README приложения](apps/frontend/README.md).

Education включается отдельно по [инструкции установки](docs/architecture/EDUCATION_BACKEND.md).
Наличие кода модуля не включает его маршруты и не выдаёт существующим пользователям доступ.

Шрифты Inter/Space Mono и используемые Solar SVG поставляются локально. Полные исходные
библиотеки иконок и шрифтов сохранены для дальнейшей разработки; в сборку попадают только
выбранный спрайт и WOFF2. CDN для них не используется.

## Конфигурация и обновление

`./scripts/init-env.ps1` дополняет `.env` недостающими ключами. Обязательные секреты не имеют запасных значений в Compose. Внешние OAuth и платёжные учётные данные выдаются провайдерами и заполняются оператором. Изменение существующего пароля PostgreSQL требует синхронной смены пароля роли; простое редактирование `.env` этого не делает.

[Обновление БД](docs/operations/SAFE_DATABASE_UPGRADE.md) · [Ротация секретов](docs/operations/ENVIRONMENT.md)

## Проверки

`.github/workflows/ci.yml` запускает Core, Commercial, межсервисные и инфраструктурные проверки в GitHub Actions. `compose.ci.yaml` дополняет основной файл только для CI; сценарии `scripts/ci` отказываются запускаться без `CI=true`. На локальных рабочих базах интеграционные тесты и команды сброса не запускаются.

CI можно запустить вручную: **Actions → Platform CI → Run workflow** — «Действия → Platform CI → Запустить проверку». Сообщение коммита с `[skip ci]` пропускает автоматический запуск при отправке изменений, но не ручной запуск.

Имена тестовых томов и сетей учитывают `COMPOSE_PROJECT_NAME`; отдельный проверочный проект
можно удалить независимо от рабочей установки. Кэш сборки Docker и результаты сквозных браузерных проверок
не являются данными приложения. Рабочие тома PostgreSQL и исходные библиотеки при чистке
сохраняются.

Проверка сохранённых схем и документации без дополнительных контейнеров:

```powershell
python scripts/database/export_schema.py --plane core --from-snapshot --check
python scripts/database/export_schema.py --plane commercial --from-snapshot --check
python scripts/documentation/build-reference.py --check
python scripts/documentation/build-coverage.py --check
python scripts/documentation/check-links.py
npm ci --prefix scripts/documentation --ignore-scripts
npm run check:dbml --prefix scripts/documentation
```

Состояние требований к промышленной эксплуатации описано в [критериях выпуска](docs/operations/READINESS.md).
