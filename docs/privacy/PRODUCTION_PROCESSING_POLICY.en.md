# Data processing policy for production installation

[Русский](PRODUCTION_PROCESSING_POLICY.md) · English

Document describes a machine-readable deployment configuration contract. The authoritative source is JSON at path `PRIVACY_CONFIG_FILE`; the loader rejects incomplete files and template placeholders. Full structure: [example of configuration](../../docs/privacy-deployment.example.json).

Verified version example only describes the format. `apps/backend/tests/Fixtures/privacy/synthetic-production-policy.json` are intentionally synthetic data for loader testing in CI. No file is a corporate policy or legal evidence. This `deployment/privacy/deployment.json` is managed by the operator, not included in Git, and transmitted through a secure boundary of secrets and configuration.

## What is defined by the repository

The application defines a dictionary and the behavior of data categories and subjects, goal codes and reasons, processing roles, actions, and storage units, processors and recipients, transfer decisions, consent for distribution, prohibitions against destruction, restrictions, destruction, de-identification, and audit evidence. The uploaded definitions are transferred to existing registries; there are no second policies within the services.

The loader requires a non-empty description, base, data categories, subjects, storage policy, processing role, and definition of processing information for each objective. Links are allowed within the same installation file. Default distribution is prohibited; cross-border transmission is blocked until the applicable policy explicitly allows it.

## Operator's decision and legal owner

The following values cannot be obtained from the source code: they need to be approved and submitted in the specified JSON fields.

| Decision | Required fields | Expected content |
| --- | --- | --- |
| Organizational goal and explanation | `processingPurposeDefinitions[].code`, `.description` | Stable machine code and approved clear description |
| Data domain and subjects | `dataCategoryDefinitions[]`, `subjectCategoryDefinitions[]`, `processingPurposeDefinitions[].dataCategories`, `.subjectCategories` | Complete verified dictionaries and links |
| Legal Basis | `processingPurposeDefinitions[].legalBasisCode`, `.requiresConsent` | Supported code; agreement agreed with `requiresConsent` |
| Role and operations | `privacyProcessingRoleDefinitions[]` | Role of the operator or handler, links, categories, and allowed operations |
| Storage | `retentionPolicyDefinitions[]`, `.retentionPolicyCode` for each goal | Approved event start timestamp, duration/unit, action and destruction prohibition rule; duration is not displayed automatically |
| Handlers and receivers | `privacyProcessorDefinitions[]`, `privacyRecipientDefinitions[]` | Real name/reference, country, contract, categories and operation dates |
| Cross-border processing | `processingPurposeDefinitions[].crossBorderPolicy`, `privacyTransferDefinitions[]` | Actual route, country, notification/evidence, and regulator's decision |
| Public distribution | `processingPurposeDefinitions[].distributionAllowed`, `privacyDistributionConsentDefinitions[]` | Explicit approval, allowed categories/fields, version and document hash; otherwise prohibition |
| Destruction, anonymization and prohibitions | Fields of storage actions and existing configuration of prohibitions/destruction | Approved meaning of actions and processors; active prohibitions block destruction |
| Operator evidence | `privacyOperatorIdentity`, notification sections, security, residency, destruction and legal evidence | Current organization documents, references, dates and secrets |

Do not use the example as a production configuration. The values in the angular brackets are intentionally left blank as placeholders. Foundation, duration, processor identity, transfer status, distribution permission and organizational purpose remain undefined until provided by the responsible operator or legal owner.
