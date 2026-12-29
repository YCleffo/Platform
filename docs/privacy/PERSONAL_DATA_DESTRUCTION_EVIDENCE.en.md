# Evidence of personal data destruction

[Русский](PERSONAL_DATA_DESTRUCTION_EVIDENCE.md) · English

## What Core retains

For each completed case item, [ErasureExecutor](../../apps/backend/src/Core/Privacy/Application/ErasureExecutor.php) writes a row to `privacy_destruction_evidence`. It records the case and item IDs, resource type, HMAC-SHA256 resource reference, policy codes, action, result, execution time, executor and audit event ID. This table excludes names, contacts, birth dates and previous field values. Execution requires a key and a dedicated `privacyDestructionEvidence` retention policy.

The standard Core configuration creates a `privacy_legal_destruction_packages` row for the destruction certificate in the same transaction. **It contains personal data**, including the subject ID and the name captured before de-identification. Subsequent items in a case reuse the original name even when it was empty. The record also includes operator and applicable processor details, data categories, information system, method, reason, responsible executor and document reference.

The [configuration](../../apps/backend/config/common/di/core.php) uses `privacyOperatorIdentity` and `privacyLegalEvidence` for the operator’s name and address, information system name and code, and destruction method. Supply the processor’s name and address together. Both are required for a purpose with the `processor_by_instruction` role. Incomplete configuration blocks execution. A failure to record the certificate rolls back the item transaction.

## Export and signature attestation

- `GET /api/core/privacy/erasure-cases/{id}/evidence` requires `core.privacy.read`. It defaults to `limit=100` and `offset=0`, with up to 1000 items per page. The `privacy.destruction.v2` response includes `act` and `journalExport` for each item. Both fields are `null` if no certificate record exists.
- The export itself always has `signed=false`. An external process signs the certificate. To record the result, call `POST /api/core/privacy/erasure-cases/{id}/evidence/attest` with `core.privacy.erasure.manage`. Supply `evidenceId`, `signedDocumentReference` and `signatureReference`. Each reference must start with `urn:` and fit within 500 bytes.
- The [service](../../apps/backend/src/Core/Privacy/Application/LegalDestructionPackageService.php) records the references, attesting account ID and time once in `privacy_legal_destruction_signatures`. It neither signs the document nor verifies the contents of an external signature. Repeated attestation and evidence belonging to a different case return 422. After attestation, `act.signed` becomes `true` and `act.documentReference` points to the signed document.

Restrict access to the export because it contains personal data. See [OpenAPI](../../contracts/openapi/core-privacy.yaml) for request and response fields.

## Retention

The database rejects ordinary changes and deletions of evidence. The `evidence_retain_until` date is independent of the resource’s retention period. Cleanup separately checks the policy, this date, the linked certificate’s `retain_until` and applicable holds. By default the command only reports how much data qualifies. Audit and outbox records have separate cleanup categories.
