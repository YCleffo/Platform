# Personal data in Core

[Русский](PRIVACY_COMPLIANCE_CORE.md) · English

Personal data processing is part of Core, independent of Education, Chat, and Storage. The module links the purposes of processing, grounds, consent, representation, subject requests, and controlled destruction. Personal interface settings are not a legal proof.

[Data model](../core-data-model.en.md) · [Storage and destruction](RETENTION_ERASURE.en.md) · [Module extension](PRIVACY_MODULE_CONTRIBUTORS.en.md)

## Subject and representative

Subject — Person. The acting person is determined through a separate human Account and its connection to the Person. A service or system Account does not automatically receive user rights to personal data.

`legal_representations` links different Persons: subject and representative. The record contains the type of authority, duration, verifier, reference and proof hash, but not document scans. The declaration itself does not grant any right to act.

`legal_representation_scopes` stores an immutable set of actions. For each operation `RepresentativeAuthorityPolicy` checks the exact subject/representative pair, confirmed status, expiration time, absence of revocation and required authority in the same transaction. The check and revocation are irreversible. A record without authority is merely a witness, but does not permit actions.

Administrative API `/api/core/privacy/representations` requires `core.privacy.representations.manage`. This is authority management, not a way to arbitrarily grant consent for any Person.

## Objectives and Consent

Installation and modules register objectives, data categories, storage policies, and documents through dependency implementation registries. Definitions contain semantic basis, processing role, consent requirements and representation, storage policy, and cross-border transfer. Duplicates, unknown categories, and contradictory settings are rejected. Production objectives and legal texts are not inserted from test data.

`privacy_consents` stores the subjects acting as Person/Account, confirmed representation if necessary, purpose and server version, and document hash. The competitive output is serialized by subject; a partial unique index allows one active agreement per subject, code, and purpose. Output and rejection are atomic with audit. Repeating output creates a new certificate, preserving history.

Self-service uses `GET /api/auth/me/consents`, `POST /api/auth/me/consents/{code}` and `DELETE /api/auth/me/consents/{code}`. The session identifies the subject. Viewing, granting and withdrawing consent require an active person and an account eligible for sign-in. For grants and withdrawals the service rechecks the actor in the transaction after locking the subject record. The client submits the version and SHA-256 of the reviewed text for comparison. The server supplies the recorded document data, purpose and basis. Missing publication or a mismatch returns 409 without granting consent. All grant routes reject empty or partial reviews with 422. Old self_api and representative_service records remain in history without evidence of an explicit review. The profile requests confirmation again. An unresolved basis blocks erasure. Unavailable documents still allow access to the recorded status and any permitted withdrawal. Representative operations require separate `privacy.consent.grant` and `privacy.consent.withdraw` permissions.

The profile submits consent to `POST /api/v2/auth/me/consents/{code}`. Both version and SHA-256 are required. An empty request returns 422. Representatives use `POST` and `DELETE /api/auth/me/privacy/representations/{representationId}/consents/{code}`. The server resolves the subject using the authority and session account. It checks validity, status and scope under lock before writing. Granting consent requires document confirmation.

`legacy_record=true` means an old certificate without a complete set of subject and objective; it is not considered a current consent for the objective. Ordinary modification or deletion of certificates blocks SQL protection restrictions. Rejecting consent does not delete the Account or cancel other applicable processing bases.

For child consent, the profile calls `GET /api/auth/me/privacy/representations?purpose=child-consent`. An operator with `core.privacy.representations.manage` verifies an authority in the existing registry. The supported types are `parent`, `adoptive_parent`, `legal_guardian` and `trustee`. The evidence type and a reference or hash suffice. The profile does not request scans. A family link in Education alone grants no authority.

Grant and withdrawal use the same `purpose=child-consent` and the representation ID. The server checks the authority type, scope for the requested action and eligibility of the processing purpose. The profile displays the published document and represented person's name without fetching their consent history. Generic representation without this parameter stays unchanged. A family link does not establish age.

### Collection by another person

Before enabling assisted collection, configure `collectionNotices` on the relevant `privacyProcessingInformationDefinitions`. Its keys must also be listed in `sourceCodes`. Core uses `administrator` for creation, `administrator_update` for profile changes, `administrator_contact` for contacts and `administrator_invitation` for email invitations. Education uses `teacher` for student creation. Each entry specifies approved `categories` and either `version` and `text` or an approved `exemption` code. The purpose supplies the legal basis. Missing policy prevents the write: the API answers `503` with the code `privacy.collection_notice_missing` and the source in `meta.source`. `privacy/compliance/check` lists such sources in advance as `collection_notices.<source>`. When upgrading an existing installation, add the approved notices before starting the new version; otherwise staff cannot create or change profiles. Self-registration does not create a third-party notice.

The invitation, address and collection notice are recorded in one transaction. Repeated edits before delivery share the first pending notice when subject, operator, source, purpose, basis, categories, document version and digest all match. A new version or source creates a separate record. Existing receipts are never carried over to new collection events.

The record preserves the original document and its digest. The subject can read and acknowledge pending notices in the profile. Acknowledgement records account and time separately from consent. For subjects without access to the profile, the operator needs a delivery channel and proof reference. Historical records without a document are not backfilled.

For a person without an unarchived human account, staff with both `core.persons.read` and `core.privacy.requests.manage` can open the record in the persons directory to present the approved text. The list comes from `GET /api/core/persons/{personId}/collection-notices`. After delivery, enter the existing evidence reference using the offline intake format (up to 454 UTF-8 bytes, no document contents) and choose “Record delivery”. `POST /api/core/persons/{personId}/collection-notices/{id}/issue` verifies the person, version and digest. Delivery and audit records commit together. The audit event excludes the document and reference. Viewing a notice does not record delivery or consent.

## Subject requests

`data_subject_requests` stores the subject separately from the issuer. Events, deadlines, and execution certificates are located in separate tables. Request types: `access`, `processing_information`, `correction`, `restriction`, `processing_termination`, `erasure`, `export`, `consent_withdrawal`.

Your own request retrieves the Person from the session. The representative presents a valid authority with a specific type of authority. Viewing the representative request additionally requires `privacy.request.view`; revoking the authority terminates access and to previously created requests. Administrative permits provide control over the matter, but do not grant unlimited access to personal data exports.

The automatic status states separate registration, identity verification, consideration, execution, and result. Terminal completion requires an accessible operation and evidence of execution or response; a status change does not replace actual execution.

Duration stores the start event time, calendar type and original duration, allowable extension, and fulfillment time. The original event and duration are immutable. Working days are counted by the explicitly configured `ConfiguredBusinessCalendar`; lack of coverage for the desired period blocks the calculation. The test calendar does not become a production calendar.

## unloading

Self-service route: `GET /api/auth/me/privacy/requests/{id}/data`. Representative: `GET /api/auth/me/privacy/representations/{representationId}/requests/{id}/data`. The request must be `in_progress`; subject and authority `privacy.data.access` or `privacy.data.export` are verified.

`PersonalDataContributor` receives a limited context and returns a typed section. The export has a stable order, canonical keys, version 1 of the schema, SHA-256, and exact JSON size. Limits: 32 sections, 1000 entries per section, 1 MiB, depth 8, string up to 8192 bytes. A supplier information error or size overflow causes the entire export to be rejected.

Core provides permitted data of the subject, contacts, human Account metadata, saved settings, consent, collection notices, representation, own requests and blocks. Authentication provides permitted metadata of identifiers, factors, and sessions. Passwords and their hashes, MFA secrets, hash recovery, key material, tokens, tokens, provider assertions, audit dumps, and outbound queue content are excluded.

The `core.collection_notices` section includes the source, purpose, categories, basis, collection time, notice requirement or exemption code, document version and digest, and notice date. Missing historical versions and bases remain null. Operator identifiers and internal evidence references are excluded.

The transaction records the delivery of a response, hash, size, executor, and deadlines until the HTTP body is sent. `response_issued` indicates server delivery, not client confirmation of receipt. The export body is not saved as evidence. A large response returns controlled 413; failure does not close the execution deadline.

## Data correction

For a correction request, management shifts the case to `in_progress` and confirms the evidence via `POST /api/core/privacy/requests/{id}/correction-evidence`. This operation incrementally starts the corresponding deadline. `POST /api/core/privacy/requests/{id}/corrections` accepts the information provider code, resource ID, and permitted change set.

`core.person` only changes names, display name, and birth date through the existing `UpdatePerson`. `core.person_contact` uses the domain `UpdatePersonContact`, verifies subject ownership, and removes confirmation upon value change. No separate SQL editor in the personal data module.

Changes, execution evidence, deadline satisfaction, and request completion are executed atomically. Evidence and audit include ID, codes, paths of changed fields, and time; old and new values are not copied.

## Blocks, termination, and destruction

Blocking processing restricts processing, a legal prohibition independently prohibits destruction. Blockings can act simultaneously. Terminating processing creates blockings in the target area and triggers limit enforcement; it does not disable the Account or remove the Person.

Evaluation of storage duration and physical destruction — different operations. Before action, the executor reviews all applicable targets, reasons, destruction prohibitions, dependencies, and registered processor again. An unknown state preserves data. The detailed procedure and anonymization are described in [storage and destruction](RETENTION_ERASURE.en.md).

## Incidents and minimization

`PrivacyIncidentService` stores states `detected` — detected, `investigating` — under investigation, `contained` — localized, `resolved` — approved, category codes and subject area. Implemented fields report the initial and investigation periods from detection; a record of notification appears after a message from an authorized employee. The service does not notify external agency itself.

The incident does not store leaked content, passwords, tokens, or contact lists. Exporting the incident is a structured evidence for the responsible party, not a confirmation of external transmission.

Audit uses a permitted list of typed fields and size/layout limits. Arbitrary snapshots of entities, settings, device raw data, and secrets are not recorded. Presence is stored in Redis with a limited TTL; access keys contain open account details, not biometric patterns.

## Installation configuration

`privacy/compliance/check` checks the technical configuration: goals, information providers, deadlines, residency, decisions on processors/recipients and security evidence. For destructive actions, a specific subject, supported resources, approved evidence policy and executor authority are required. A green technical check does not imply legal approval of the policy.

Before deployment, check all registered categories, including installed modules with no records. The diagnostic `missingContributor: <resource>:retention_policy` means that no purpose maps the resource to a suitable retention action. Declare the category in `dataCategoryDefinitions` and assign it to a purpose in `processingPurposeDefinitions`. A module can declare a category code without classification. The approved configuration supplies the classification. Conflicting explicit definitions prevent loading. Individual erasure cases continue to check the data actually held for the subject.

[Core inventory](../privacy/CORE_DATA_INVENTORY.en.md) · [Installation policy](../privacy/PRODUCTION_PROCESSING_POLICY.en.md) · [Receivers and transmission](../privacy/PROCESSORS_AND_TRANSFERS.en.md)
