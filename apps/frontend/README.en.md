# Platform frontend

[Русский](README.md) · English

The Vue 3 and TypeScript frontend uses the [shared Platform sign-in, profile and navigation](../../docs/frontend/README.en.md). User permissions determine access to Core administration, Commercial features, the operator console and optional modules such as Education.

Education is off by default. Routes such as `/education/login`, `/today`, `/calendar`, `/people`, `/messages`, and `/more` require `VITE_EDUCATION_ENABLED=1`, server-side `EDUCATION_ENABLED=1`, migrations, module activation, and a teacher assignment. See [Education setup](../../docs/architecture/EDUCATION_BACKEND.en.md). `npm run test:e2e:education` requires an isolated disposable Core environment with synthetic data.

## Development and checks

```bash
npm ci
npm run dev
```

Vite listens on `http://localhost:5173`. It reads `BACKEND_PORT` (default `8080`), `CONTROL_PORT` (`8090`) and `LIVEKIT_SIGNAL_PORT` (`7880`) from the root `.env`. To point it at other servers, set the overrides in `apps/frontend/.env.local` and restart Vite. [Configuration example](.env.example)

| Path | Destination | Override |
| --- | --- | --- |
| `/api/control` | Commercial | `VITE_COMMERCIAL_PROXY_TARGET` |
| All other `/api` routes and `/health/live`, `/health/ready`, `/health/storage` | Core | `VITE_CORE_PROXY_TARGET` |
| `/ws` | Core address with the `ws` or `wss` scheme | `VITE_REALTIME_PROXY_TARGET` |
| `/livekit/rtc` and its subpaths | LiveKit with the `/livekit` prefix removed | `VITE_LIVEKIT_PROXY_TARGET` |

For HTTPS, supply both `VITE_HTTPS_KEY` and `VITE_HTTPS_CERT` as file paths. Use `VITE_ALLOWED_HOSTS` for a comma-separated list of additional host names. Vite reads these three variables directly from its process environment. Keep private key contents, passwords and tokens out of `VITE_*` variables.

For a standalone Commercial deployment, set `VITE_CORE_BRANDING_ENABLED=0` before running Vite or building. The app uses the bundled name and mark. A combined deployment loads these from Core's `/api/branding` route.

```bash
npm run check:icons
npm run check:tokens
npm run check:styles
npm run check:i18n
npm run typecheck
npm run lint
npm run format:check
npm test
node --test scripts/*.test.mjs
npm run build
```

Use the Prettier version pinned in `package-lock.json` through `npm run format`. Multiline Vue tags put each attribute and the closing bracket on separate lines. The shared configuration is `.prettierrc.json` and editor recommendations are in [`.vscode/extensions.json`](../../.vscode/extensions.json).

Open the repository root in VS Code and enable Vue (Official). Use the workspace TypeScript from `apps/frontend/node_modules` with Native Preview off. `npm run typecheck` checks components and tests with `vue-tsc`. Without Vue support, TypeScript cannot resolve component props in `.vue` files. To switch an open workspace, run `Developer: Reload Window` and `TypeScript: Select TypeScript Version → Use Workspace Version` if needed.

Appearance settings are available at `/settings` and `/settings/appearance`. Checks that open `/__dev/components` require `npm run dev` or a build in `test` mode. Production builds omit this route. For checks without demo components, you can use `npm run preview`. Point `BASE_URL` at the running server.

The production build includes [third-party notices](../../THIRD_PARTY_NOTICES.en.md) at `/third-party-notices.txt` and licenses for bundled packages at `/licenses/dependencies.json`.

```bash
node scripts/verify-appearance.mjs
node scripts/verify-menus.mjs
node scripts/verify-ux.mjs
node scripts/verify-accessibility.mjs
node scripts/verify-responsive.mjs
node scripts/verify-billing.mjs
node scripts/verify-core-security.mjs
node scripts/verify-core-profile.mjs
npm run verify:typography
npm run verify:workflows
npm run test:workbench-contracts
```

These checks do not modify working server data. The UX check captures screenshots and checks for leaked global listeners when reopening controls. The accessibility check uses axe-core and includes WCAG A and AA rules. Real account, invitation, recovery, and MFA flows run only in isolated disposable CI environments. Commercial recovery pages are `/forgot-password`, `/reset-password?token=…`, and `/resend-verification`. Unknown paths return a localized 404.

## Load and assets

`npm run test:load` uses `LOAD_PROFILE=smoke|standard|stress`, visible isolation settings, and a random isolation proof. Before running it, apply `scripts/ci/seed-load-catalog.sql` with psql from the repository root to the **disposable Commercial database only**. Another database name is rejected.

Smoke uses 1 and 5 concurrent requests for 5 seconds. Standard uses 1, 5, 20, and 50 for 15 seconds. Stress adds 100. The four GET routes require a live token and nonempty data. Every stage and route requires an error rate of no more than 1% and p95 of no more than 1000 ms. JSON is written under `screenshots`. These are isolated test thresholds, not a production SLO.

Fonts and SVGs are local. `npm run generate:icons` builds the sprite from `src/shared/Solar icons/` and `src/shared/ui/icons/svg/`. The SVG filename and symbol map is in `scripts/generate-icons.mjs`.

## Core sign-in and security

Use `/login` for personal sign-in and `/admin/login` for an organization account. `platformSession` links the profile to its workspace using a verified identifier and keeps the shared interface across routes. Each API validates its own session. `npm run test:e2e:platform-session` exercises single sign-in and revocation against both APIs in an isolated environment. The scenario also checks [cookie-free sign-in](../../docs/architecture/AUTHENTICATION_AUTHORIZATION.en.md), a shared profile, single-use redemption and session refresh.

Core activation and recovery routes include `/activate`, `/password-reset`, `/mfa-recovery`, `/admin/forgot-password`, and `/admin/mfa-recovery`. `node scripts/verify-core-auth.mjs` uses mocked HTTP responses. The real `npm run test:e2e:core-auth` job uses isolated API and SMTP services with `APP_URL`, `CORE_API_URL`, `MAILPIT_URL`, `CORE_TEST_CONTAINER`, a test password, and an isolation proof checked through Core and the frontend proxy. See `core-auth-browser` in [`ci.yml`](../../.github/workflows/ci.yml).

At `/admin/security/mfa` and `/admin/security/sessions`, `npm run verify:core-security` checks dialogs with stubs at `BASE_URL`. It covers narrow screens, Russian and English, light and dark themes, 140% text, QR and manual secrets, an invalid code, recovery codes, session revocation, and expired recent authentication. It is not a full live MFA test.

`npm run test:e2e:core-security` uses the isolated environment above for actual single-session and other-session revocation, TOTP enrollment, code replay rejection, new recovery codes, MFA sign-in, disabling MFA, and expiry of recent authentication. Test secrets stay in memory. CI uses a disposable TLS certificate, with its trust exception limited to the test request context.

## Core profile and consent

Signed-in users can open `/admin/profile` and `/admin/profile/consents` without administrative privileges. The API stores language, time zone and six schema-v2 settings. Users can discard changes and must confirm resets. Browser-local `/settings` are stored separately. Users can grant consent after reviewing a document published in Core. When the text is unavailable, history and permitted withdrawals remain available. The section shows an empty state when there are no documents or decisions.

`npm run verify:core-profile` uses synthetic responses to cover version changes, unavailable documents, withdrawal, history and an empty registry. In CI, `npm run test:e2e:core-profile` runs in a disposable environment with Core, PostgreSQL and Redis. It covers saving and resetting settings, reviewing a registered document, granting and withdrawing consent, concurrent partial PATCH requests and signing in again. Never run this scenario against a working database.

## Passkeys and external accounts

Manage passkeys and external accounts at `/admin/security/passkeys` and `/admin/security/identities`. Sign in with a passkey at `/admin/login`. WebAuthn requires a secure context. The default local relying party and origin use **http://localhost:5173**. `127.0.0.1` is a different origin and is not interchangeable. Compose passes `AUTH_WEBAUTHN_RP_ID`, `AUTH_WEBAUTHN_ORIGINS`, `AUTH_WEBAUTHN_RP_NAME`, and the challenge TTL. Arbitrary origins are not accepted. [Passkey contract](../../contracts/openapi/auth-passkeys.yaml)

Google and Telegram linking uses a separate window. The initiating session remains in memory. The popup receives neither tokens nor an `opener`. The callback sends one one-time code over a same-origin BroadcastChannel. The backend checks the account, session, `state`, and PKCE. The app localizes blocked-popup and cancel errors. It renders email and name as text and does not load external avatars. Callback routes are `/auth/callback/google` and `/auth/callback/telegram`.

`npm run verify:core-credentials` covers mocked HTTP and Chromium's virtual authenticator. `npm run test:e2e:core-credentials` uses isolated Core, PostgreSQL, and Redis for cryptographic checks, last-sign-in-method protection, recent confirmation, and signing in after changing methods. The OIDC transport is synthetic. It does not test live Google or Telegram accounts or physical keys. Isolation and cleanup are mandatory.

## Core personal data

At `/admin/profile/privacy` and `/admin/profile/privacy/:id`, a user can submit for themselves or under an active representation. Every action checks permission. Statuses and deadlines come from the API. The shared full-screen dialog downloads the exact JSON without reserialization. Delivery is one-time. Network errors do not automatically retry the GET. The document remains in page memory only until navigation or logout.

`npm run verify:core-privacy` checks mocked HTTP, responsive layout, axe, denials, and timeouts. `npm run test:e2e:core-privacy` uses actual isolated Core, PostgreSQL, and Redis for self-service and representative submission and delivery, isolation and revocation, stored SHA-256 and size, and 100 authorized reads at concurrency 20. It requires mutation guards, isolation proof, and `CORE_TEST_CONTAINER`. `CORE_PRIVACY_BROWSER_FIXTURE=1` applies only to the disposable environment. Its operator name/address and two processing disclosure purposes are synthetic. [Privacy contract](../../contracts/openapi/core-privacy.yaml)

Operator pages `/admin/privacy` and `/admin/privacy/requests/:id` use server filtering and pagination. Separate forms handle offline intake, stages, evidence, corrections, extensions, and restrictions. Contact data belongs to the subject. Purposes come from the backend registry. Operators may deliver only for verified offline requests. Online delivery is to the subject or representative. There is no manual completion shortcut.

`npm run verify:core-privacy-operator` checks mocks, locales, responsive layout, axe, permissions, and errors. `npm run test:e2e:core-privacy-operator` tests isolated actual services for intake, corrections, deadlines, blocks, termination, original responses, and Redis presence. Presence requires a saved opt-in, a visible tab, and connectivity. Disabling it or signing out stops it. The client ID is in memory. A one-time OAuth marker carries it across redirects in `sessionStorage` and is cleared after checking state. Tokens and PKCE secrets are not persisted. TLS Vite negotiates HTTP/1.1 for the proxy without weakening certificate checks; ordinary dev uses port 5173.

## Configuration and shared components

`npm run verify:core-configuration` checks module, setting, and flag forms, public preview, stubs, responsive layout, axe, permissions, and errors. Its E2E counterpart, `npm run test:e2e:core-configuration`, uses isolated real Core, PostgreSQL, and Redis for operator MFA, publication, module lifecycle, typed operations, and a read batch. [Frontend architecture](../../docs/frontend/README.en.md)

Mobile cards have size tokens and fields avoid iOS auto-zoom. `AppDisclosure` is the shared disclosure. `AppBreadcrumbs` compresses the path and opens hidden levels. `AppDialog` owns the title, actions, scrolling content, and footer. `AppJsonResponseDialog` displays JSON.

`AppInput` types `date`, `time`, and `datetime-local` use `AppTemporalPicker` for locale, typing, keyboard, bounds, step, disabled/read-only, and nested interactions. The model stores local ISO calendar time. API forms convert time zones at the boundary. See `/__dev/components`. `npm run verify:mobile-components` checks widths 320, 393, and 1440, accessibility, nested Escape/focus, and nonexistent DST times.

## Billing and operators

`npm run test:e2e:billing` runs a real free Commercial lifecycle over HTTP, PostgreSQL, SMTP, and MFA, from profile and invoice/payment to activation, reload, stopping auto-renewal, and immediate cancellation with permissions. It requires isolation markers, `APP_URL`, `CONTROL_API_URL`, `MAILPIT_URL`, `E2E_PASSWORD`, and a separate Compose project. The fixture checks the database name and labels before seeding. CI uses reset disposable data. It does not test paid or sandbox YooKassa.

`npm run test:e2e:paid-billing` and `npm run test:e2e:operators` need a disposable environment, mutation guards, and isolation proof. Browser CI sets `COMPOSE_PROJECT_NAME` to a name other than `platform` and uses `compose.browser.yaml`. HTTP, PostgreSQL, SMTP, MFA, and gateway interactions are real with a synthetic external payment transport. Production images do not contain the test transports or seed commands.

`npm run test:e2e:periodic-billing` covers paid downgrades, renewal after failure, backoff, grace periods, and late payments after access expires. `compose.billing-clock.yaml` and `BILLING_TEST_CLOCK_DIRECTORY` give PHP and PostgreSQL a shared read-only libfaketime clock. Host time, working services, and financial dates are not rewritten. Console handlers and seed commands use `/opt/platform-test/entrypoint`, just like HTTP. `scripts/ci/billing-clock-start.sh` starts the environment for `Billing · renewal and recovery`. It needs no real provider secrets.

`npm run test:security-dependencies` checks bounded glob/minimatch behavior, cancellation, and normal consumers in a restricted subprocess. CI runs it outside Vitest after the dependency audit.
