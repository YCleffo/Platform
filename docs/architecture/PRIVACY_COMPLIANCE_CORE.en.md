# Personal data in Core

[Русский](PRIVACY_COMPLIANCE_CORE.md) · English

Personal data processing is part of Core, independent of Education, Chat, and Storage. The module links the purposes of processing, grounds, consent, representation, subject requests, and controlled destruction. Personal interface settings are not a legal proof.

[Data model](../core-data-model.en.md) · [Storage and destruction](RETENTION_ERASURE.en.md) · [Module extension](PRIVACY_MODULE_CONTRIBUTORS.en.md)

## Subject and representative

Subject — Person. The acting person is determined through a separate human Account and its connection to the Person. A service or system Account does not automatically receive user rights to personal data.

`legal_representations` links different Persons: subject and representative. The record contains the type of authority, duration, verifier, reference and proof hash, but not document scans. The declaration itself does not grant any right to act.

`legal_representation_scopes` stores an immutable set of actions. For each operation, `RepresentativeAuthorityPolicy` checks the subject and representative, verified status, validity period, absence of revocation and scope for the requested action within the transaction. Verification and revocation are idempotent. A record without scopes remains on file as evidence and grants no authority.

The administrative API at `/api/core/privacy/representations` requires `core.privacy.representations.manage`. Verifying a representative’s authority does not allow the operator to consent on behalf of the data subject. The catalog entries `core.privacy.representations.read` and `core.privacy.manage` do not grant access to this API. Erasure preflight requires a separate `core.privacy.erasure.manage` grant.

## Objectives and Consent

Installation and modules register objectives, data categories, storage policies, and documents through dependency implementation registries. Definitions contain semantic basis, processing role, consent requirements and representation, storage policy, and cross-border transfer. Duplicates, unknown categories, and contradictory settings are rejected. Production objectives and legal texts are not inserted from test data.

`privacy_consents` records the subject, the acting Person and Account, verified representation where required, the purpose, and the server’s document version and hash. Consent grants are serialized per subject. A partial unique index permits one active consent per subject, code and purpose. Each grant or withdrawal commits with its audit entry. Granting consent again creates new evidence and preserves the previous record.

Self-service uses `GET /api/auth/me/consents`, `POST /api/auth/me/consents/{code}` and `DELETE /api/auth/me/consents/{code}`. The session identifies the subject. Viewing, granting and withdrawing consent require an active person and an account eligible for sign-in. For grants and withdrawals the service rechecks the actor in the transaction after locking the subject record. The client submits the version and SHA-256 of the reviewed text for comparison. The server supplies the recorded document data, purpose and basis. Missing publication or a mismatch returns 409 without granting consent. All grant routes reject empty or partial reviews with 422. Old self_api and representative_service records remain in history without evidence of an explicit review. The profile requests confirmation again. An unresolved basis blocks erasure. Unavailable documents still allow access to the recorded status and any permitted withdrawal. Representative operations require separate `privacy.consent.grant` and `privacy.consent.withdraw` permissions.

The profile submits consent to `POST /api/v2/auth/me/consents/{code}`. Both version and SHA-256 are required. An empty request returns 422. Representatives use `POST` and `DELETE /api/auth/me/privacy/representations/{representationId}/consents/{code}`. The server resolves the subject using the authority and session account. It checks validity, status and scope under lock before writing. Granting consent requires document confirmation.

`legacy_record=true` identifies historical evidence with incomplete subject or purpose details. It cannot establish current consent for a purpose. SQL constraints block ordinary updates and deletions of evidence. Withdrawing consent leaves the account and any other applicable grounds for processing in place.

For child consent, the profile calls `GET /api/auth/me/privacy/representations?purpose=child-consent`. An operator with `core.privacy.representations.manage` verifies an authority in the existing registry. The supported types are `parent`, `adoptive_parent`, `legal_guardian` and `trustee`. The evidence type and a reference or hash suffice. The profile does not request scans. A family link in Education alone grants no authority.

Grant and withdrawal use the same `purpose=child-consent` and the representation ID. The server checks the authority type, scope for the requested action and eligibility of the processing purpose. The profile displays the published document and represented person's name without fetching their consent history. Generic representation without this parameter stays unchanged. A family link does not establish age.

### Collection by another person

Before enabling assisted collection, configure `collectionNotices` on the relevant `privacyProcessingInformationDefinitions`. Its keys must also be listed in `sourceCodes`. Core uses `administrator` for creation, `administrator_update` for profile changes, `administrator_contact` for contacts and `administrator_invitation` for email invitations. Education uses `teacher` for student creation. Each entry specifies approved `categories` and either `version` and `text` or an approved `exemption` code. The purpose supplies the legal basis. Missing policy prevents the write: the API answers `503` with the code `privacy.collection_notice_missing` and the source in `meta.source`. `privacy/compliance/check` lists such sources in advance as `collection_notices.<source>`. When upgrading an existing installation, add the approved notices before starting the new version; otherwise staff cannot create or change profiles. Self-registration does not create a third-party notice.

The invitation, address and collection notice are recorded in one transaction. Repeated edits before delivery share the first pending notice when subject, operator, source, purpose, basis, categories, document version and digest all match. A new version or source creates a separate record. Existing receipts are never carried over to new collection events.

The record preserves the original document and its digest. The subject can read and acknowledge pending notices in the profile. Acknowledgement records account and time separately from consent. For subjects without access to the profile, the operator needs a delivery channel and proof reference. Historical records without a document are not backfilled.

For a person without an unarchived human account, staff with both `core.persons.read` and `core.privacy.requests.manage` can open the record in the persons directory to present the approved text. The list comes from `GET /api/core/persons/{personId}/collection-notices`. After delivery, enter the existing evidence reference using the offline intake format (up to 454 UTF-8 bytes, no document contents) and choose “Record delivery”. `POST /api/core/persons/{personId}/collection-notices/{id}/issue` verifies the person, version and digest. Delivery and audit records commit together. The audit event excludes the document and reference. Viewing a notice does not record delivery or consent.

## Subject requests

`data_subject_requests` records the subject separately from the person submitting the request. Separate tables hold events, deadlines and execution evidence. The supported types are `access`, `processing_information`, `correction`, `restriction`, `processing_termination`, `erasure`, `export` and `consent_withdrawal`.

For self-service, Core resolves the person from the session. A representative must have a valid authorization with the scope required for that request type. Viewing the request also requires `privacy.request.view`. Revocation ends access even to earlier requests. Administrative permissions allow case management without granting unrestricted access to personal data exports.

The state machine separates submission, identity checks, review, execution and outcome. Completing a request requires a supported operation and evidence of execution or issuance. A status change alone cannot satisfy that requirement.

Each deadline records its triggering event and time, calendar type, original due date, permitted extension and completion time. The trigger and original due date are immutable. `ConfiguredBusinessCalendar` counts working days and rejects dates outside its configured coverage. Configure a separate calendar for production.

## Data export

A user requests their own data with `GET /api/auth/me/privacy/requests/{id}/data`. A representative uses `GET /api/auth/me/privacy/representations/{representationId}/requests/{id}/data`. The request must be `in_progress`. The server checks the subject and, for representatives, `privacy.data.access` or `privacy.data.export`.

Each `PersonalDataContributor` receives a limited context and returns a typed section. The export has stable ordering, canonical keys, schema version 1, a SHA-256 digest and an exact byte count for the JSON. Limits are 32 sections, 1000 records per section, 1 MiB overall, a nesting depth of 8 and 8192 bytes per string. A contributor error or a limit violation rejects the whole export.

Core supplies allowed data for the person, contacts, human account, settings, memberships, consents, collection notices, representation, requests and processing blocks. Authentication supplies limited metadata for identifiers, factors and sessions. The export excludes password hashes, passwords, MFA secrets, recovery code hashes, passkey material, tokens, provider claims, audit dumps and outbox contents.

The `core.collection_notices` section includes the source, purpose, categories, basis, collection time, notice requirement or exemption code, document version and digest, and notice date. Missing historical versions and bases remain null. Operator identifiers and internal evidence references are excluded.

The transaction records issuance, digest, size, actor and deadlines before sending the HTTP response body. `response_issued` records server issuance and cannot prove delivery to the client. The execution record excludes the export body. An oversized response returns 413 and leaves the deadline open.

## Data correction

An operator moves a correction request to `in_progress` and confirms the evidence via `POST /api/core/privacy/requests/{id}/correction-evidence`. This starts the correction deadline once. Repeating the confirmation preserves the original deadline. `POST /api/core/privacy/requests/{id}/corrections` accepts the contributor code, resource ID and `changes`. The server accepts 1–10 fields and limits the serialized `changes` object to 16384 bytes.

The `core.person` handler uses [PersonInput](../../apps/backend/src/Core/Person/Api/PersonInput.php) and `UpdatePerson`. The [operator dialog](../../apps/frontend/src/modules/admin/privacy/PrivacyOperationDialog.vue) offers given, family, middle and display names and birth date. The API also accepts `jobTitle`. Avatars use a separate self-service flow. `core.person_contact` checks ownership and uses `UpdatePersonContact` for `value`, `label` and `isPrimary`. A value change clears verification.

The change, execution evidence, deadline satisfaction and request completion commit together. The evidence and audit store identifiers, codes, changed paths and timestamps. They omit the previous and replacement values.

## Processing restrictions, termination and erasure

A processing block restricts use of the data. A legal hold prevents erasure independently. Both may apply at once. Termination creates blocks for the affected purpose and invokes restriction handlers. The account and person record remain in place.

Retention assessment alone does not remove data. Before acting, the executor rechecks all applicable purposes, grounds, holds, dependencies and the registered handler. It preserves the data when a decision is uncertain. See [retention and erasure](RETENTION_ERASURE.en.md).

## Incidents and minimization

`PrivacyIncidentService` records categories and affected subjects. It enforces the sequence `detected` → `investigating` → `contained` → `resolved`. The initial and investigation notification deadlines are 24 and 72 hours after detection. An authorized operator records external notifications. The service itself sends none.

The incident record excludes leaked contents, passwords, tokens and contact lists. The structured export supports the responsible person’s review. It cannot establish that an external notification was sent.

Audit metadata uses allowlisted typed fields with size and nesting limits. It excludes arbitrary entity snapshots, raw settings, raw device data and secrets. Redis presence entries expire by TTL. Core stores the passkey identifier and public key without biometric templates.

## Installation configuration

`privacy/compliance/check` checks processing purposes, contributors, deadlines, residency, processor and recipient decisions and security evidence. Destructive operations require a specific subject, supported resources, an approved evidence policy and an authorized actor. A technical check cannot establish legal approval of the deployment policy.

Before deployment, check all registered categories, including installed modules with no records. The diagnostic `missingContributor: <resource>:retention_policy` means that no purpose maps the resource to a suitable retention action. Declare the category in `dataCategoryDefinitions` and assign it to a purpose in `processingPurposeDefinitions`. A module can declare a category code without classification. The approved configuration supplies the classification. Conflicting explicit definitions prevent loading. Individual erasure cases continue to check the data actually held for the subject.

[Core inventory](../privacy/CORE_DATA_INVENTORY.en.md) · [Deployment policy](../privacy/PRODUCTION_PROCESSING_POLICY.en.md) · [Processors and transfers](../privacy/PROCESSORS_AND_TRANSFERS.en.md)
