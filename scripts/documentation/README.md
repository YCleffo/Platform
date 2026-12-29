# Инструменты документации

Русский · [English](README.en.md)

Основная версия документа — русский `NAME.md`, английская — соседний `NAME.en.md`. Ставьте взаимные ссылки сразу под заголовком. Во внутренней ссылке выбирайте файл на том же языке. Команды, имена API и данные схем остаются общими. Для лицензий используйте поставляемые оригиналы.

В `contracts/openapi/` пишите `title`, `summary` и `description` на двух языках. Короткие подписи разделяйте ` / `, длинные описания оформляйте двумя абзацами, сначала по-русски, затем по-английски. Сохраняйте имена параметров, значения перечислений и примеры запросов. После установки зависимостей Commercial запустите `php scripts/ci/control-config-lint.php` для проверки подписей и локальных ссылок.

## Проверка

Из корня репозитория:

```powershell
python scripts/documentation/check-links.py
python scripts/documentation/build-reference.py --check
python scripts/documentation/build-coverage.py --check
python scripts/documentation/build-education-coverage.py --check
npm ci --prefix scripts/documentation --ignore-scripts
npm run check:dbml --prefix scripts/documentation
npm run check:python --prefix scripts/documentation
```

Задание документации в CI проверяет хеши миграций, диаграммы и справочники без БД. Задания Core, Education и Commercial также сверяют каталоги с изолированными базами PostgreSQL после миграций. `build-reference.py` объединяет каталоги Core в общую диаграмму и сверяет описания внешних таблиц с каталогами владельцев. При запуске с `--check` скрипт `build-coverage.py` также проверяет, что обе версии [инвентаря данных](../../docs/privacy/CORE_DATA_INVENTORY.md) упоминают каждую таблицу схемы `core`. Укажите имя таблицы в обратных кавычках и опишите её назначение и обработку данных. [Обновление каталогов и диаграмм](../../docs/database/README.md)

## Уведомления сервера

При обновлении FrankenPHP соберите доверенный локальный образ под временным тегом. Передайте имя этого образа вместо `platform-core:ci`. Обычная проверка читает версию Go, ревизию сервера, версии и контрольные суммы модулей через `frankenphp build-info`. Она сверяет их с [текстами лицензий](../../infra/licenses/frankenphp.txt) и побайтно сравнивает файл в образе. Контейнер для проверки запускается без сети, портов и томов проекта.

```powershell
python scripts/documentation/build-server-notices.py --image platform-core:ci --check
python scripts/documentation/build-server-notices.py --image platform-control-plane:ci --check
```

Для обновления запустите первую команду без `--check`. Скрипт получает тексты Go и FrankenPHP из их репозиториев по версии или ревизии. Остальные модули загружает из `proxy.golang.org`, сверяет каждый архив с хешем `h1` из бинарного файла и собирает лицензии и уведомления. Для одинаковых текстов перечисляет все источники. Проверьте изменения, в том числе исключения из лицензий и условия поставки исходников. Обновите обе версии [списка компонентов](../../THIRD_PARTY_NOTICES.md), пересоберите оба образа и выполните обе команды с `--check`.

## Генерация

Генераторы на Python используют стандартную библиотеку. `export_schema.py` читает PostgreSQL через `psql`. Три команды `build-*.py` выше без `--check` записывают обе языковые версии справочников из одних данных. Дословные SQL-комментарии остаются в JSON и английском справочнике. [Русский словарь комментариев](../../docs/database/comment-translations.ru.json) используется для русского справочника и DBML.

`check-links.py` ищет имена параметров из `.env.example` и `.env.*.example` в русских и английских руководствах. Значения из рабочего `.env` скрипт не читает. Он также сверяет обе версии каждой диаграммы процессов. Используйте общие идентификаторы узлов и один переход на строку. Подписи узлов и переходов в SVG должны соответствовать исходнику своего языка.

Mermaid CLI формирует SVG для русских и английских исходников `docs/processes/*.mmd`. Укажите путь к установленному Chromium или Chrome:

```powershell
$env:PUPPETEER_EXECUTABLE_PATH = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
npm run render --prefix scripts/documentation
```

Чтобы собрать только один язык, добавьте `-- --locale=ru` или `-- --locale=en`.

[Формат Mermaid](https://mermaid.js.org/intro/) · [Формат DBML](https://dbml.dbdiagram.io/docs/)
