# Инструменты документации

Русский · [English](README.en.md)

Основная версия документа — русский `NAME.md`, английская — соседний `NAME.en.md`. Ставьте взаимные ссылки сразу под заголовком. Во внутренней ссылке выбирайте файл на том же языке. Команды, имена API и данные схем остаются общими. Для лицензий используйте поставляемые оригиналы.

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

CI также проверяет хеши миграций и DBML по сохранённому срезу. Это не заменяет проверку применения миграций в изолированном PostgreSQL. [Порядок обновления каталогов и диаграмм](../../docs/database/README.md)

## Генерация

Генераторы на Python используют стандартную библиотеку. `export_schema.py` читает PostgreSQL через `psql`. Три команды `build-*.py` выше без `--check` записывают обе языковые версии справочников из одних данных. Дословные SQL-комментарии остаются в JSON и английском справочнике. [Русский словарь комментариев](../../docs/database/comment-translations.ru.json) используется для русского справочника и DBML.

Mermaid CLI формирует SVG для русских и английских исходников `docs/processes/*.mmd`. Укажите путь к установленному Chromium или Chrome:

```powershell
$env:PUPPETEER_EXECUTABLE_PATH = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
npm run render --prefix scripts/documentation
```

Чтобы собрать только один язык, добавьте `-- --locale=ru` или `-- --locale=en`.

[Формат Mermaid](https://mermaid.js.org/intro/) · [Формат DBML](https://dbml.dbdiagram.io/docs/)
