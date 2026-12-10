# User preferences and Core privacy

[Русский](USER_SETTINGS_PRIVACY.md) · English

## Boundary of responsibility

`Core/AccountSettings` owns storage, default versioned values, validation of allowed fields, deep PATCH merging, user authentication, competitive logging, and auditing. Domain modules may interpret registered values, but do not receive arbitrary JSON space and do not store authentication state, RBAC, sessions, or security here.

`locale` and `timezone` remain in `core.accounts` and are changed via `PATCH /api/auth/me/preferences` to avoid creating a second source of truth.

## Storage and versioning

In `core.account_settings` at most one line per Account. `settings` only stores a sparse document of user-defined overrides. The absence of a line indicates a default value; GET does not create it. The current application version is `schema_version = 2`.

`SettingsSchemaRegistry::upgradeStored()` removes old overrides for Education in version 1, preserving common preferences. Unknown future versions are rejected.

PATCH deeply merges data, preserving adjacent keys. `null` is only allowed in a registered final field and removes the override, returning a versioned default value. An empty result removes the line. A explicitly provided value, even if equal to the default, is preserved as a user choice.

## Core Registry, version 2

| Path | Type | Default |
| --- | --- | --- |
| `interface.animations` | Logical | `true` |
| `interface.transparency` | Logical | `true` |
| `notifications.browser` | Logical | `true` |
| `notifications.sound` | Logical | `true` |
| `notifications.email` | Logical | `false` |
| `privacy.show_online_status` | Logical | `false` |

The registry also supports enumerations, integer ranges, limited typed finite lists for secure module extension. They are passed via `AccountSettingDefinition[]` in the dependency injection `accountSettingsDefinitions` parameter. Education can register paths `education.privacy.*`, but Core does not know them in advance.

## API

- `GET /api/auth/me/settings` returns `{settings, schema_version}` with default and user-defined values calculated.
- `PATCH /api/auth/me/settings` accepts a non-empty JSON object up to 32768 bytes and returns the same efficient contract.
- Both routes require authentication and take the account from the current security subject. No foreign Account is accepted either in the path or in the body.

Unknown spaces and paths, incorrect types, arrays instead of objects, keys related to the prototype, excessive nesting, and future versions are rejected. There are no secret spaces or security settings in the registry.

## Competitive entry and audit

The transaction first blocks `core.accounts` through `FOR UPDATE`, reads current overrides, combines data, and executes UPSERT/DELETE.. The same blocking serializes the first creation, so two PATCH requests for different fields do not lose each other's changes.

The change records `core.account_settings.updated` in the overall transaction. The audit only contains allowed changed paths and their user-defined values before/after; the full document and extraneous data are not copied. A repeat without a change in the override does not create audit events.

## What is not included in the scope

Interface, specific legal documents, module business logic, and a separate administrative API are not within the responsibility of this layer. Persistent consent, notification rules, and temporary presence are described in [personal data of Core](PRIVACY_COMPLIANCE_CORE.en.md), [notifications](NOTIFICATIONS.en.md), and [presence](PRESENCE.en.md).
