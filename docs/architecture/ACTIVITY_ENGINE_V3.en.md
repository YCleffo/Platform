# Universal Activity Engine

[Русский](ACTIVITY_ENGINE_V3.md) · English

The Activity Engine runs typing trainers, math sprints, logic games, memory exercises, and assessments.
`/api/activity` serves these workflows. The Education and Homework server adapters call
`ActivityEngineService` in the learning context.

## Plugin contract

Every activity type implements `App\Activity\Application\ActivityPluginInterface`:

- `code()`, `version()`, `title()`, `category()`, `capabilities()`.
- `configSchema()` - canonical config keys, types, ranges and defaults.
- `defaultConfig()` and `safeParticipantConfigKeys()`.
- `generateExercise(config, seed, content)` - deterministic, server-side exercise generation.
- `evaluate(config, exercise, submission, telemetry, content)` - server-side grading returning
  score, breakdown, metrics, manual-review flag and feedback.

`ActivityPluginRegistry` registers exactly one plugin per canonical code:

| Code | Plugin | Category |
| --- | --- | --- |
| `platform-typing` | `TypingActivityPlugin` | typing |
| `platform-math-sprint` | `MathSprintActivityPlugin` | math |
| `platform-logic` | `LogicActivityPlugin` | logic |
| `platform-memory` | `MemoryActivityPlugin` | memory |
| `platform-assessment` | `AssessmentActivityPlugin` | assessment |

There are no aliases for these identifiers. Installation data that used the former brand-prefixed
identifiers was renamed by `education/016_platform_brand.sql`.

Configuration uses the plugin schema only. For example, typing uses `timeLimitSeconds`, `language`,
`mode`, `difficulty` and `maxAttempts`; logic uses `rounds`, `difficulty`, `language` and
`maxAttempts`. Stored homework and activity configs were normalized by
`activity/005_activity_config_canonical.sql` and `education/030_activity_config_canonical.sql`.
The Education adapter rejects outdated settings with `422 invalid_input`. Activity's open practice
applies participant settings allowed by the plugin schema.

## Runtime model

- `activity.items` stores the authoring descriptor and active version per organization.
- `activity.versions` stores the configuration, content, and policies of a specific version.
- `activity.assignments` binds group, student or homework targets with an optional config override.
- `activity.attempts` stores participant state, answers, exercise snapshot, telemetry, evaluation
  and manual review.
- `activity.attempt_events` stores state transitions and result review events.
- `activity.question_bank` stores reusable assessment questions per organization.

The [foreign keys](../database/activity/Activity_v1.dbml) verify individual IDs. They do not by themselves ensure that a version belongs to the selected activity or that an assignment, attempt and activity share an organization. Check these relationships when writing or importing records, including the active version on each item. [Homework links](../../apps/backend/migrations/education/025_workspace_and_homework_integrity.sql) also require the recipient and attempt to belong to the same learning context.

Attempt creation, draft saving and submission run through the Activity Engine with server time,
optimistic revisions, idempotency and assignment limits. Participants never receive answer keys
before results are published.

Assignments and attempts reference a specific version. New records use the `activity` schema.
Assignments, attempt history, progress and achievements read from Activity. Both `assessment:` and `activity:` Realtime channels use `ActivityAccess::canSubscribe`, which denies subscriptions to trashed items. Historical Education tables remain for reconciliation and personal-data operations.
Migrations [002](../../apps/backend/migrations/activity/002_activity_consolidation.sql) and
[004](../../apps/backend/migrations/activity/004_activity_final_consolidation.sql) import older
records by identifier. The shared [migration timeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php)
orders the phases and rechecks selected imports.

[Education migration 034](../../apps/backend/migrations/education/034_activity_privacy_history.sql) verifies the source, participant, organization, version and result ownership. It fills missing typing and logic metrics, corrects revocation timestamps and removes account links that do not belong to the participant. Original snapshots remain available for reconciliation. Inconsistent ownership stops the migration.

[Participant export and erasure](../../apps/backend/src/Activity/Application/ActivityPrivacyService.php) use `participant_person_id`. Exports read attempts and results from Activity and exclude exercise snapshots, answer keys and reviewer notes. Assessment results appear after publication. During erasure Education releases homework references and removes the participant's source records. Removing an assignment preserves other participants' attempts.

`ActivityAuthoringService` locks the item inside the write transaction before reading the current
version and status. Saving edits updates a draft. First publication requires `publish: true` and
keeps that version. Republishing creates a new version so the published snapshot remains immutable.
Editors send the last `updatedAt` as `expectedUpdatedAt`. A mismatch returns HTTP 409
(`activity_changed`). Attempts use their own optimistic revision.

`GET /api/activity/items` counts only items the caller can access. Use `offset` and `limit`
(1–100, default 100) and follow `nextOffset` until it is null. Items in the trash are excluded
from the catalog and cannot be edited, assigned or started until restored.

## Application services

`ActivityEngineService` is a thin application boundary. Authoring (items, versions, duplication,
assignments) is owned by `ActivityAuthoringService`; attempt start/draft/read by
`ActivityAttemptService`; evaluation, review, regrade, publication and invalidation by
`ActivityGradingService`; the question bank, analytics and plugin catalog are separate services.
`ActivityAccess` checks access to records. `ActivityAttemptRows` holds shared expiry and finalization
SQL. Attempt grading, event registration, and invocation of the configured learning projection run
in the operation's transaction. Realtime delivery reads committed events.

The frontend runner (`ActivityRunnerView.vue`) keeps the single authoritative countdown in
`useActivityCountdown.ts`, renders plugins through `activityRunnerPlugins.ts` and
`ActivityRunnerStage.vue`, saves drafts through one debounced in-flight queue, and applies only
responses with a current generation and a non-stale revision. Activity owns the constructor,
question types, editors, and translations. Assessment preview reuses the runner plugin.
Review of saved attempts uses `UnifiedAttemptResultPanel`.

## API and permissions

`/api/activity` serves plugins, items, versions, assignments, attempts, results, analytics, and the
question bank. The [permissions migration](../../apps/backend/migrations/activity/001_activity_engine.sql)
registers `activity.use`, `activity.create`, `activity.assign`, and `activity.review`.
`X-Education-Organization` selects the organization. The HTTP adapter also accepts
`X-Platform-Organization` or `organizationId` when the primary header is absent.

With `EDUCATION_ENABLED=1`, `EducationActivityDomainPolicy` combines Activity permissions with
organization membership and the Education role. `HomeworkAttemptLinker` links the stored result to
the homework assignment. With Education disabled the runtime uses `DefaultActivityDomainPolicy`.

## Adding a plugin

Registration, exercise generation, and grading are described in the [plugin contract](ACTIVITY_PLUGIN_CONTRACT.en.md).
