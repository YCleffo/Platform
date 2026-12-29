# Workspace — dashboard, search, operations and trash

[Русский](WORKSPACE_ARCHITECTURE.md) · English

Workspace combines data from multiple modules on the dashboard and in search. It stores display preferences, the operation log and trash entries. Each module’s permissions determine access to its resources.

[HTTP contract](../../contracts/openapi/workspace.yaml) · [Provider registration](../../apps/backend/config/common/di/workspace.php) · [Data model](../database/workspace/Workspace_v1.dbml)

## Session and organization selection

- All `/api/workspace` methods use the shared Core session. `GET /context` returns active memberships, `availableModules` and `notificationsAvailable` without requiring a selected organization or `workspace.use`. Module readiness and permission to perform an action are separate checks.
- The context lists modules available to the account or any of its active memberships in `availableModules`. An account denial applies in every organization. Dashboard modules and widget data reflect only the selected organization.
- Once it resolves the organization, the client requests [Core capabilities](CORE_INVARIANTS.en.md) through `GET /api/auth/me/capabilities`. Menus, direct Workspace tool links and commands use the intersection of permitted modules and `availableModules`. Drive requires `media`. Activity and Education catalogs respect the typing trainer flag. Calls require Chat and Realtime, with separate checks for audio and video. Features stay closed while the response is pending or invalid.
- The `/modules` directory displays only configured installation limits, including zero. When the organization changes, the client clears previous limits and module permissions, cancels the previous request and loads capabilities for the new context. Components share the response. The server still authorizes each operation.

After a student or parent invitation is accepted, the client refreshes permissions through `/api/auth/me` and memberships through `/api/workspace/context`. It discards responses requested before activation. If the connection drops after confirmed activation, only the reads are retried.
- Other organization requests require an account linked to a person, active membership and `workspace.use`. Clients send the UUID in `X-Platform-Organization`. The API also accepts `X-Education-Organization` and `organizationId` in the query string or body for compatibility. Explicit values must agree. Missing or conflicting context returns `400`. An invalid UUID returns `422`.
- `GET /preferences` without an organization reads the account’s personal preferences. In this case `PUT /preferences` requires `scope=global`. In a selected organization, the local value takes precedence for the same key in `preferences`, while `items` retains both records.
- When the user or organization changes, the client clears the previous view and discards late responses and events. `401 auth.required` requires sign-in. `403` means access was denied. If session verification is temporarily unavailable, `503 auth.login_unavailable` lets the client preserve the session and offer a retry.

## Dashboard and permissions

`GET /dashboard` returns `roleContext`, `availableModules`, `summary`, `widgets`, `quickActions` and up to 20 recent events in `recentActivity`. A failed optional provider appears in `unavailableProviders`. An access check failure aborts the request. The dashboard, search and trash registries use installed providers. Personal Drive and core Workspace features remain available when Education is disabled.

The server renders widget titles and quick action labels in the [request locale](INTERNATIONALIZATION.en.md). The notification widget and activity feed share the same heading. Each `notifications.unread` item includes that heading in `displayTitle` and keeps the subject the reader can access in `title`. Family mode and loss of access to a resource hide the original text. Device alerts expose the localized status in `badge` and the code in `status`. The client requests the dashboard again on a language switch and discards late responses.

`core.admin`, `core.superadmin` and `workspace.manage` set `roleContext.isOrgAdmin` and allow users to manage their organization’s trash. Each module checks its own permissions separately. Education determines teacher, student and parent roles from current relationships.

| Source | Access and destinations |
| --- | --- |
| Core | `core.organization_memberships.read` permits counting accessible members. `core.persons.read` grants access to the directory at `/admin/persons`. A user’s own profile is at `/admin/profile`. The route `/admin/organizations` requires `core.organizations.read`, and `/admin/privacy/registry` requires `core.privacy.read`. |
| Drive and documents | `WorkspaceMediaFiles` checks access to personal files for `/drive?assetId=…`. `WorkspaceDocuments` reads student documents with an active student link and `education.student.use` for `/student/documents?fileId=…`. Reading the dashboard does not provision storage. |
| Chats and notifications | `chat.use` and active room membership determine which messages are visible at `/chat/{roomId}?messageId=…`. Notifications require `notifications.use`, service readiness and a check of the recipient or selected child. |
| Activities | `activity.use` and the resource policy govern access to `/activities/{id}/run` and `/activities/studio/{id}`. Creating an activity at `/activities/studio` requires `activity.create`. |
| Education and devices | `education.access` is combined with checks for the specific group, assignment or student. For `/devices?deviceId=…`, Education and Device Management must be enabled. The current account must have `education.devices.manage` and own the device in the organization. |
| Operations and trash | The dashboard counts all active operations, shows up to 10 records and links to `/workspace?panel=operations` and `/trash`. |

The `view=student` option requires the user’s own student link, `education.student.use` and the `education.student` widget. The `studentId` parameter selects a child the parent can access and requires `education.overview`. Combining both parameters returns `422 invalid_input`. Only Education and notifications participate in these views. A missing required widget returns `403`. An Education failure aborts the request. Links for the selected child preserve `child` and `organization` when opening the parent area.

## Search

`GET /search` trims leading and trailing spaces, uses the first 200 characters of `q` and returns an empty result for a blank query. `scope=organization` and `current_org` restrict search to the current organization. `global` and `all` cover accessible organizations. The client navigates using the result’s `organizationId` and `route`.

Search runs providers available in the selected organization. It checks the modules required by each source in every organization being searched. Providers apply access checks before counting `facets` and `total`. The combined sort order is `score DESC, updatedAt DESC, id ASC`. Clients can page through the first 200 matches across all providers using `offset` and `limit`. The `total` field counts matches before the cap, while `hasMore` respects that cap.

Search renders system labels in the [request locale](INTERNATIONALIZATION.en.md). Either the Russian or English section name matches regardless of the interface language. File names, messages and authored descriptions retain their original text. When the language changes, the client cancels the previous request and reloads the results.

The `/search?category=documents` filter combines personal Media files and student documents in Storage. Search retains `category=files` for Storage alone. In trash, `category=files` includes both types and `category=documents` selects only `media.asset`.

The client carries the organization from each search result or dashboard in the `workspaceOrg` query parameter for scoped links. After sign-in it checks membership against `/context`, then opens the resource through its owner’s API. The parameter does not grant access. Parent pages use `child` and `organization`. Links to destinations absent from the current build are disabled. Closing the viewer removes only `assetId`, `fileId` or `deviceId` from the URL. The client preserves `workspaceOrg`, other query parameters and the fragment. Reloading keeps the viewer closed.

## Execution and operation history

`POST /actions/execute` runs `workspace.preference.set`, `notifications.mark_read`, `notifications.archive`, `trash.move` and `chat.pin`. The `trash.purge` and `trash.empty` actions require `confirmDangerous=true` or its compatibility alias `confirmed=true` and cannot be deferred or undone. The API distinguishes `422` errors using `unsupported_action_key`, `confirmation_required` and `action_mode_not_allowed`.

| Mode | Confirmed result |
| --- | --- |
| `immediate`, `background` | The action runs in the request. Success returns `completed`. |
| `confirmed`, `irreversible` | Explicit confirmation is required. Execution returns `completed` on success. |
| `reversible` | The change takes effect immediately. For 10 seconds, `undoable` can transition to `undone`. When the deadline passes, the operation becomes `committed`. |
| `deferred` | The operation starts as `pending`. The `delaySeconds` field accepts 1 to 86400 seconds and defaults to 15. The worker checks permissions again and executes the action. |

The `workspace_operations_process` job runs every 5 seconds by default. It claims due operations using `FOR UPDATE SKIP LOCKED` and recovers unfinished `running` operations. The worker verifies that the account is active and linked to the same person, then checks membership, current roles and access to the resource. The browser tab can be closed. The change, status, audit entry and outbox record commit together. A temporary failure rolls back the transaction. A definitive rejection produces `failed` and an `errorCode`.

Undoing a preference change compares the owner, scope, key, identifier, value and `updated_at` with microsecond precision. An intervening write returns `409 operation_conflict` even if it restores the previous value. Notification operations retain only the records they actually changed. If any cannot be restored, the entire undo rolls back.

`GET /operations` returns history for the current account and person in the selected organization. The first group contains `pending`, `running` and `undoable` operations before their `undoDeadline`, followed by all other records. Both groups use `created_at DESC, id DESC`. The client uses `offset` and `hasMore` for pagination and checks `canCancel` and `canRetry` before offering actions. Only deferred operations with status `failed` or `cancelled` can be retried.

`POST /operations` accepts `media.upload`. For `media.asset`, supply the `entityId` of an owned asset or the `operationId` of a previously linked operation. [Media](MEDIA_ARCHITECTURE.en.md) confirms the state. A mismatch returns `409 operation_status_conflict`. Within the same transaction, `MediaUploadObserver` maps `READY`, `CANCELLED` and `EXPIRED` to `completed`, `cancelled` and `failed` respectively. For `workspace.upload`, the client sends the UUID of a completed batch. Repeated registration preserves a single private history entry without file names or arbitrary data.

## Trash

Trash renders activity, media and homework labels from metadata in the request locale. The client reloads the trash page when the language changes. The stored metadata and operation history stay intact.

When names collide, Workspace suggests an available name with a suffix in the account language of the person restoring the item. File paths retain the directory and extension. Without a conflict the original name stays intact.

`GET /trash` enforces ownership and organization management scope. Supported types are `media.asset`, `storage.file`, `activity.definition` and `education.homework`. Both `activities` and `tests` select activities, and `homework` selects assignments. Reads also accept `activity.item`. The `category` and `entityType` filters apply together. Incompatible values yield an empty page with `total=0` and `hasMore=false`.

The client distinguishes the trash entry identifier from the underlying resource’s `entityId`. The `thumbnailAvailable` flag reflects the owner’s access to the Media thumbnail. On `409 restore_conflict`, the client displays `error.meta.suggestedName` and repeats the restore with `renameOnConflict=true` after the user agrees.

`POST /trash/empty` and `trash.empty` clear only the current user's personal trash in this organization, including for administrators. Visibility of other members' items does not expand this scope.

`POST /trash/empty-organization` requires active membership in the selected organization, an active `core.admin` or `core.superadmin` role, an explicit `workspace.trash.empty_organization` grant through an active role and `confirmed: true`. Neither `workspace.manage` nor implicit superadmin privileges can substitute for those requirements. The migration does not grant this permission to any role. Only items marked `trashScope=organization` by their provider are purged. The same transaction records `workspace.trash.organization_emptied` with actor, organization and item count.

Only a provider that verifies organization ownership can set `payload.trashScope=organization`. Activity sets this marker when trashing an active built-in catalog entry without an author or author account. Organization visibility and publication alone do not establish ownership. Entries without the marker, including pre-existing entries, remain personal to the user who trashed them. Unknown marker values exclude an entry from both bulk operations.

Both operations cover their entire scope regardless of page filters. A PostgreSQL cursor reads a snapshot in batches of 200 rows. Entries added later remain in trash. Physical cleanup runs after commit and applies only to objects without remaining references. The default retention period is 30 days. The `workspace_trash_cleanup` job processes expired entries hourly.

Media and Storage providers queue physical deletion together with the metadata change. [Storage](../operations/STORAGE_02.en.md) rechecks references and processes pending deletions after failures.

## Events and recovery

[Realtime](REALTIME_ARCHITECTURE.en.md) checks `realtime.connect`, current membership and `workspace.use` when delivering Workspace events on the private `user:<person>` channel and when reading history before applying the page limit. Revocation stops Workspace events while preserving other authorized events.

The operations center, Drive and other consumers share `subscribeUserEvents` for the selected organization. It works with chat closed or notifications unavailable. Selecting the organization triggers the initial read. Reconnection reconciles the operations list with the server. Losing `workspace.use` clears the history and removes the operations subscription.

- `workspace.operation.updated` carries the operation identifier, organization, action, resource type and identifier, mode, status, `revision`, deadlines, available actions and error code. It omits the original `payload` and `result`, person and account identifiers, including when replaying earlier events.
- `workspace.trash.updated` includes `action` and, when applicable, `trashId` or `purgedCount`. Supported actions are `moved`, `restored`, `purged` and `emptied`.
- The client compares each operation’s `id` and `revision`. After reconnecting, it requests current data over HTTP.
