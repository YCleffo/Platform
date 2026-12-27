# Mandatory invariants of Platform Core

[Русский](CORE_INVARIANTS.md) · English

This document is mandatory when changes to Core, Commercial Control Plane, their API, migrations, background processors, and deployment contracts occur. It fixes the rules that must be preserved after release. It does not guarantee that all production reliability requirements have been met. Requirement identifiers refer to the production version specification: CORE-01, COMM-01, PAY-03, etc.

## Sources of Truth and Compatibility

- [MigrationTimeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php) orders the SQL files under `apps/backend/migrations/` for Core and its modules. Commercial uses Doctrine migrations in `apps/control-plane/migrations/`. After a schema change, verify the affected tables and regenerate the [catalogs and DBML](../database/README.en.md), including catalogs with foreign keys into the changed tables.
- Keep existing public routes, event schemas, authentication methods, and data connections. Add compatible fields or a new contract version if the previous consumer does not understand the new format. Extensions, data migration, and deletion of the old structure are performed as separate releases; the old application must function during the update.
- `contracts/openapi/` describes HTTP contracts, `contracts/events/` — inter-process events. Any change to a boundary involves updating the contract and compatibility tests for that change.

## Database identities and ownership — CORE-01/02, COMM-01/02

- `Person != Account`: Person — a record of a person, Account — an account with its authentication lifecycle and status. A person's contacts do not automatically become login identifiers. Access connections and checks must be explicit.
- Control User and Core Account are different accounts. Commercial Account and Core Organization are different entities. Their equivalence cannot be inferred from the same email, name, or UUID. The system connections must be explicit and authenticated.
- Core stores a unique link between the `platform` provider and the verified Control User identifier. First registration creates a personal organization and grants `core.member`. Later sign-ins respect current permissions and memberships, including revocation. The [authentication contract](AUTHENTICATION_AUTHORIZATION.en.md) describes the parent session check.
- In the Yii PostgreSQL database, Core owns the `core` and `platform_runtime` schemas. [Individual modules](DATABASE.en.md) own the other schemas in this database. Symfony Control Plane owns a separate database `platform_commercial` and schema `commercial`. Processes do not receive credentials from another DB, and they do not perform interdatabase operations or transactions. Interaction occurs through versioned authenticated APIs or event contracts.
- PostgreSQL is a transactional source of truth. Redis stores temporary cache, frequency counters, presence, and blocking; loss of Redis does not mean loss of permanent business history.
- The latest active `core.superadmin` — an active human Account, associated with an active Person and a current role assignment. Service accounts, system accounts, disabled accounts, and archived users do not meet this security rule.

## Financial status — CAT-01/02, SUB-01, BILL-01/02/04, PAY-01/02/07/08, REF-02/04, FISC-01/02

- Published versions of tariffs, prices, and features, signature lines, and issued accounts — historical records. A new price or version creates new records and does not overwrite previous charges. Changing the payment status does not recalculate the issued account.
- Amounts and currency are taken from the blocked local contract or issued account. Use whole minimum units or exact decimal arithmetic; binary floating-point arithmetic for money is not allowed. Refunds do not exceed the confirmed amount, including competitive requests.
- The payment core defines the meaning of payment confirmation. YooKassa — adapter and external observation source. Confirmed payment is not reversed due to old notification. The delivery of checks has a separate life cycle; an error in the check does not cancel the paid account.
- Transfers of signatures, accounts, payments, refunds, and rights are serialized where competitive participants may cause double deduction or effect. When expanding state automatons, maintain the locking order and reliable verification with the provider.

## Indepency and asynchronous actions — CORE-12, PAY-03/04/05/06, SUB-06/07, REF-03, PROV-03

- Financial change has a stable application key for independence and atomically saves the result along with business change. An identical repeat returns the previous result; other content cannot use the same key.
- The request key is saved for the provider upon each attempt. An uncertain result after a timeout remains uncertain until reliable reading or verification is done; no new entries or returns can be created blindly.
- Provider's incoming notifications – messages about events. Remove duplicates in the incoming queue, verify the status with the provider via a reliable request, and allow rearrangements and repetitions without any secondary business effect. The outgoing queue ensures delivery at least once; the consumer removes duplicates based on the event and their identifier. The audit event does not become integrated automatically.
- Background processors and deployment operations continue to work after a downtime from a persistent state. Do not keep the database transaction open during a provider's network call.

## Rights and state uniformity — CORE-13, ENT-01/02/03

- Actionable commercial rights are calculated from the current subscription and immutable features of the tariff. They do not become an independent variable source of truth in Core.
- Control Plane generates signed, immutable installation documents. Before applying Core verifies precise bytes, trusted key, signature, installation, expiration date, and incremental sequence. An old, expired, or revoked document does not restore access.
- Core only stores verified local snapshots of rights and trusted public keys; it has no signed closed commercial key signature. In case of temporary synchronization error, the last active document is saved with its expiration date and rules of operation.

### Installation limits and optional features

Signed deployment documents use boolean `module.<code>` and `feature.<code>` values. On managed installations an optional module must be enabled locally and allowed by the plan. Once a document contains at least one `module.<code>` key, only the modules it allows are open and unlisted modules are closed. A document in force without such keys belongs to a plan published before they existed. It does not restrict modules, but its `feature.*` and `limit.*` values still apply. A missing, invalid, expired or suspended document denies optional access and resource growth. So does the empty document with no end date that the Control Plane issues for an account without a subscription. Standalone Core keeps local controls. It has no `platform_runtime.installations` row, `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE` or Control Plane connection. A connection needs both the address and the credential reference, exactly as entitlement synchronization does. The authorization and privacy checks still apply.

The installed plan can limit unarchived human accounts (`limit.users`), unarchived organizations (`limit.organizations`) and registered classroom devices (`limit.devices`). Positive growth is checked under the installation lock inside the write transaction. New counters require an explicit check at the owner of the resource.

`limit.storage_bytes` limits the combined logical size of user files and active upload reservations. Storage counts current versions, Drive and Media originals, Education files and homework attachments. Each module supplies its own projection through `StorageUsageContributor`. The same object key counts once, including when an upload reservation becomes a published file. Generated thumbnails, trashed content and expired reservations are excluded. Replacements receive credit only for bytes they release. Copies and trash restores check growth. Deletion and upload cancellation remain available when the limit is exhausted.

Core flags use `module.<code>`, `activity.<plugin-code>`, `chat.calls`, `chat.calls.audio` and `chat.calls.video`. A disabled switch takes precedence. Otherwise `config.users` overrides `config.organizations`, then a stable per-account percentage applies. These maps use lower-case UUIDs and booleans. An absent rollout flag leaves the owner's checks intact. `GET /api/auth/me/capabilities` returns effective values without the maps. Clients refresh them when the account or organization changes.

Before an upgrade, review saved flags in Core console Settings. With `core.feature_flags.read`, `GET /api/core/feature-flags?include=knownCodes` returns `items` and `knownCodes`. Compare registry versions and review the rollout of saved codes that will become effective after the upgrade. The registry includes registered modules except permanent Core, Activity plugins and call features. Membership does not indicate permissions or plan entitlements. The console warns about unrecognized codes and allows configuration for external consumers. Without `include` the API still returns the original list.

## Mandatory verification of each change

Before editing, identify the affected requirements and data owners. Check compatibility of APIs and events, the coexistence of version numbers for migrations, authentication, immutability, idempotency, retries, and recovery after failure. Also, ensure logging of sensitive data and that current regression tests are in place.

Changes to money, identities, or rights require verification of invariants, not just a successful response. Production high availability, recovery at any time, target quality metrics, and deployment readiness demand operational evidence beyond local tests.

Detailed information: [Data model Core](../core-data-model.en.md), [database boundaries](DATABASE.en.md), [commercial life cycle](COMMERCIAL_CONTROL_PLANE.en.md), [event contracts](EVENT_CONTRACTS.en.md), [M2M rights delivery](M2M_SERVICE_AUTHENTICATION.en.md).
