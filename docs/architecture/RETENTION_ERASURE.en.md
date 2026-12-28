# Storage, processing limitations and destruction

[Русский](RETENTION_ERASURE.md) · English

The storage assessment determines the feasibility of the action; the destruction executor executes it after re-checking. The previous `eligible_delete` is not a permanent permission for subsequent deletion.

## Policies and candidates

`RetentionCandidateContributor` lists the resources of the entity and all applicable goals. The candidate contains the resource/entity ID, goal codes and policies, the start event and time. The delivery provider does not replace the storage candidate source.

Policy defines an action and a explicit unit `calendar_days`, `working_days`, `hours` or `event_only`. The absence of the required duration or start event makes the policy incomplete. Production deadlines are not excluded from test values.

`RetentionEvaluator` checks the goal, policy, counting event, duration, destruction prohibition, basis, dependencies and action. Consent is granted based on the current statement without a sign of previous record; other bases require the provider to provide up-to-date evidence. An unknown state blocks destruction. If at least one applicable goal requires storage, the physical resource remains intact.

`RetentionDecisionService` serializes decisions for each resource and records only changes. The scheduler and `privacy/retention/evaluate --limit=100` share a transactional position in `core.privacy_retention_scan`. A run inspects at most the specified number of subjects and evaluates at most that many candidates. The command prints counters and `Pass complete`. An empty page with `no` means there are still subjects to inspect. No resources are deleted.

A pass has an upper subject UUID bound. Continuation within a subject uses contributor code, resource UUID and purpose code. UUIDs order the scan, not commits. After `yes`, the next run starts from the beginning to include late commits and policy changes. A failed transaction does not advance the position. Case planning always checks the subject independently of this scan.

## Processing blockings and destruction prohibitions

`privacy_processing_blocks` limits processing by subject, goal or semantic resource. `privacy_legal_holds` separately prohibits destruction. Creating a active logical restriction or destruction prohibition is idempotent; removal is repeatable. Deadlines are checked via the common `ClockInterface`.

Blocking is checked in domain paths of contacts, settings and organizations. The information provider does not store a parallel copy of the state. Turning off Account, archiving Person and rejecting consent do not constitute destruction.

For each purpose based on `consent`, specify the approved `consentRequiredCategories` in `processingPurposeDefinitions`. Include only categories from the purpose’s `dataCategories` whose use through `PrivacyResourceUsePolicy` requires current consent. An empty list is valid only when the approved scope includes no such operations. Deployment readiness reports a missing decision or a missing reviewable document for the selected scope.

Each covered access checks the subject, purpose, version and digest of the reviewed document. When multiple such purposes apply, each needs evidence. Withdrawal takes effect in the same transaction as the consent change. A new grant preserves independent blocks. This check applies to resource use and leaves withdrawal, subject access requests and lawful erasure available.

## Termination of processing

`POST /api/core/privacy/requests/{id}/processing-termination/execute` accepts request `in_progress`. The service collects goals, evaluates bases and creates blockings for goals where processing can be stopped. Constraint implementers must repeatedly apply the constraint by ID of the block.

Activating reason is recorded as a persistent target and may yield partial results. An unknown reason, missing information provider or technical error leaves the request open. The service does not delete data nor replace verification of execution with a different status.

## Deletion planning

The case belongs to Person and may be related to the subject request. Deletion planning gathers resources for all registered targets and creates one element per physical resource. No candidates, incomplete coverage of targets or more than 1000 candidates block deletion planning. Elements store IDs and codes rather than copies of deleted values.

Change in the candidate set after planning provides `candidate_set_changed`. Blocked and unsupported resources remain visible; they do not disappear from the result for the purpose of successful status.

### Checking obstacles before execution

Choose “Check erasure obstacles” in the case menu or the operations panel before starting a batch. The action calls `GET /api/core/privacy/erasure-cases/{id}/preflight` with `core.privacy.erasure.manage`. Selecting a case from the registry requires `core.privacy.read`. The case determines the subject. This check covers the subject’s links across organizations, takes no query parameters and returns only `data.blockers` without identifiers, names, command contents or record counts.

- `device.student.*` and `device.teacher.*` distinguish students and teachers, including a teacher whose students used someone else’s computer. The suffixes `session_open`, `session_closed` and `session_failed` indicate open, closed and failed sessions. The `command` suffix indicates a student reference in a command. `device.command.pending_review` indicates a command that cannot yet be released.
- `chat.room.sole_owner` indicates an active room with no other eligible owner. Check again after resolving ownership through the normal workflow.

The check changes nothing and does not authorize erasure. An empty list covers only these obstacles. A failed check provides no such assurance. Even closed shared sessions and completed commands with student references continue to block erasure pending an approved processing rule.

The preview cannot see the session or its start command before the assignment transaction commits. During execution the handler waits for the student record lock and checks references again. If erasure has already removed the record, a stale assignment fails without creating a session or command. For a teacher with access through a group, assignment locks both the student and teacher links to that group until commit. If either link is revoked before locking, access must be rechecked.

## Execution and processors

Recommendation blocking serializes performers. Processing is limited to batches of up to 100 elements. For each element, the transaction blocks the subject and task, re-collects goals, checks policy, basis, destruction prohibitions, dependencies, ownership, and compliance with the processor.

Core supports `delete` for own contacts, account settings, and organization memberships under acceptable policy. Active membership blocks actions. For Person and human Account, `anonymize` is supported: operational identifiers and credentials are destroyed, while UUID remains a neutral reference for external keys. Service and system Accounts do not fall into this category.

Processing order: child contacts, settings, membership, human Account, then Person. The Person processor refuses to work when there are remaining contacts, memberships, or active associated accounts. Repeating an already performed deidentification creates a neutral record and does not produce a second effect. Ordinary APIs do not restore the deidentified account.

There is no general destructive processor for consents, representation, subject requests, and legal documents. `delete`, `anonymize`, `pseudonymize` are different; the processor cannot arbitrarily replace an action.

Physical change of the Core, audit, proof of destruction, and completion of the element are atomic in nature. An error reverses the change and makes the element available for repetition. The external module must coordinate external actions outside this transaction by ID of the element.

### Work area Education

`education.workspace` — a resource belonging to an entity with ID of the entity. The information provider submits candidates for each configured goal in category `education`; the basis for selection besides consent is determined by the active account or membership in Core, and the unknown status retains data. The goal restriction declares coverage, but the main lock remains in Core; legal prohibitions against destruction are checked before the processor.

Processor `education.workspace_erasure` removes the Education metadata in the order of external keys, deletes only the bytes belonging to the file subject, unlinks external files from the deleted sessions, and writes `education.privacy_receipts(item_id, result)` last. Confirmation is stored in the module database; file bytes are outside the Core transaction, therefore a retry after partial failure is mandatory. A retry with the same ID of the element recognizes by confirmation; a new ID of the element after successful deletion is idempotently confirms completion. [Coverage Education](../education-database-coverage.en.md).

## Result and Evidence

The evidence of destruction contains ID, machine codes, HMAC reference to the resource, action, time, performer, and retention period. Values of the destroyed fields are not copied into it. The evidence policy is configured separately; the code rejects values older than three years.

The technical error does not cover the deadline for the entity’s request. The unsuccessful elements remain repetitive; a partial result confirms the obvious limitations and reasons. The completion of the request requires evidence of execution, not just a change in status. Technical export of evidence does not replace the signed organizational agreement.

`privacy/cleanup` processes limited categories per policy: audits, outbound/inbound queues, request history, expired restrictions/banes, storage solutions, old sessions, and destruction evidence. By default, a check without deletion is used. Active destruction bans and unapproved categories are retained. Financial history is not included in the general cleanup.

### Consent events in the audit log

General `audit` cleanup excludes consent events. The separate `consent_audit` category requires approved `auditDays`, `consentAuditDays` and explicit `consentAuditApproved: true` in the deployment's `privacyCleanup` object. The general duration can also be set with `SECURITY_AUDIT_RETENTION_DAYS`. The scheduler skips the category without approval and both durations.

Grant and withdrawal events become eligible only after both the general window since the event and the separate window since withdrawal have elapsed. Individual `retention_until` dates and active legal holds still apply. Active consents, unclassified historical records and events without a verified link are retained. The consent record, actor, original document version and evidence remain unchanged. Before enabling deletion, preview the selection with `php yii privacy/cleanup --category=consent_audit` without the delete flag.

### Reviewing completed cases

Run `php yii privacy/erasure/residuals --limit=100` to compare completed cases with the current inventories of installed modules. Pass the value of `next` as `--after=<UUID>` for the next page. Start again from the first page when modules or cases change.

The command prints case identifiers, resource types, counts and a technical check for the subject. `subjectCoverage=complete` indicates that the current candidate inventory and evidence policy pass the subject check. It does not authorize erasure or override holds. Investigate missing configuration or resources when the status is `incomplete`. It excludes retained anonymized person and account rows. Review the findings since some resources may have been created later. The command leaves the cases untouched and never schedules erasure.

### Key rotation and evidence cleanup

New records use `hmacKey` in the protected `privacyDestructionEvidence` configuration. Add the old key to `previousHmacKeys` when rotating. Keep this configuration in a secret store. Test export and verification before removing a key. Account for backups, older journals and retained evidence. New evidence records identify the signing key. Only the configured keys are checked for older records without an identifier.

Lifecycle cleanup verifies the reference and marks the original case item in the same transaction that removes the evidence. The marker stores no text, key or reference digest. Missing evidence without this marker requires investigation. Historical cases are never reclassified automatically. Restore snapshots predating migration 042 in isolation and upgrade the schema before replaying erasures.

## Backup copies and access

Remove from main DB does not delete old immutable backup copies immediately. Before servicing the restored copy, it is necessary to compare the deletion log and repeat the data deletion that was performed after creating the copy. If this is not possible, the restored system remains isolated.

`privacy/erasure/journal export` produces an encrypted snapshot of completed items and purpose references without erased values. The snapshot is bound to the installation and evidence policy. `verify` authenticates the journal and checks coverage against the current database. `replay` sends only missing actions to the standard executor using their original item IDs. The executor reassesses restrictions, policy and resource ownership. Neither timestamps nor ID order exclude events. Missing evidence, unavailable configuration, a legal hold or a resource mismatch require resolution before traffic resumes.

Console deletion requires explicit command, executor, and authority. The DB application role and access to lifecycle commands must be restricted separately; having a controlled session configuration does not make the superuser a secure production role.

[Personal data Core](PRIVACY_COMPLIANCE_CORE.en.md) · [Provider contracts](PRIVACY_MODULE_CONTRIBUTORS.en.md) · [Reservation](../operations/BACKUP_RESTORE.en.md)
