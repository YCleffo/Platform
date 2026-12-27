# Installation personal data configuration document

[Русский](README.md) · English

Place the verified production JSON in `deployment/privacy/deployment.json`. Docker Compose connects the directory only for reading in `/run/privacy`; `PRIVACY_CONFIG_FILE` indicates the file. The JSON is excluded from Git: it may contain references to evidence and HMAC key confirming destruction.

`docs/privacy-deployment.example.json` is used as the original structure description. Fill all definitions and evidence sections from the operator's documents, contracts, calendar, and storage schedule decisions. Empty lists and unfilled evidence intentionally leave production readiness check in `FAIL` — «error». `apps/backend/tests/Fixtures/privacy/synthetic-production-policy.json` are synthetic CI data only for loader verification; this is not a policy template or production evidence. Do not transfer the example or test file into the production environment as a ready-made policy.

The working days calendar must cover today and at least the next 31 days, contain a verified reference to the source and verification time; it must be updated until the end of coverage.

The JSON definition string keys match the PHP constructor parameter names of the corresponding `*Definition` classes. The `activeFrom`, `activeUntil`, `notificationSubmittedAt`, `regulatorReviewUntil` dates contain time zone offset. Unknown fields and unresolved references to targets are rejected. Versions of the consent document and SHA-256 are specified here and are not accepted from API clients. The detailed file includes all sections of the template. Data collection by staff requires approved `collectionNotices`: see [PRIVACY_COMPLIANCE_CORE.en.md](../../docs/architecture/PRIVACY_COMPLIANCE_CORE.en.md#collection-by-another-person).

`privacyDestructionEvidence.hmacKey` is transmitted as a secret; the storage period of the evidence must be verified to be at least three years. `privacyLegalEvidence` records the system name/code and destruction method, and if necessary, the handler name and address.

`/api/control/privacy/operator/requests/intake` before use, `/requests/{id}/resolve` and `/incidents` add in `commercial.privacy_operators` of authorized Control User and reference to the basis of authority. The request body links the verified subject without a user record to the ID of the payment profile, account, or receipt, and stores the URN of the external identity document. Correction or destruction of the changed payment contacts does not change the financial records.

For the established individual without a direct connection to the record, `subjectKind: "other"`, an answer regarding access or processing information requires `responseEvidenceReference` on a verified external response document.

When the optional Education is enabled, the base dependency package registers its storage and retention information, purposes, limitations, and destruction handler with its providers. The approved policy must still set goals `education`, rules, and evidence; the module does not automatically output production deadlines. The bytes of the Education file require a separate reservation procedure and re-destruction after restoration along with the DB snapshot.

Enter `CONTROL_PRIVACY_OPERATOR_NOTIFICATION` as a verified JSON object. If the notification is required, include `required: true`, `status: "submitted"`, `number`, `date`, `evidence_reference`, `registered_purposes`, `database_location_reference`. In case of verification failure, specify `required: false` and `exemption_reference`. Run `php bin/console control:privacy:check` in the Control Plane installation to see the missing evidence. The Core verification separately reports the absence of calendar, operator information, RCN notification, security, residency, and destruction evidence.
