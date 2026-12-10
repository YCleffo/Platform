# Platform development plan

[Русский](PLATFORM_ROADMAP.md) · English

## Universal Messenger

Eureka Messenger uses `/api/chat`, `chat.*` and general file viewing tools. The feed opens at the current position, retains a anchor when loading history, does not shift the reader when receiving messages, and holds down the bottom when media or composer rises; replies, reactions, attachments, and contextual actions are available from the keyboard. Cloud Drive uses one media/store, general preview/upload, list and grid, retry for failed uploads, and context menu without duplicate players. In the accumulated history before deletion, Education migration compares participants, messages, attachments, reactions, and reading positions. The approval includes updating with historical data, several users in browser, WebSocket restoration, and permission check after access rejection. [Chat architecture](../architecture/CHAT_ARCHITECTURE.en.md) · [Media](../architecture/MEDIA_ARCHITECTURE.en.md)

## Notifications and Realtime

The shell opens a general panel and history. Modules use one API, a common Web Push queue and personal Realtime events. For delivering events of payment and subscriptions, it is necessary to connect the recipients Control Plane and Core with permission check for both accounts. Web Push verification on Android and iOS PWA remains a condition for release. [Notifications](../architecture/NOTIFICATIONS.en.md) · [Realtime](../architecture/REALTIME_ARCHITECTURE.en.md)

## Module boundaries

- Core manages identities, organizations, rights, settings, and general user services.
- Commercial manages subscriptions, payments, deployments, and billing. Educational data belongs to Education. [Commercial](../architecture/COMMERCIAL_CONTROL_PLANE.en.md)
- Financial notifications in the general inbox are directed only to the confirmed recipient for a specific installation. The source of truth for subscriptions and payments remains in Commercial. [Notifications](../architecture/NOTIFICATIONS.en.md)
- Education includes educational scenarios, Activities, student files, and class. Module deployment is optional. [Education](../architecture/EDUCATION_BACKEND.en.md)
- New panels and tables in all modules use common buttons with icons and positioned tooltips for compact actions. Education and Chat have been translated into common external appearance owners: AppButton/AppIconButton/AppCard/AppBadge/AppInput/AppDropdown/AppCheckbox/AppDialog; alternative `.edu-*` controls and patches of internal class shared UI have been removed. [Interface components](../frontend/README.en.md#design-and-local-resources)

## Education calendar

Date, time, and range are selected using common `AppTemporalPicker` and `AppDateRangeField` in a single date-only/timezone-aware calendar engine. The large Education calendar owns the schedule and available operations, while representations of day, week, month, and list use one data source and real categories. The time grid divides short, overlapping, and night events into half-open intervals and preserves the account timezone. [Interface components](../frontend/README.en.md#design-and-local-resources)
