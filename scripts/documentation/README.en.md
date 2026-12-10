# Documentation tools

[Русский](README.md) · English

Keep the Russian primary in `NAME.md` and its English equivalent in `NAME.en.md`. Add reciprocal links just below the heading. Link to documents in the same language. Commands, API identifiers, and schema data are shared. Refer to the bundled originals for licenses.

## Checks

From the repository root:

```powershell
python scripts/documentation/check-links.py
python scripts/documentation/build-reference.py --check
python scripts/documentation/build-coverage.py --check
python scripts/documentation/build-education-coverage.py --check
npm ci --prefix scripts/documentation --ignore-scripts
npm run check:dbml --prefix scripts/documentation
npm run check:python --prefix scripts/documentation
```

CI also checks migration hashes and DBML against the saved snapshot. This does not replace applying migrations on an isolated PostgreSQL instance. [Updating catalogs and diagrams](../../docs/database/README.en.md)

## Generation

The Python generators use the standard library. `export_schema.py` queries PostgreSQL through `psql`. Run the three `build-*.py` commands above without `--check` to write both languages from the same data. The original SQL comments remain in JSON and the English reference. The [Russian comment dictionary](../../docs/database/comment-translations.ru.json) supplies the Russian reference and DBML.

Mermaid CLI renders both Russian and English SVGs from `docs/processes/*.mmd`. Set the path to an installed Chromium or Chrome:

```powershell
$env:PUPPETEER_EXECUTABLE_PATH = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
npm run render --prefix scripts/documentation
```

To render one language, append `-- --locale=ru` or `-- --locale=en`.

[Mermaid syntax](https://mermaid.js.org/intro/) · [DBML syntax](https://dbml.dbdiagram.io/docs/)
