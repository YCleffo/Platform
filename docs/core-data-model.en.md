# Platform data model

[Русский](core-data-model.md) · English

The structure is determined by migrations and [PostgreSQL catalogs](database/README.en.md). All fields, NULL allowance, default values, and foreign keys are described in [reference guide](database/SCHEMA_REFERENCE.en.md). DBML does not replace SQL security constraints.

## Five different identities

`core.persons` describes a person. `core.accounts` is an account with a separate type, status, account details, and sessions. For a human Account, Person is required; service and system accounts do not use human login. A contact on a person record does not automatically become a login identifier.

`commercial.control_users` — Control Plane users with their email confirmation, sessions, and MFA. `commercial.commercial_accounts` — commercial clients; access is determined by membership. `core.organizations` — organizations within a specific installation. Matching email addresses, UUIDs or names do not establish identity.

On [personal sign-in](architecture/AUTHENTICATION_AUTHORIZATION.en.md#personal-platform-sign-in), Core receives a verified subject from the `platform` provider. The `core.auth_external_identities` record points to one account with a shared profile. Core uses `core.auth_sessions.external_session_ref` to verify the parent session through the API. Commercial accounts and memberships independently govern access to subscriptions and billing.

## Data owners

| Owner | Data | Record boundary |
| --- | --- | --- |
| Person / Account | People, contacts, account lifecycle, settings | API Core and application services |
| Auth / RBAC | Identifiers, account data, verification requests, sessions, access keys, MFA, roles and permissions | Authentication and permission verification scenarios |
| Organization | Organizations and membership | Permissions along with organization scope |
| Settings / Module | Module registry, settings, capability flags | Namespace names, permissions and secret restrictions |
| Privacy | Consent, representation, subject requests, deadlines, destruction prohibitions, storage, incidents, destruction and evidence | Orchestrators and information providers |
| Audit / Messaging | Audit, outbound and inbound queues | Business operation transaction, then background processor |
| PlatformRuntime | Installation identity, verified documents and processor states | Initialization, signature, sequence and scheduler |
| Commercial | Catalog, subscriptions, usage, invoices, payments, receipts, refunds, deployments and entitlement documents | Separate Symfony application and database |
| Education | Teachers, groups, students, family links, lessons, attendance, results, homework, educational file metadata and history | Optional `education` schema. Core account, organization, permissions and relationship to the student |
| DeviceManagement | Classrooms, computers, agent enrollment, keys, Windows sessions, commands and events | Optional `device_management` schema. Device key or teacher permissions |
| Activity | Activities, versions, question bank, assignments, attempts and attempt events | Activity checks access. Education links results to the journal and homework |
| Chat | Rooms, members, messages, edits, reactions and read receipts | Room membership and access to the room context |
| Notifications | Inbox items, preferences, push subscriptions and deliveries, billing consents and feed cursor | Recipient and current permissions. Financial events require a confirmed deployment binding |
| Realtime | Connections and event outbox | Channel authorization for the current account |
| Storage / Media | Spaces, file versions, synchronization, quotas, media assets, variants and processing jobs | Access to the object and its context. Object storage holds file bytes. Person stores the profile avatar |
| Workspace | Workspace preferences, operations and trash | Resource owners perform operations on their content |

Activity, Chat, Notifications, Realtime, Storage, Media and Workspace schemas ship with Core independently of Education. [Core and Runtime coverage](core-database-coverage.en.md) and [Education coverage](education-database-coverage.en.md) map tables to code. The existence of a table alone does not expose a read or write API. [Migration order](architecture/DATABASE.en.md) · [Education setup](architecture/EDUCATION_BACKEND.en.md)

## Immutable history

Published plan versions define the prices and features agreed at purchase. Subscriptions and issued invoices retain immutable snapshots. Later catalog changes cannot reprice an existing invoice. Monetary amounts use integer minor units in the specified currency. Repeated payment confirmations, provider notifications, refunds and worker restarts must preserve a single financial effect.

PostgreSQL stores durable records. Loss of Redis must preserve the payment history. Commercial has no direct access to the Core database. Core verifies signed entitlements for a specific deployment without access to the Commercial signing key.

[Process diagrams](processes/README.en.md) describe actions across services. Foreign keys describe relationships between rows within a database. See [release criteria](operations/READINESS.en.md).
