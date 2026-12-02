# PLATFORM_22 Verification & E2E Matrix

| Check / Suite | Scope | Status | Result |
| --- | --- | --- | --- |
| `node apps/frontend/scripts/frontend07-coverage.mjs --check` | Static API inventory | **PASS** | 567 registered, 473 contracts, 495 clients, 431 routed consumers |
| `npm audit --audit-level=high` (`apps/frontend` & `scripts/documentation`) | Dependency security | **PASS** | 0 high/critical vulnerabilities |
| `composer --working-dir=apps/backend audit` | Backend dependency security | **PASS** | 0 advisories |
| `node --test scripts/*.test.mjs` (`apps/frontend`) | Contract & dependency tests | **PASS** | 22/22 passed |
| `npm run check:icons`, `check:tokens`, `check:styles`, `check:i18n`, `format:check`, `typecheck`, `lint` | Frontend static & style gates | **PASS** | All checks passed |
| `npm run test` (`apps/frontend` Vitest) | Frontend unit & component tests | **PASS** | 134 files, 648 tests passed |
| `npm run build` (`apps/frontend`) | Production bundle | **PASS** | Vite build verified |
| `npm run check:dbml`, `check:python`, `check-links.py`, `build-*.py --check` | Docs, DBML, Pyright | **PASS** | 12 DBML schemas, 0 Pyright errors, 1241 local links |
| `php ./scripts/ci/control-config-lint.php` & `php -l` | Control YAML, OpenAPI, PHP syntax | **PASS** | All YAML & OpenAPI refs OK |
| `docker build` (`infra/redis`, `infra/mailpit`) | Patched infra images | **PASS** | `libcrypto3` & `libssl3` upgraded `3.5.9 -> 3.5.10-r0` |
| `Platform.Agent.Tests` / `RegressionTests` / `StorageTests` | Windows Agent managed suites | **PASS** | 69/69 passed (34 + 20 + 15) |
| Full Compose PHPUnit / Codeception / Playwright E2E | Isolated full-stack E2E | **NOT_RUN** | Not executed in this local pass; target for CI 19/19 run |
| External Web Push, YooKassa, v143 VC++, Hyper-V VM Logon | External / VM gates | **BLOCKED_ENVIRONMENT** | External services / VM not present |
