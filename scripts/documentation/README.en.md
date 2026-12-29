# Documentation tools

[Русский](README.md) · English

Keep the Russian primary in `NAME.md` and its English equivalent in `NAME.en.md`. Add reciprocal links just below the heading. Link to documents in the same language. Commands, API identifiers, and schema data are shared. Refer to the bundled originals for licenses.

In `contracts/openapi/`, write `title`, `summary` and `description` in both languages. Separate short labels with ` / ` and use two paragraphs for long descriptions, Russian first, then English. Preserve parameter names, enum values and example payloads. After installing Commercial dependencies, run `php scripts/ci/control-config-lint.php` to check the text and local references.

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

Documentation CI checks migration hashes, diagrams and references offline. The Core, Education and Commercial jobs also compare the catalogs against isolated PostgreSQL databases after migrations. `build-reference.py` combines the Core catalogs into one diagram and verifies each external table against its owner. With `--check`, `build-coverage.py` also checks that both versions of the [data inventory](../../docs/privacy/CORE_DATA_INVENTORY.en.md) mention every table in the `core` schema. Put the table name in backticks and describe its purpose and data handling. [Updating catalogs and diagrams](../../docs/database/README.en.md)

## Server notices

When upgrading FrankenPHP, build a trusted local image with a temporary tag and substitute it for `platform-core:ci`. The offline check reads the Go version, server revision, module versions and checksums from `frankenphp build-info`. It compares them to the [notices](../../infra/licenses/frankenphp.txt) and checks the file in the image byte for byte. Verification containers have no network, published ports or project mounts.

```powershell
python scripts/documentation/build-server-notices.py --image platform-core:ci --check
python scripts/documentation/build-server-notices.py --image platform-control-plane:ci --check
```

To refresh the file, run the first command without `--check`. The generator reads upstream Go and FrankenPHP notices by version or revision. It downloads the other modules from `proxy.golang.org`, checks each archive against the binary’s `h1` digest and collects license and notice files. Identical texts share a list of sources. Review changes, including license exceptions and source distribution terms. Update both versions of the [component list](../../THIRD_PARTY_NOTICES.en.md), rebuild both images and run both commands with `--check`.

## Generation

The Python generators use the standard library. `export_schema.py` queries PostgreSQL through `psql`. Run the three `build-*.py` commands above without `--check` to write both languages from the same data. The original SQL comments remain in JSON and the English reference. The [Russian comment dictionary](../../docs/database/comment-translations.ru.json) supplies the Russian reference and DBML.

`check-links.py` looks for the setting names in `.env.example` and `.env.*.example` in both Russian and English guides. It never reads a local `.env`. It also checks both versions of each process diagram. Keep node identifiers consistent and put each edge on its own line. SVG node and edge labels must match the source in the same language.

Mermaid CLI renders both Russian and English SVGs from `docs/processes/*.mmd`. Set the path to an installed Chromium or Chrome:

```powershell
$env:PUPPETEER_EXECUTABLE_PATH = 'C:/Program Files/Google/Chrome/Application/chrome.exe'
npm run render --prefix scripts/documentation
```

To render one language, append `-- --locale=ru` or `-- --locale=en`.

[Mermaid syntax](https://mermaid.js.org/intro/) · [DBML syntax](https://dbml.dbdiagram.io/docs/)
