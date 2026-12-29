# Retention, processing restrictions and erasure

[Русский](RETENTION_ERASURE.md) · English

Retention evaluation determines which action, if any, is currently allowed. Before carrying out a new erasure, the executor checks eligibility again. A previous `eligible_delete` decision does not grant permanent authorization.

## Policies and candidates

A `RetentionCandidateContributor` lists the subject’s resources and applicable processing purposes. Each candidate identifies the subject, resource, purpose, policy, trigger event and timestamp. Export contributors have a separate role.

A policy specifies an action and one of `calendar_days`, `working_days`, `hours` or `event_only`. The last option takes no duration. A missing trigger or a missing required duration prevents erasure. Configure production periods independently of test fixtures.

`RetentionEvaluator` checks the purpose, policy, trigger event, elapsed time, legal holds, lawful basis, dependencies and action. Consent requires a current record with review evidence, `legacy_record=false` and no withdrawal. For self-service and representative reviews the document version and digest must match the current definition. Other bases need a contributor that can determine their current status. An unknown basis blocks erasure. If any purpose still requires retention, the physical resource is kept.

`RetentionDecisionService` serializes decisions for each resource and records only changes. The scheduler and `privacy/retention/evaluate --limit=100` share a transactional position in `core.privacy_retention_scan`. A run inspects at most the specified number of subjects and evaluates at most that many candidates. The command prints counters and `Pass complete`. An empty page with `no` means there are still subjects to inspect. No resources are deleted.

A pass has an upper subject UUID bound. Continuation within a subject uses contributor code, resource UUID and purpose code. UUIDs order the scan, not commits. After `yes`, the next run starts from the beginning to include late commits and policy changes. A failed transaction does not advance the position. Case planning always checks the subject independently of this scan.

## Processing restrictions and legal holds

`privacy_processing_blocks` restricts processing for a subject, purpose or resource. `privacy_legal_holds` prevents erasure independently. Reapplying the same active restriction or hold and repeating its release are idempotent. Expiry checks use the shared `ClockInterface`.

Contacts, settings and organizations check restrictions in their domain operations. Contributors rely on the state held by Core. Disabling an account, archiving a person or withdrawing consent does not erase the data.

For each purpose based on `consent`, specify the approved `consentRequiredCategories` in `processingPurposeDefinitions`. Include only categories from the purpose’s `dataCategories` whose use through `PrivacyResourceUsePolicy` requires current consent. An empty list is valid only when the approved scope includes no such operations. Deployment readiness reports a missing decision or a missing reviewable document for the selected scope.

Each covered access checks the subject, purpose, version and digest of the reviewed document. When multiple such purposes apply, each needs evidence. Withdrawal takes effect in the same transaction as the consent change. A new grant preserves independent blocks. This check applies to resource use and leaves withdrawal, subject access requests and lawful erasure available.

## Termination of processing

`POST /api/core/privacy/requests/{id}/processing-termination/execute` handles requests in `in_progress`. The service requires complete coverage, 1 to 1,000 candidates and at most 100 distinct purposes. If any candidate for a purpose has an active basis, processing for that purpose continues. For all other resolved purposes the service creates blocks. Restriction contributors must be able to reapply each block by ID.

The request becomes `completed` when no purposes remain active, or `partially_completed` when at least one does. A retry returns the recorded execution ID. An unknown basis, missing contributor or technical failure leaves the request open. Terminating processing does not erase records.

## Planning erasure

An erasure case belongs to one person and may link to a data subject request. The planner collects candidates for all registered purposes and creates one item per physical resource. It requires complete contributor coverage for this subject and 1 to 1,000 candidates. Items store identifiers and codes without copying the values to be erased.

During ordinary execution a new resource outside the plan triggers `candidate_set_changed`. If no candidate remains for the current item, the result is `candidate_missing`. A change to an already planned action or its policy can block the item with `plan_changed`. Blocked and unsupported items remain visible.

### Checking obstacles before execution

Choose “Check erasure obstacles” in the case menu or the operations panel before starting a batch. The action calls `GET /api/core/privacy/erasure-cases/{id}/preflight` with `core.privacy.erasure.manage`. Selecting a case from the registry requires `core.privacy.read`. The case determines the subject. This check covers the subject’s links across organizations, takes no query parameters and returns only `data.blockers` without identifiers, names, command contents or record counts.

- `device.student.*` and `device.teacher.*` distinguish students and teachers, including a teacher whose students used someone else’s computer. The suffixes `session_open`, `session_closed` and `session_failed` indicate open, closed and failed sessions. The `command` suffix indicates a student reference in a command. `device.command.pending_review` indicates a command that cannot yet be released.
- `chat.room.sole_owner` indicates an active room with no other eligible owner. Check again after resolving ownership through the normal workflow.

The check changes nothing and does not authorize erasure. An empty list covers only these obstacles. A failed check provides no such assurance. Even closed shared sessions and completed commands with student references continue to block erasure pending an approved processing rule.

The preview cannot see the session or its start command before the assignment transaction commits. During execution the handler waits for the student record lock and checks references again. If erasure has already removed the record, a stale assignment fails without creating a session or command. For a teacher with access through a group, assignment locks both the student and teacher links to that group until commit. If either link is revoked before locking, access must be rechecked.

## Execution and handlers

A PostgreSQL advisory lock serializes batches for each case. The default batch contains up to 25 items, with a configurable limit of 1 to 100. Each item runs in its own transaction with locks on the subject, case and item. The executor first checks for a previously completed operation. For a new erasure it reassesses the purposes, policy, lawful basis, legal holds, dependencies, ownership and handler support.

Core supports `delete` for the subject’s contacts, account settings and organization memberships. Ordinary processing requires membership status `left`. For people and human accounts, `anonymize` removes identifying fields and credentials while preserving UUIDs used as foreign keys. This path excludes service and system accounts.

Child resources and module data take precedence over human accounts, with the person processed last. Within the same priority, the executor sorts by attempt count, handler dependency order and item ID. Human accounts require cleared settings. A person requires cleared contacts and memberships and no remaining linked accounts except fully anonymized human accounts. A retry recognizes an already anonymized record. Regular APIs cannot restore the erased identity.

There is no general erasure handler for consents, representation records, data subject requests or legal documents. Each handler must support the requested action. `delete`, `anonymize` and `pseudonymize` are distinct.

The database change, audit event, evidence and item completion commit together. A failure rolls them back and leaves the item available for another attempt. Chat, Activity, Device Management, Media and Realtime handlers based on `SubjectErasureHandler` use `core.privacy_erasure_items.subject_deleted_at` to recognize a completed operation. The `activity.mafia` handler checks `activity.privacy_receipts`. Workspace and Storage check `workspace.privacy_receipts` and `storage.privacy_receipts` respectively. Storage queues physical deletion separately.

### Education workspace

`education.workspace` identifies one subject’s workspace by the person’s UUID. The contributor returns one candidate per configured purpose in the `education` category. For purposes that do not require consent, an active human Core account or active membership supplies the basis. An unknown basis preserves the data. Core owns the processing block and checks legal holds. Before erasing a teacher’s roster, the handler also checks the affected learners’ holds, retention decisions and device dependencies.

`education.workspace_erasure` deletes metadata in foreign key order and detaches other owners’ files from removed lessons. It queues object keys in `education.object_cleanup` and writes `education.privacy_receipts(item_id, result)` last in the same transaction. A retry for the same item returns the recorded result. The receipt confirms the database operation. To remove unreferenced objects from S3, run `php yii education:cleanup-objects` separately. The command rechecks references under the backup and object locks. Referenced objects and failed deletions remain queued. See [Education coverage](../education-database-coverage.en.md) and [Storage operations](../operations/STORAGE_02.en.md).

## Outcomes and evidence

The technical evidence contains IDs, machine codes, an HMAC reference to the resource, the action, timestamp, executor and retention deadline. It omits the erased field values. `privacyDestructionEvidence` requires at least 1,096 calendar or working days, or 26,304 hours, and an `hmacKey` of at least 32 bytes. The [separate legal package](../privacy/PERSONAL_DATA_DESTRUCTION_EVIDENCE.en.md) includes personal names.

A technical failure leaves the data subject request open and failed items available for another attempt. Partial outcomes record the limitations and reasons. Closing the request requires evidence of execution. The technical export is separate from the organization’s signed certificate.

`php yii privacy/cleanup --category=<category>` previews eligible rows. The default limit is 100 and `--limit` accepts 1 to 1,000. Deletion requires `--execute`. Separate policies cover audit events, outbox and inbox records, request history, expired processing restrictions and holds, retention decisions, old sessions and destruction evidence. Active legal holds and categories without approved periods are preserved. Financial history is outside this command’s scope.

### Consent events in the audit log

General `audit` cleanup excludes consent events. The separate `consent_audit` category requires approved `auditDays`, `consentAuditDays` and explicit `consentAuditApproved: true` in the deployment's `privacyCleanup` object. The general duration can also be set with `SECURITY_AUDIT_RETENTION_DAYS`. The scheduler skips the category without approval and both durations.

Grant and withdrawal events become eligible only after both the general window since the event and the separate window since withdrawal have elapsed. Individual `retention_until` dates and active legal holds still apply. Active consents, unclassified historical records and events without a verified link are retained. The consent record, actor, original document version and evidence remain unchanged. Before enabling deletion, preview the selection with `php yii privacy/cleanup --category=consent_audit` without the delete flag.

### Reviewing completed cases

Run `php yii privacy/erasure/residuals --limit=100` to compare completed cases with the current inventories of installed modules. Pass the value of `next` as `--after=<UUID>` for the next page. Start again from the first page when modules or cases change.

The command prints case identifiers, resource types, counts and a technical check for the subject. `subjectCoverage=complete` indicates that the current candidate inventory and evidence policy pass the subject check. It does not authorize erasure or override holds. Investigate missing configuration or resources when the status is `incomplete`. It excludes retained anonymized person and account rows. Review the findings since some resources may have been created later. The command leaves the cases untouched and never schedules erasure.

### Key rotation and evidence cleanup

New records use `hmacKey` in the protected `privacyDestructionEvidence` configuration. Add the old key to `previousHmacKeys` when rotating. Keep this configuration in a secret store. Test export and verification before removing a key. Account for backups, older journals and retained evidence. New evidence records identify the signing key. Only the configured keys are checked for older records without an identifier.

Lifecycle cleanup verifies the reference and marks the original case item in the same transaction that removes the evidence. The marker stores no text, key or reference digest. Missing evidence without this marker requires investigation. Historical cases are never reclassified automatically. Restore snapshots predating migration 042 in isolation and upgrade the schema before replaying erasures.

## Backups and access

Erasure from the primary database leaves older immutable backups intact. Keep a restored instance isolated until the erasure journal has been checked and subsequent erasures have been replayed.

`privacy/erasure/journal export` seals an encrypted snapshot of cases with completed items, including the purposes and any unfinished items. It excludes erased values and is bound to the installation and evidence policy. `verify` checks authenticity and coverage against the connected database. `replay` restores unfinished items without executing them. For missing completed actions, it uses the original item IDs and checks active legal holds, dependencies and resource ownership. The source already made the erasure decision. Replay does not recalculate retention periods or lawful bases from the older snapshot. Missing resources are counted separately. Resolve every outstanding case before restoring traffic. See [backup and recovery](../operations/BACKUP_RESTORE.en.md).

`php yii privacy/erasure/execute --case=<UUID> --executor-account=<UUID>` runs one batch. The command uses the supplied executor ID for accountability. It does not authenticate an HTTP session or look up the operator’s RBAC grants. Restrict shell access and database permissions separately. Check `status`, `completed`, `blocked`, `failed` and `pending` even when the command exits successfully.

[Core privacy](PRIVACY_COMPLIANCE_CORE.en.md) · [Contributor contracts](PRIVACY_MODULE_CONTRIBUTORS.en.md) · [Backup and recovery](../operations/BACKUP_RESTORE.en.md)
