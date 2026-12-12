# Platform roadmap

[Русский](PLATFORM_ROADMAP.md) · English

Each section describes the current ownership boundaries and acceptance criteria. The [release criteria](../operations/READINESS.en.md) apply across the platform.

## Module boundaries

Core manages people, accounts, organizations, permissions and settings. Commercial owns subscriptions, payments, invoices and deployments in a separate database. Education and DeviceManagement are opt-in. Activity, Chat, Notifications, Realtime, Storage, Media and Workspace are installed independently of Education. [Data model](../core-data-model.en.md) · [Schemas and migrations](../architecture/DATABASE.en.md)

Verify a clean Core installation, enabling Education later and upgrading with historical data. Repeating a migration run must preserve data and schema structure. After changing a table, also verify catalogs that reference it.

## Payments and notifications

Commercial publishes financial events. Core reads the M2M feed after both sides confirm the recipient. Modules share an inbox, Realtime and a Web Push queue. [Commercial](../architecture/COMMERCIAL_CONTROL_PLANE.en.md) · [Notifications](../architecture/NOTIFICATIONS.en.md) · [Realtime](../architecture/REALTIME_ARCHITECTURE.en.md)

- Exercise concurrent provider responses and reconciliation, event replay and restart after recording a result. A failure must increment the counter only once per renewal attempt.
- Distinguish normal expiry from a failed payment. One expiration must produce one expiry notice. Keep the original transaction currencies in analytics.
- Verify consent and membership revocation before delivery, cursor recovery after failure and Web Push delivery on Android and in an installed iOS web app.

## Messenger and files

Messenger uses `/api/chat`, the `chat` schema and shared attachment components. Cloud Drive uses Storage and Media for list and grid views, uploads, previews and playback. [Chat](../architecture/CHAT_ARCHITECTURE.en.md) · [Media](../architecture/MEDIA_ARCHITECTURE.en.md)

- During upgrades with historical data, reconcile participants, messages, attachments, reactions and read positions before dropping the former Education tables.
- Use multiple sessions to verify WebSocket recovery, access revocation, scroll position during history and media loading, and keyboard access to replies and reactions. Retrying uploads and switching views must preserve a single player.

## Lessons, assignments and calendar

Education owns scheduling, attendance, homework and the journal. Activity owns versions, assignments, attempts and grading. The shared `AppCalendar` provides day, week, month and agenda views for teachers, students and parents. Teachers also have a year view. Date and range selection use `AppTemporalPicker` and `AppDateRangeField`. [Education](../architecture/EDUCATION_BACKEND.en.md) · [Activity](../architecture/ACTIVITY_ENGINE_V3.en.md) · [Assessment](../architecture/ASSESSMENT_ARCHITECTURE.en.md)

- Concurrent draft saves and publication must preserve the published snapshot and existing attempts' version references. Trashed items must be excluded from the catalog and new attempts.
- Before retiring historical tables, reconcile identifiers, versions, results, homework links and remaining readers, including Realtime and personal data processing.
- Show every lesson overlapping the selected period in the account time zone, including lessons starting the previous day. Load progress for the visible dates. Check day boundaries and parental access when switching children.

## Shared interface

Collections, forms and settings use [shared components](../frontend/README.en.md#design-and-local-resources). Permissions and context determine the available actions.

Verify search across all accessible records, including those beyond the first page. Preserve the query when opening global search from an empty result. Prevent duplicates while actions on different rows are in flight and discard results from the previous organization when switching context.
