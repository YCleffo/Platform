# Data model Platform

[Русский](core-data-model.md) · English

The structure is determined by migrations and [PostgreSQL catalogs](database/README.en.md). All fields, NULL allowance, default values, and real external keys are described in [reference guide](database/SCHEMA_REFERENCE.en.md). DBML does not replace SQL security constraints.

## Five different identities

`core.persons` describes a person. `core.accounts` is an account with a separate type, status, account details, and sessions. For a human Account, Person is required; service and system accounts do not use human login. The Contact Person does not automatically become a login identifier.

`commercial.control_users` — users of the central office with their email confirmation, sessions, and MFA. `commercial.commercial_accounts` — commercial clients; access is determined by membership. `core.organizations` — organizations within a specific installation. No email correspondence, UUID, or name is assumed.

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
| Commercial | Catalog, subscriptions, usage, accounts, payments, receipts, refunds, installations and licensing | Separate Symfony application and database |
| Education | Teacher assignments, groups/students, classes/attendance, results and outcomes of classes, student accounts and invitations, educational activities/attempts/outcomes of tools, profile, messages, notifications, and metadata of closed files | Optional schema `education` in Core DB; Core account, permissions, organization membership, and teacher/owner or student account connection |
| DeviceManagement | Educational classes, physical computers, one-time registration and agent keys, strictly ordered Windows sessions, commands, events and heartbeat | Optional schema `device_management` in Core database; device authenticates with its own key, instructors via Core RBAC |
| Storage | Student documents personal space, file versions and manifests, sync sessions, short-term transfer tickets, conflicts and quotas | `storage` optional schema in Core DB; binary data in file adapter outside PostgreSQL, student access through Core and agent access through device session |

The map is located in [coverage](core-database-coverage.en.md). The table does not receive universal creation, reading, updating, and deletion operations merely because it exists in the DB. The formed coverage Core/Runtime does not include Education; for the optional schema, separate directories, DBML, and coverage are published: [Coverage Education](education-database-coverage.en.md), [boundaries and installation](architecture/EDUCATION_BACKEND.en.md).

## immutable history

The published tariff and its prices and capabilities define the historical contract. New conditions create a new version. Signatures and issued accounts preserve immutable snapshots; a new version of the catalog does not recalculate the old account. Money is stored in precise minimum units of currency. Re-verification of payment, provider notifications, refund or restart of the processor does not create a new financial effect.

PostgreSQL stores permanent history. Redis stores temporary state. Loss of Redis does not mean loss of payment. Commercial does not read the Core DB; Core does not receive the closed signature key for Commercial. The document rights connect installation and commercial status with a verified contract, not by SQL union.

[process diagrams](processes/README.en.md) indicate registration, emails, MFA authentication, permissions, catalog, purchases, tariff changes, renewals, refunds, setup preparation, personal data, and background processes. The process arrow indicates an action, the external key indicates a connection string.

Production release criteria are described in [under issuance conditions](operations/READINESS.en.md).
