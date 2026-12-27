# Expansion of personal data processing through data providers

[Русский](PRIVACY_MODULE_CONTRIBUTORS.md) · English

Module — personal data owner — registers categories, objectives, and storage policies via installation dependencies. Core does not import its domain classes. Codes are unique; schemas are verified during registry creation.

| Interface / registration | Module obligation |
| --- | --- |
| `PersonalDataContributor` / `personalDataContributors` | Only export permitted subject fields in a stable order within limits |
| `PersonalDataCorrectionContributor` / `personalDataCorrectionContributors` | Verify ownership and list of fields, trigger canonical domain change, return ID and path of modified fields |
| `PagedRetentionCandidateContributor` / `retentionCandidateContributors` | Extend `RetentionCandidateContributor` for scheduled evaluation. For one subject, order by resource UUID then purpose code (byte order), and resume strictly after the supplied pair even if the resource disappeared. Return all applicable purposes with their trigger times within the limit. |
| `LawfulProcessingBasisContributor` / `lawfulProcessingBasisContributors` | Confirm the active basis; save data for unknown basis |
| `ProcessingRestrictionContributor` / `processingRestrictionContributors` | Repeatedly apply the block ID restriction, keeping the main block in Core |
| `PersonalDataErasureHandler` | Perform only the declared action on the own resource type and align the repetition by element ID |

The information provider does not copy the original content into audit, outbound queue, request, or execution evidence. The correction participates in the orchestrator transaction. An external destruction action requires a separate verification by element ID: the Core transaction does not cover external storage.

Accessibility of the operation depends on the actually registered path. Access/export and correction require their respective providers. Information regarding processing requires full fulfillment of goals and definition registry; termination involves candidates, executors' restrictions and coverage. The general operation restriction is unavailable without a special execution path.

Destruction is checked for a specific subject: all candidates, evidence policy and appropriate processors are required. The global flag without the subject inventory does not guarantee deletion. Core registers the deletion of child resources and the deidentification of Person/human Account; external module receives no automatic implementation.

## Education when explicitly enabled

| Provider | Code / resource | Behavior |
| --- | --- | --- |
| Storage Candidates | `education.workspace_retention`, `education.workspace` | One region of the entity; one candidate for each configured target category `education`; start time is taken from real event |
| Legal Basis | `education.workspace_basis` | For purposes without consent, the basis is derived from active Account Core or organization membership; unknown retains data |
| Processing Limitation | `education.purpose_restriction` | Declares coverage for a target; main block remains in Core |
| Deletion | `education.workspace_erasure`, action `delete` | Removal of a region according to external keys, deletion of entity bytes, confirmation `education.privacy_receipts` by element ID; legal restrictions checked by Core |
| Export / Correction | `education.workspace`, `education.profile_correction` | Registered; own family relationships, invitation metadata and history are included without codes and hashes; do not replace storage/deletion |

Parent records belong to the same workspace lifecycle. `FamilyPrivacy` deletes invitations, activations, family history, and notifications until the deletion of FK dependencies; destruction of parent data preserves the educational history of its children. The active family relationship does not provide authority for a representative to perform Core Privacy operations. More details: [Parent workspace](EDUCATION_PARENT.en.md).

Production goals, policies, justification evidence, and deadlines are set via installation configuration. Synthetic tests are not considered its approved policy.

[Personal data Core](PRIVACY_COMPLIANCE_CORE.en.md) · [Storage and destruction](RETENTION_ERASURE.en.md)
