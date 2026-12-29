# Mandatory invariants of Platform Core

[Русский](CORE_INVARIANTS.md) · English

These invariants apply to changes in Core, Commercial Control Plane, their APIs, migrations, background workers and deployment contracts. Each release must preserve them. Production reliability still requires operational evidence. Identifiers such as CORE-01, COMM-01 and PAY-03 refer to the production specification.

## Sources of Truth and Compatibility

- [MigrationTimeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php) orders the SQL files under `apps/backend/migrations/` for Core and its modules. Commercial uses Doctrine migrations in `apps/control-plane/migrations/`. After a schema change, verify the affected tables and regenerate the [catalogs and DBML](../database/README.en.md), including catalogs with foreign keys into the changed tables.
- Preserve public routes, event schemas, authentication methods and data relationships. Use additive fields when existing consumers can read the new format. Otherwise publish a new contract version. Ship schema expansion, data migration and removal of the old structure in separate releases so the previous application can run during the upgrade.
- `contracts/openapi/` defines HTTP contracts and `contracts/events/` defines events exchanged between processes. Update the contract and compatibility tests in the same change as the boundary.

## Database identities and ownership — CORE-01/02, COMM-01/02

- `Person != Account`. A Person represents a human being. An Account has its own authentication lifecycle and status. A person’s contact details never become sign-in identifiers automatically. Make account links and access checks explicit.
- Control User and Core Account are different accounts. Commercial Account and Core Organization are different entities. Their equivalence cannot be inferred from the same email, name, or UUID. The system connections must be explicit and authenticated.
- Core stores a unique link between the `platform` provider and the verified Control User identifier. First registration creates a personal organization and grants `core.member`. Later sign-ins respect current permissions and memberships, including revocation. The [authentication contract](AUTHENTICATION_AUTHORIZATION.en.md) describes the parent session check.
- In the Yii PostgreSQL database, Core owns the `core` and `platform_runtime` schemas. [Individual modules](DATABASE.en.md) own the other schemas in this database. Symfony Control Plane owns a separate database `platform_commercial` and schema `commercial`. Processes do not receive credentials from another DB, and they do not perform interdatabase operations or transactions. Interaction occurs through versioned authenticated APIs or event contracts.
- PostgreSQL holds the transactional record. Redis holds temporary cache entries, rate counters, presence and locks. Losing Redis must leave permanent business history intact.
- At least one active human Account must hold a current `core.superadmin` assignment and link to an active Person. Service and system accounts, disabled accounts and archived people do not count.

## Financial state — CAT-01/02, SUB-01, BILL-01/02/04, PAY-01/02/07/08, REF-02/04, FISC-01/02

- Published plan versions, prices, features, subscription line snapshots and issued invoices are historical records. A new price or version creates new records. Previous charges stay intact. Payment status changes leave the issued invoice amount unchanged.
- Read the amount and currency from the locked local contract or the issued invoice. Use integer minor units or exact decimal arithmetic. Never use binary floating point for money. Even under concurrent requests, total refunds must stay within the confirmed payment amount.
- The payment domain defines when a payment is confirmed. The YooKassa adapter supplies provider observations. An older notification cannot reverse a confirmed payment. Receipt delivery has a separate lifecycle. A receipt failure leaves the invoice paid.
- Serialize subscription, invoice, payment, refund and entitlement transitions wherever concurrent processing could cause duplicate charges or other repeated effects. Preserve lock order and authoritative provider reconciliation when extending state machines.

## Idempotency and asynchronous processing — CORE-12, PAY-03/04/05/06, SUB-06/07, REF-03, PROV-03

- Each financial operation has a stable application idempotency key. Commit its result and the business change atomically. An identical retry returns the saved result. Reject reuse of the key with a different payload.
- Reuse the provider request key for retries of the same attempt. After a timeout, resolve the unknown outcome by an authoritative read or reconciliation before starting a new charge or refund.
- Deduplicate provider notifications in the inbox and verify state with the provider. Reordered and repeated deliveries must preserve the business outcome. The outbox delivers at least once. Consumers deduplicate by event and consumer ID. Publishing an audit event as an integration event requires an explicit decision.
- Background workers and deployment operations resume from durable state after a failure. Close the database transaction before a network call to the provider.

## Entitlements and consistency — CORE-13, ENT-01/02/03

- The current subscription and immutable plan features determine commercial entitlements. Core cannot change these grants independently.
- Control Plane issues immutable signed deployment documents. Before applying one, Core checks the exact bytes, trusted key, signature, installation, expiry and increasing sequence number. Stale, expired or revoked documents cannot restore access.
- Core keeps verified entitlement snapshots and trusted public keys. The private signing key stays in Commercial. On a temporary synchronization failure, the last valid document retains its original expiry and enforcement rules.

### Installation limits and optional features

Signed deployment documents use boolean `module.<code>` and `feature.<code>` values. On managed installations an optional module must be enabled locally and allowed by the plan. Once a document contains at least one `module.<code>` key, only the modules it allows are open and unlisted modules are closed. A document in force without such keys belongs to a plan published before they existed. It does not restrict modules, but its `feature.*` and `limit.*` values still apply. A missing, invalid, expired or suspended document denies optional access and resource growth. So does the empty document with no end date that the Control Plane issues for an account without a subscription. Standalone Core keeps local controls. It has no `platform_runtime.installations` row, `PLATFORM_INSTALLATION_ID`, `PLATFORM_DEPLOYMENT_MODE` or Control Plane connection. A connection needs both the address and the credential reference, exactly as entitlement synchronization does. The authorization and privacy checks still apply.

The installed plan can limit unarchived human accounts (`limit.users`), unarchived organizations (`limit.organizations`) and registered classroom devices (`limit.devices`). Positive growth is checked under the installation lock inside the write transaction. New counters require an explicit check at the owner of the resource.

`limit.storage_bytes` limits the combined logical size of user files and active upload reservations. Storage counts current versions, Drive and Media originals, Education files and homework attachments. Each module supplies its own projection through `StorageUsageContributor`. The same object key counts once, including when an upload reservation becomes a published file. Generated thumbnails, trashed content and expired reservations are excluded. Replacements receive credit only for bytes they release. Copies and trash restores check growth. Deletion and upload cancellation remain available when the limit is exhausted.

Core flags use `module.<code>`, `activity.<plugin-code>`, `chat.calls`, `chat.calls.audio` and `chat.calls.video`. A disabled switch takes precedence. Otherwise `config.users` overrides `config.organizations`, then a stable per-account percentage applies. These maps use lower-case UUIDs and booleans. An absent rollout flag leaves the owner's checks intact. `GET /api/auth/me/capabilities` returns effective values without the maps. Clients refresh them when the account or organization changes.

Before an upgrade, review saved flags in Core console Settings. With `core.feature_flags.read`, `GET /api/core/feature-flags?include=knownCodes` returns `items` and `knownCodes`. Compare registry versions and review the rollout of saved codes that will become effective after the upgrade. The registry includes registered modules except permanent Core, Activity plugins and call features. Membership does not indicate permissions or plan entitlements. The console warns about unrecognized codes and allows configuration for external consumers. Without `include` the API still returns the original list.

## Mandatory verification of each change

Identify affected requirements and data owners before editing. Check API and event compatibility, coexistence of application versions during migrations, authorization, idempotency, races, failure recovery and regression coverage. Verify that logs exclude sensitive data.

For changes affecting money, identities or access, verify the invariants behind successful responses. Production high availability, point-in-time recovery, service objectives and deployment readiness require operational evidence beyond local tests.

See the [Core data model](../core-data-model.en.md), [database boundaries](DATABASE.en.md), [commercial lifecycle](COMMERCIAL_CONTROL_PLANE.en.md), [event contracts](EVENT_CONTRACTS.en.md) and [M2M entitlement delivery](M2M_SERVICE_AUTHENTICATION.en.md).
