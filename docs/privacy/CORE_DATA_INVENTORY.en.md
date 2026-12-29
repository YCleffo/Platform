# Personal data inventory Core

[Русский](CORE_DATA_INVENTORY.md) · English

This inventory classifies current Core resources. See the [schema reference](../database/SCHEMA_REFERENCE.en.md) for all physical tables. Each deployment defines its purposes, grounds for processing, retention periods, export rules and processors. The policy names below do not set deadlines.

## Core lifecycle coverage

| Resource | Export | Retention | Legal basis | Processing restrictions | Erasure | Implementation |
| --- | --- | --- | --- | --- | --- | --- |
| Person | Yes | Configured de-identification policy and start event | Active consent, otherwise undetermined | Archived records reject changes and new contacts | De-identify after resolving contacts, memberships and the human account | Core root adapter and handler |
| PersonContacts | Yes | Configured retention trigger | Active consent, otherwise undetermined | Contact operations | Delete when policy permits | Core resource adapter |
| Human Account | Yes | Configured de-identification policy and trigger | Active consent, otherwise undetermined | Archived accounts cannot sign in or be reactivated | Remove authentication data, revoke roles and de-identify after clearing settings | Core root adapter and handler |
| AccountSettings | Yes | Configured retention trigger | Active consent, otherwise undetermined | Settings service | Delete when policy permits | Core resource adapter |
| OrganizationMembership | Yes | Configured trigger, active membership blocks deletion | Active consent, otherwise undetermined | Organization operations | Delete after membership ends | Core resource adapter |
| Authentication and security metadata | Limited, without secrets | Authentication cleanup | Authentication lifecycle | Authentication services | No general personal data handler | Existing cleanup jobs |
| Consent | Yes | Deployment policy | Consent record | Consent rules | Unsupported | Core export |
| Legal representation | Yes | Deployment policy | Authorization record | Authorization checks | Unsupported | Core export |
| Data subject requests and outcomes | Yes | Cleanup policy | Evidence of the request | Request status | Unsupported | Core export and cleanup |

| Table and selected fields | Data category | Purpose | Retention policy owner | Audit, logs and export | Handling |
| --- | --- | --- | --- | --- | --- |
| `persons` stores names, display name, birth date, job title and JPEG avatar | Direct identifiers, possible indication of minority | Personal profile and lifecycle | Person and privacy policies | Audit records the ID and status. Logs exclude field values. Export follows subject access rules | Restrict access to birth dates and age. Archiving retains the data |
| `person_contacts` stores the value, normalized value, label and verification time | Direct contact identifiers | Communication and verification | Person and privacy policies | Audit records type and status. Logs exclude values. Export includes the subject’s contacts | Limit reads, normalize values and avoid extra copies |
| `accounts` stores the person link, label, status, locale, time zone and timestamps | Identity links, preferences and indirect identifiers | Account management and security | Account and privacy policies | Audit records account ID and status. Logs use IDs. Export includes selected human account fields | A service account may have no person link |
| `organizations`, `organization_memberships` | Organization details, person link, status and dates | Organizational access and history | Organizations and privacy policies | Export includes membership ID, organization ID and code, status and timestamps | An active membership blocks erasure of the link |
| `auth_identifiers` stores the original and normalized values | Sign-in and contact identifiers | Authentication and recovery | Authentication policy | Audit records the type. Logs exclude values. Export includes the original value and verification status | Keep sign-in and recovery values out of audit metadata |
| `auth_password_credentials` stores hashes, algorithms and change times | Derived authentication secrets | Password sign-in | Authentication policy | Audit records action and status. Logs and exports exclude hashes | Treat hashes as sensitive |
| `service_credentials` | Service account, credential ID, secret hash, scopes, creator and lifecycle dates | Service authentication | Authentication policy | No service secrets in subject exports or logs | The authentication cleanup job handles eligible inactive or expired credentials |
| `auth_providers` stores the provider code and display name | Provider configuration | Authentication options | Authentication configuration | Audit uses codes and status. Logs use codes | Linked accounts are stored separately |
| `auth_external_identities` stores the provider subject, email, name, avatar URL and claims | Direct and indirect identifiers | External sign-in | Authentication and privacy policies | Audit records provider and event. Logs exclude profiles. Export includes limited link metadata | Keep only allowed claims and exclude the original ID token |
| `auth_passkeys` stores the credential ID, public key, AAGUID, label and usage time | Authentication identifiers and devices | Passkey sign-in | Authentication policy | Audit records the action and ID. Logs exclude key material. Export is limited. | Core stores the public key and identifier without a biometric template |
| `auth_totp_factors` stores the encrypted secret, label and usage times | Authentication secret and security history | MFA | Authentication policy | Audit records the action. Logs and exports exclude secrets. Export includes label, verification state and dates | Keep the encryption key outside the database |
| `auth_recovery_codes` stores code hashes and usage times | Derived authentication secrets | MFA recovery | Authentication policy | Audit records count and action. Logs and exports exclude hashes | Cleanup removes used and revoked codes after retention |
| `auth_sessions` stores token hashes, network details, devices, approximate location and timestamps | Security, device, network and location data | Session management and abuse detection | Authentication and privacy policies | Audit records the session ID and limited signals. Logs exclude tokens. Export includes selected metadata | Define retention for IP and location information |
| `auth_challenges` stores the secret hash, normalized target, payload and expiry | Authentication and contact information | One-time verification and recovery | Authentication cleanup policy | Audit records the action. Logs and exports exclude the payload | Cleanup removes expired, consumed and cancelled challenges |
| `roles`, `permissions`, `role_permissions` | Role and permission definitions | Authorization | RBAC policy | Use role and permission codes in audits and IDs in logs | Keep personal details out of descriptions |
| `account_roles` | Account, granting actor and duration | Authorization history | RBAC and privacy policies | Audit records IDs and role codes. Logs use IDs | Retain attribution of role changes |
| `modules` | Names, descriptions and versions | Module configuration | Module owner | Audit and logs use codes | Each module owns its domain data |
| `module_settings`, `system_settings`, `feature_flags` | JSON values and descriptions can contain indirect identifiers | Platform configuration | Settings owner | Audit records only permitted safe values. Logs exclude secrets | Keep secrets out of settings and consent evidence out of user preferences |
| `account_settings` | JSON preferences, including presence visibility | Interface and notifications | Settings and privacy policies | Audit records safe changed paths. Logs exclude values. Export includes the subject’s settings | Store legal evidence separately |
| `privacy_consents` | Subject, acting person and account, representation, purpose, document digest and version, language, dates and request ID | Consent history by purpose | Consent and privacy policies | Audit records events and IDs. Logs exclude documents and contacts. Export includes limited evidence | Migration 018 retained unclassified historical evidence. New consent requires a person and purpose |
| `privacy_collection_notices` | Subject, source, purpose, categories, basis, dates, document text and evidence reference | Notice of collection and exemptions | Collection notice policy | Export includes notice metadata, version and digest | Document text and evidence references remain outside the subject export |
| `legal_representations` | Subject, representative, status, evidence reference and hash, verifier and dates | Acting for another person | Representation policy | Audit records events and IDs. Logs exclude evidence references. Export is limited | Core omits original scans. Revocation is final |
| `legal_representation_scopes` | Authorization ID and permitted action | Limit actions on another person’s behalf | Representation policy | Audit records the authorization ID and event. Logs exclude contents | Scopes are immutable after verification. An empty scope grants no actions |
| `audit_events` | Actor, resource, IP, user agent and structured JSON | Accountability and security | Audit and privacy policies | Logs use IDs. Raw audit rows are excluded from subject exports | Unrecognized action data is rejected. Cleanup requires policy approval |
| `data_subject_requests` | Subject, submitter, account, authorization, type and status | Handling data subject requests | Request and privacy policies | Audit records IDs and codes. Logs exclude request bodies. Export includes case metadata | No free text. Unsupported operations cannot be marked complete |
| `data_subject_request_deadlines` | Start event, original deadline, extension and completion | Track response deadlines | Request and privacy policies | Audit records timing and reason codes. Logs omit subject details | The original deadline is immutable and calendar coverage is checked |
| `data_subject_request_events` | Status, actor, reasons and time | Accountability for case handling | Request and privacy policies | Audit records codes. Logs use IDs. Export is limited | Ordinary updates and deletions are blocked. No comments or documents |
| `data_subject_request_executions` | Request, actor, result codes, digest, size, changed paths and time | Evidence of a response or correction | Request and privacy policies | Audit and logs use IDs and codes. Export excludes raw rows | Final evidence is immutable and excludes response bodies and old and new field values |
| `privacy_processing_blocks` | Subject, scope, reason, originating request and release | Restrict processing within a scope | Request and privacy policies | Audit records scope and reason. Logs use IDs. Export is limited | Expiry and release matter. Account status and erasure holds are separate |
| `privacy_legal_holds` | Subject, scope, reason, source reference, actor, expiry and release | Block destructive actions during a hold | Deployment legal policy | Audit records IDs and codes. Logs use IDs. Export is limited | A bounded machine-readable reference replaces document contents |
| `privacy_retention_decisions` | Subject, resource, purpose, policy, trigger, decision and date | Record a retention assessment | Deployment retention policy | Audit uses IDs and codes. Logs use counts | Append-only evidence excludes resource contents. Assessment alone does not delete data |
| `privacy_retention_scan` | Last subject, contributor, resource and purpose identifiers | Resume a bounded retention scan | Deployment retention policy | Internal cursor, excluded from subject export | Stores progress separately from decisions |
| `outbox_events` | Aggregate, payload, headers and errors may contain personal data | Transactional delivery | Messaging and privacy policies | Audit records IDs and status. Keep event data out of logs | Minimize payloads and apply the relevant lifecycle |
| `inbox_events` | Event, consumer, error and time | Idempotent delivery | Messaging and privacy policies | Audit records IDs and status. Logs redact details. Raw messages stay outside the subject export | Bound and sanitize error text |

Network and device data from `ClientContext` and temporary Redis presence also fall within scope. Presence expires by TTL. Core does not persist a SQL history of presence signals. Record external mail processors and backup locations separately. Core has no dedicated fields for biometric templates or medical records. Review any module that introduces them.

Specify missing retention periods in the deployment policy before using them. This inventory grants no deletion or publication rights.

## Education, devices and shared services

Family records include confirmation and revocation of the link, the parent’s activated Core account, the one-time invitation hash, time-limited code states, action history and internal notifications. A data subject export includes invitation metadata and family history. It omits the code and its hash. The parent role grants no access to the child’s personal Storage, drafts, correspondence or privacy export. Erasing the parent’s data preserves the child’s education records. Core settings govern processing purposes and retention periods. See [parent access boundaries](../architecture/EDUCATION_PARENT.en.md).

Education stores student and family links, lessons, attendance, results and revisions, assignments and private file metadata in `education`. DeviceManagement owns device keys and Windows sessions in `device_management`. Both schemas are optional. Export and erasure must also account for the relevant [data owners](../core-data-model.en.md#data-owners) in Activity, Chat, Notifications, Storage and Media. These shared schemas are installed independently of Education. See the [schema catalogs](../database/README.en.md) and [Education coverage](../education-database-coverage.en.md).

DeviceManagement inventories `device.account` under `device` by person, account and student IDs. Exports include classrooms, workstations, devices, participation in sessions, command, enrollment and credential metadata without secrets, and filtered events. Erasure requires an applicable policy and an authorized deletion. The module handles only revoked devices without sessions or live commands, empty archived classrooms and authorship of completed commands. Workstations, live assignments, shared sessions and legal holds block the operation pending review. Education preserves student links while device sessions or commands still refer to them.

Realtime inventories connections and durable non-chat events as `realtime.account` under `realtime`. Exports summarize timestamps, event types and connection states without payloads or recipient lists. An approved policy supplies the retention period and trigger. Without one, planning is blocked. Authorized erasure removes private deliveries and disconnected sessions, removes the subject from shared recipient lists and clears their actor identifiers while preserving event order. Active connections and restrictions on `realtime.event` or `realtime.connection` block the operation. Chat events belong to `chat.account`.

Coverage checks compare actual resources of installed modules against purposes and handlers. A resource with no applicable policy or handler prevents a complete plan. Active trash blocks `workspace.account` execution until the object is restored or purged through its provider. The Media export includes metadata of owned files without storage keys or upload sessions.

Education registers contributors for subject export, profile correction, workspace retention candidates, additional grounds for processing, purpose restrictions and erasure. Its handler processes eligible metadata and files in foreign key dependency order and records a receipt by item ID. Core processing blocks and legal holds still apply.

Review processing purposes, categories, legal grounds, retention periods, evidence and file backups for each module before production use. See [Education](../architecture/EDUCATION_BACKEND.en.md) and [contributor contracts](../architecture/PRIVACY_MODULE_CONTRIBUTORS.en.md).

## Incidents, distribution consent and lifecycle records

`privacy_incidents` records detection and notification dates and references. `privacy_incident_categories`, `privacy_incident_subject_scope` and `privacy_incident_events` link categories, affected people and incident history. Core calculates initial and investigation notification deadlines at 24 and 72 hours after detection. `privacy_distribution_consents` stores separate distribution permissions, allowed fields and categories, conditions, restrictions and document digest. `privacy_cleanup_runs` records the cleanup category, policy period, deletion count and execution time. Each category needs its own retention and access rules.

Core clears the payload and headers of supported [email events](../architecture/COMMUNICATION.en.md) when delivery reaches `published` or `dead`. Bounded cleanup of eligible audits, outbox, inbox and request history checks policies and holds. See the [Commercial inventory](CONTROL_PLANE_PRIVACY.en.md) for the separate control plane.

## Erasure records

| Table | Data and purpose | Retention and processing |
| --- | --- | --- |
| `privacy_erasure_cases` | Subject, source request and case status | Policy comes from configuration. Excludes resource values |
| `privacy_erasure_items` | Resource type and UUID, policy, action and status | Indirect identifiers survive physical deletion. Restrict access |
| `privacy_erasure_item_purposes` | Purpose, trigger, policy and contributor | Explains decisions for multiple purposes without a resource snapshot |
| `privacy_destruction_evidence` | HMAC reference, executor, audit event, action and result | Separate policy and `evidence_retain_until`. Ordinary changes are blocked. No previous values |
| `privacy_legal_destruction_packages` | Subject ID and name, operator and processor details, categories, system, method and reason | The [certificate](PERSONAL_DATA_DESTRUCTION_EVIDENCE.en.md) contains personal data and has a separate `retain_until` |
| `privacy_legal_destruction_signatures` | Signed document and signature references, attesting account and time | Only one attestation per certificate. The signature remains external |

Core removes contacts, settings and eligible organization memberships. Once dependencies are resolved, registered handlers de-identify the person and human account. Consents, representation and legal evidence have no general erasure handler. Authentication and operational metadata have separate lifecycles. The export itself is unsigned and can include references to signed certificates. Apply retention periods to backups and repeat erasure after restoration.

## Allowed export fields

Core stores the profile avatar in `core.persons.avatar_jpeg` (JPEG, up to 128 KiB). [Anonymization](../../apps/backend/src/Core/Privacy/Infrastructure/CorePersonAnonymizationHandler.php) clears the avatar and job title. The [subject export](../../apps/backend/src/Core/Privacy/Infrastructure/CorePersonalDataContributor.php) includes them before anonymization.

The structured export includes names, birth date, job title (`jobTitle`), avatar (`avatarBase64`), status and timestamps for the person. Contacts include type, value, label, primary flag and verification time. The human account section contains status, type and timestamps. Separate sections cover settings, memberships, consents, collection notices, representation, requests and deadlines, and processing restrictions. Authentication contributes the identifier type, value and verification state plus limited metadata for external identities, MFA, passkeys and sessions.

The export excludes normalized contacts, password hashes, TOTP secrets, recovery code hashes, passkey credential IDs and public keys, session token hashes, external provider claims, raw audit rows and outbox payloads. Request execution evidence does not retain the JSON response.
