# How modules contribute to personal data operations

[Русский](PRIVACY_MODULE_CONTRIBUTORS.md) · English

A module registers its data categories and contributors through dependency injection. The deployment supplies processing purposes and retention policies. Core uses public interfaces. Registries validate codes and reject duplicates.

| Interface / registration | Module obligation |
| --- | --- |
| `PersonalDataContributor` / `personalDataContributors` | Only export permitted subject fields in a stable order within limits |
| `PersonalDataCorrectionContributor` / `personalDataCorrectionContributors` | Verify ownership and permitted fields, apply the domain change and return the resource ID and modified field paths |
| `PagedRetentionCandidateContributor` / `retentionCandidateContributors` | Extend `RetentionCandidateContributor` for scheduled evaluation. For one subject, order by resource UUID then purpose code (byte order), and resume strictly after the supplied pair even if the resource disappeared. Return all applicable purposes with their trigger times within the limit. |
| `LawfulProcessingBasisContributor` / `lawfulProcessingBasisContributors` | Resolve the current basis. Preserve the resource when the basis is unknown |
| `ProcessingRestrictionContributor` / `processingRestrictionContributors` | Apply a restriction idempotently by block ID. Core owns the block |
| `PersonalDataErasureHandler` / `personalDataErasureHandlers` | Handle only the declared resource type and action. Reconcile retries by case item ID |

Contributors keep raw field values out of audit events, the outbox, the request and technical execution records. Corrections run in the orchestrator’s transaction. External storage changes need separate reconciliation because the database transaction cannot roll them back.

Available operations depend on registered contributors. Access and export use export contributors. Corrections have their own registry. Providing processing information requires complete purpose coverage and definitions. Processing termination requires retention candidates and restriction handlers for the relevant purposes. A request for a general restriction still needs a dedicated execution path.

Erasure depends on the subject’s actual inventory, complete candidates, an evidence policy and handlers for the intended actions. Core provides handlers for its child resources and for anonymizing people and human accounts. Each module supplies handlers for the resources it owns. `ReleasesErasureReferences` declares which references must be removed first. `ErasurePreflight` provides a read-only check for obstacles.

## Education when explicitly enabled

| Provider | Code / resource | Behavior |
| --- | --- | --- |
| Retention candidates | `education.workspace_retention`, `education.workspace` | One workspace per subject. Each applicable `education` purpose uses its own policy and actual trigger timestamp |
| Lawful basis | `education.workspace_basis` | For purposes independent of consent, an active human account or active organization membership in Core supplies the basis. An unknown state preserves the data |
| Processing restrictions | `education.purpose_restriction` | Declares purpose coverage. The block remains in Core |
| Erasure | `education.workspace_erasure`, action `delete` | Core checks legal holds. The handler removes metadata in foreign key order, queues object keys in `education.object_cleanup` and records `education.privacy_receipts` by item ID. Physical deletion runs separately |
| Export and correction | `education.workspace`, `education.profile` | The export includes family links, invitation metadata and history without invitation codes or hashes. [ProfileCorrection](../../apps/backend/src/Education/Infrastructure/ProfileCorrection.php) accepts only `displayName` for the subject’s own profile. Pass `null` to clear it or nonblank text up to 160 characters |

Parent records follow the same workspace lifecycle. `FamilyPrivacy` clears invitations, activations, family history and related notifications before removing the linked records. Erasing a parent’s data preserves the children’s learning history. An active family link alone grants no authority to act as a representative in Core privacy operations. See the [parent workspace](EDUCATION_PARENT.en.md).

Configure approved purposes, policies, evidence of lawful bases and deadlines for each deployment. Test fixtures provide synthetic examples only.

[Core privacy](PRIVACY_COMPLIANCE_CORE.en.md) · [Retention and erasure](RETENTION_ERASURE.en.md)
