# User preferences and Core privacy

[Русский](USER_SETTINGS_PRIVACY.md) · English

## Boundary of responsibility

`Core/AccountSettings` owns persistence, versioned defaults, field allowlists, deep PATCH merging, user authorization, concurrent writes and audit. Domain modules interpret their registered values. The store excludes arbitrary JSON, authentication state, RBAC, sessions and security settings.

`locale` and `timezone` remain in `core.accounts` and are changed via `PATCH /api/auth/me/preferences` to avoid creating a second source of truth.

## Storage and versioning

The `core.account_settings` table holds at most one row per account. Its `settings` field stores only explicit overrides. If there is no row, GET returns the defaults without writing to the database. The registry, API and PostgreSQL column default use `schema_version = 2`. [Core migration 044](../../apps/backend/migrations/sql/044_account_settings_schema_default.sql) changes only the default for new rows.

When reading version 1 data, `SettingsSchemaRegistry::upgradeStored()` removes the retired `privacy.profile_visibility` fields for `students`, `parents` and `colleagues`, preserving shared preferences. GET leaves the stored row intact. The next successful PATCH saves version 2 or removes the row if no overrides remain. Unknown versions are rejected.

PATCH merges nested fields and preserves adjacent keys. Setting a registered leaf to `null` removes that override and restores its versioned default. An explicit value equal to the default is still stored as a user choice.

## Core Registry, version 2

| Path | Type | Default |
| --- | --- | --- |
| `interface.animations` | Boolean | `true` |
| `interface.transparency` | Boolean | `true` |
| `notifications.browser` | Boolean | `true` |
| `notifications.sound` | Boolean | `true` |
| `notifications.email` | Boolean | `false` |
| `privacy.show_online_status` | Boolean | `false` |

Modules can extend the registry by supplying `AccountSettingDefinition[]` in the `accountSettingsDefinitions` parameter. Alongside booleans the registry supports enumerations, bounded integers and limited lists of typed values. The standard configuration registers the six fields above.

## API

- `GET /api/auth/me/settings` returns `{settings, schema_version}` with effective values computed from defaults and explicit overrides.
- `PATCH /api/auth/me/settings` accepts a nonempty JSON object up to 32,768 bytes and returns all effective values in the same format.
- Both routes require authentication. The server uses the account from the current identity. Neither route accepts another account ID in the path or body.

Validation rejects unknown namespaces and paths, wrong types, arrays in place of objects, prototype-related keys, excessive nesting and unknown versions. The registry excludes secrets and authentication settings.

## Concurrent writes and audit

The transaction locks the account in `core.accounts` with `FOR UPDATE`, reads the overrides, merges the patch and updates, inserts or deletes the row. This lock also serializes first writes, so two concurrent requests can update different fields without losing either change.

Changing an override or upgrading the stored version records `core.account_settings.updated` in the same transaction. The `metadata.changedPaths` list contains the affected paths. It is empty when only the version changes. The audit event omits the values themselves. Repeating the same PATCH on the current version creates no event.

## What is not included in the scope

Interface, specific legal documents, module business logic, and a separate administrative API are not within the responsibility of this layer. Persistent consent, notification rules, and temporary presence are described in [personal data of Core](PRIVACY_COMPLIANCE_CORE.en.md), [notifications](NOTIFICATIONS.en.md), and [presence](PRESENCE.en.md).
