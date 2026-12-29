# Personal data settings for a deployment

[Русский](README.md) · English

## Core

Place the verified deployment file in `deployment/privacy/deployment.json`. Compose mounts the directory read-only at `/run/privacy` and sets `PRIVACY_CONFIG_FILE`. Keep the file out of Git. It may contain evidence references and the HMAC key for destruction records.

Use the [example](../../docs/privacy-deployment.example.json) for the document structure. Populate the definitions and evidence from approved controller documents, contracts, the business calendar and retention decisions. An incomplete configuration leaves the readiness check at `FAIL`. The [synthetic CI data](../../apps/backend/tests/Fixtures/privacy/synthetic-production-policy.json) only exercises the loader. Both files require deployment-specific information before use in production.

The business calendar must cover today and at least the next 31 days. Provide a nonempty `sourceReference` and a `verifiedAt` timestamp no later than the current time. Update the calendar before coverage falls below 31 days.

Keys in each definition must match the PHP constructor parameters of the corresponding `*Definition` class. Include a time zone offset in `activeFrom`, `activeUntil`, `notificationSubmittedAt` and `regulatorReviewUntil`. The loader rejects unknown definition fields and unresolved purpose references. Core takes the distribution consent document version and SHA-256 digest from the approved definition. For ordinary consent, the client submits the reviewed document’s `document_version` and `document_sha256`. A mismatch with the current version returns `409`. Include all sections of the template. Staff-assisted data collection requires approved `collectionNotices`. See [collection by another person](../../docs/architecture/PRIVACY_COMPLIANCE_CORE.en.md#collection-by-another-person).

Store `privacyDestructionEvidence.hmacKey` as a secret of at least 32 bytes. `previousHmacKeys` lists distinct previous keys of the same minimum length and excludes the current key. Core requires a retention period of at least 1096 calendar or working days, or 26304 hours, for destruction evidence. `privacyLegalEvidence` records the system name and code, destruction method and, where applicable, the processor’s name and address. See [retention and key rotation](../../docs/architecture/RETENTION_ERASURE.en.md).

When Education is enabled, configure the `education` purposes, rules and evidence. Core registers the module’s data contributors and erasure handler. The operator supplies retention periods. Back up file contents with the database snapshot and replay erasures after recovery.

## Commercial

Before using the [operator API](../../contracts/openapi/control-plane.yaml) under `/api/control/privacy/operator`, register an active Commercial user and an authorization reference in `commercial.privacy_operators`. This applies to `/requests/intake`, `/requests/{id}/resolve`, `/incidents` and subsequent incident actions.

Provide the URN for external identity evidence in `identityEvidenceReference` at intake. For `billing_contact`, provide `billingProfileId`. For `financial_snapshot`, provide `invoiceId` or `receiptId`. Omit all three IDs for `subjectKind: "other"`. To answer an access or processing information request for that subject, supply the URN of a verified response document in `responseEvidenceReference`. Correcting or erasing billing profile contacts preserves invoice and receipt snapshots.

Set `CONTROL_PRIVACY_OPERATOR_NOTIFICATION` to a JSON object. If notification is required, provide `required: true`, `status: "submitted"`, `number`, `date`, `evidence_reference`, a nonempty `registered_purposes` list and `database_location_reference`. Use `required: false` only for a verified exemption with a nonempty `exemption_reference`.

Run `php bin/console control:privacy:check` in Commercial. Missing submission or exemption evidence produces `rkn_notification_evidence`. Core separately evaluates the business calendar, controller details, notification to Roskomnadzor, security, data location and destruction evidence.
