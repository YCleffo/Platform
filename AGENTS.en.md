# Platform — instructions for AI assistants

[Русский](AGENTS.md) · English

These instructions apply across the repository. Define the expected outcome, scope, and acceptance criteria for each task. Do not impose an order of work, intermediate reviews, or delegation unless the outcome depends on them.

## Architecture and reuse

- Platform is one modular product. Every shared feature, entity, layout, and behavior has one owner, one contract, and one canonical implementation. Change shared behavior in one place for all consumers.
- Reuse and extend existing implementations. Within scope, fix the root cause, migrate affected consumers to the shared implementation, and remove duplicates after migration. Do not add unjustified fallbacks, legacy paths, wrappers, or abstractions. Preserve user changes.
- See [modularity](docs/architecture/MODULARITY.en.md) and [Core invariants](docs/architecture/CORE_INVARIANTS.en.md) for boundaries and data ownership. Core runs without optional modules. Core and Commercial use separate databases. Access other modules only through public APIs, application ports, or events, never through another module's tables or internals.
- Extend Auth, Accounts, Organizations, RBAC, Messenger, Realtime, Storage, Media, Notifications, Search, Calendar, Trash, Assessments, Activity Engine, Billing, and Platform Agent in their owning modules. Do not copy them into consumers.
- When changing a boundary, update implementation, DTOs, `contracts/openapi/` or `contracts/events/`, the frontend client, documentation, and compatibility checks together. Version breaking contract changes. Remove an old version only when it has no consumers and no remaining compatibility requirements.

## Frontend

- Use one template per page type across Core, Education, and Commercial. Use `apps/frontend/src/shared/ui/`: `AppPage`, `AppPageHeader` (the only `h1`), `AppPageSection`, `AppCollectionPage`, `AppEntityPage`, `AppFormPage`, `AppSettingsPage` / `AppSettingsSection` / `AppSettingsRow`, `AppDataTable`, `AppToolbar`, and `AppTabs`.
- Before adding a component, look for the workflow in `shared/ui` and the owning module. Inspect production Vue views, routes, and callers for the same user action. Pass permission and data differences to the shared component. When introducing a shared workflow, migrate all equivalent callers found in the audit to one implementation.
- Remove an obsolete component, temporary stub, or wrapper after checking direct and dynamic consumers, including routes. Move applicable behavior tests to the canonical component. Remove checks that cover only the retired implementation.
- Pages pass data, permissions, actions, and specialized content through typed props, slots, and emits. The template owns markup, styles, responsive layout, accessibility, and shared behavior. Do not introduce a JSON UI engine, duplicate templates, or module-specific branches within a template.
- Settings reuse shared sections and rows. Collections reuse search, filters, tables, sorting, bulk actions, and pagination where needed. Forms reuse fields, errors, saving, duplicate-submit protection, and unsaved change protection. Business validation stays in the module.
- Messenger, Drive, Player, Assessment Constructor/Runner, Typing Arena, and Classroom may have specialized workspaces. They still use the common design system. Preserve layouts, panels, and players when navigating within the same context. Avoid flicker, reinitialization, and unnecessary state resets.
- Reuse API clients, stores, composables, and Realtime. Give each entity one state source. Do not duplicate requests or sockets, replace Realtime with constant polling, or load an entire collection when server-side search exists. Clear old state and ignore stale responses when the user or organization changes. Clean up subscriptions, timers, listeners, and requests. Use shared loading, empty, search empty, error, offline, access denied, disabled, and success states instead of blank screens or endless loading.
- Use only Solar Linear icons through `AppIcon` and `shared/ui/icons`. Do not embed SVGs or add icon libraries. For new icons, use a local source under `apps/frontend/src/shared/Solar icons/`, update `apps/frontend/scripts/generate-icons.mjs`, and run `npm run generate:icons` and `npm run check:icons`.
- Use `AppIconButton` or `AppButton` with `icon` and a localized `label` for compact, recognizable actions. Give a native icon control or link `aria-label` and `v-tooltip="true"`. Tooltips are accessible on focus, and the main touch flow is understandable without hovering. Keep visible text for submissions, confirmations, and less obvious actions.
- Use semantic tokens in `apps/frontend/src/shared/styles/`: `--surface` / `--surface-hover`, `--accent` / `--accent-hover` / `--accent-pressed` / `--on-accent`, and related text and border tokens. The palette is calculated in `apps/frontend/src/app/theme/palette.ts`. Use local styles only for unique layout. Do not bypass shared styles with internal classes, `:deep()`, `!important`, local token overrides, or fixed colors. Use `--theme-transition` and `--motion-*`; honor animation preferences and `prefers-reduced-motion`. Do not use `transition: all`.
- Put user-facing text, errors, and accessible names in the RU and EN dictionaries. Use shared formatters for dates, times, numbers, currencies, sizes, and intervals. From `apps/frontend`, run `npm run check:styles` for style changes and `npm run check:i18n` for text changes.
- Check affected UI at 320 CSS px, with text at 140%, on mobile and desktop, in light, dark, and custom palettes, and with animations disabled. Check contrast, keyboard use, Tab, Escape, Enter, visible focus, focus management, and accessible names. Prevent horizontal page overflow. Use shared scrolling for inherently wide tables.

## Security, data, and reliability

- Enforce RBAC, ACL, and tenant isolation for every server operation and resource. Fail closed if critical configuration or access checks fail. Check the permitted case and relevant denials, including another resource or organization, a substituted ID, missing permissions, a revoked session, a role change, or membership removal. Prevent leakage through API, Realtime, search, notifications, Storage, Media, caches, and diagnostics.
- Change a schema through a new module migration. Do not edit applied migrations, reset a working database, or erase history outside the product lifecycle. Check clean installs, upgrades with data, reruns, constraints, FKs, uniqueness, indexes, and application and migration privileges. Enforce database invariants with constraints. Generate JSON catalogs and DBML from the actual schema. See [Safe database upgrades](docs/operations/SAFE_DATABASE_UPGRADE.en.md).
- Make background jobs, cross-service events, and financial operations idempotent. Reuse outbox, inbox, reconciliation, and retry. Check concurrency, repeats, out-of-order delivery, failures before and after commit, lost responses, and recovery after restart. If the result is unknown, check the source of truth before repeating an irreversible operation.
- Sequence or identity IDs do not prove commit order. Cursors and deduplication must not hide lost events. Do not use floating-point arithmetic for money. Redelivery must not cause duplicate charges, refunds, or activations or corrupt financial history.

## Checks, environment, and CI

- Add regressions for fixed defects and guard against confirmed architectural duplicates. Check the changed contract or behavior and all affected consumers of the shared implementation, including typical pages. Run targeted checks during development and the agreed full suite for the completed scope. See the [README](README.en.md#checks).
- Do not weaken tests, assertions, `scripts/ci` isolation, or browser scenarios. Do not replace real checks with stubs. Do not hide failures with longer timeouts, unbounded retries, `continue-on-error`, or special production code. Preserve coverage and parallelism of independent jobs.
- Use the canonical Docker configuration. Run integration, migrations with test data, load, recovery, and destructive tests in disposable isolated environments. Limit CPU, RAM, and browser workers. Stop your test processes and remove only verified temporary resources from your own work. Do not touch working services, other resources, or user applications without permission. Do not run a global Docker prune or keep permanent Compose duplicates.
- Reuse configuration. Add new environment variables to the corresponding example and documentation. Use synthetic test data. Keep secrets, live `.env` files, dumps, and personal data out of Git, logs, responses, and test environments. See [Environment](docs/operations/ENVIRONMENT.en.md).
- Commit and push only the agreed scope after checking the diff and status. After an authorized push, check GitHub Actions for the new SHA and fix confirmed CI problems. A required job still running, canceled, or skipped is not successful. Do not rewrite published history or force-push without separate authorization.

## Documentation and acceptance

- Update existing documents, contracts, DBML, catalogs, and guides wherever the system changes. Do not duplicate documentation.
- Do not create or commit AI work, audit, acceptance, test, or CI reports in any format, including sections inside existing documents. Standard fixtures, manifests, and required CI artifacts are exempt. Store diagnostic logs and temporary files outside the repository.
- The task is complete when the root cause is fixed, affected consumers use the canonical implementation, contracts and data are preserved, applicable checks pass, documentation is current, and temporary resources are gone. One unavailable check does not stop independent work within scope.
- Report the result in chat. State what was checked, what failed, and what was not verified. Give the concrete reason for a `BLOCKED` result. Link to the actual commit and CI run when applicable. Green CI alone does not mean production-ready.

## Efficient use of resources

- Audit the entire repository only when explicitly requested.
- Limit investigation to the current task.
- Use existing documentation and architectural decisions.
- Reread unchanged files only when necessary.
- Use subagents only when there is a clear need.
- Work independently by default.
- Run the affected module’s targeted tests first.
- Run the full test suite at integration milestones.
- Do not repeat successful checks unless the code has changed.
- Avoid endless cycles of auditing and refactoring.
- Expand the scope only when technically necessary.
- Do not create AI report files.
- Finish the task once the acceptance criteria are met.
- Never cut required checks to save resources.
