# Universal Activity Engine

[Русский](ACTIVITY_ENGINE_V3.md) · English

Activity runs typing practice, CPS, quizzes, Mafia, math sprints, logic games, memory exercises and assessments.
`/api/activity` serves these workflows. The Education and Homework server adapters call
`ActivityEngineService` in the learning context.

## Organization settings

Open Activity modules in `/activities`. An active member with `activity.use` and `core.organizations.manage` can change the switches for the selected organization. `GET /api/activity/modules` returns `canManage` and the module list. The `available` flag reflects installation status and `enabled` reflects effective access. `PUT /api/activity/modules/{id}` accepts only `enabled`. The ID is the module code.

[Migration 006](../../apps/backend/migrations/activity/006_organization_plugins.sql) adds `activity.organization_plugins`. Installed modules default to enabled when there is no override. `ActivityPluginAvailability` checks the setting on reads and under a shared lock on writes. A switch takes an exclusive lock for that organization and module code. The `activity.modules.changed` event updates open pages and navigation.

Disabling a module hides its activities, assignments, attempts, results and related notifications. Direct requests return `404 module_unavailable`. Re-enabling restores saved records. The shared question bank requires at least one of `platform-quiz` and `platform-assessment`. Disabling Mafia ends open games with the `cancelled` result. The next game gets a new ID.

## Plugin contract

Each exercise implements [ActivityPluginInterface](ACTIVITY_PLUGIN_CONTRACT.en.md) from `App\Activity\Application`. The plugin defines its code, version, title, category, capabilities, configuration schema and allowed practice settings. `generateExercise(config, seed, content)` builds the exercise on the server. `evaluate(config, exercise, submission, telemetry, content)` computes the result, metrics, breakdown and need for manual review.

`ActivityPluginRegistry` registers exactly one plugin per canonical code:

| Code | Plugin | Category |
| --- | --- | --- |
| `platform-typing` | `TypingActivityPlugin` | typing |
| `platform-cps` | `CpsActivityPlugin` | clicks per second |
| `platform-quiz` | `QuizActivityPlugin` | topic quiz |
| `platform-math-sprint` | `MathSprintActivityPlugin` | math |
| `platform-logic` | `LogicActivityPlugin` | logic |
| `platform-memory` | `MemoryActivityPlugin` | memory |
| `platform-assessment` | `AssessmentActivityPlugin` | assessment |

The registry uses the codes above. Migration `education/016_platform_brand.sql` updates earlier identifiers. Plugin schemas define practice settings. For Typing, `mode` selects the content and `submode` selects the exercise format. A timer uses `timeLimitSeconds` from 10 to 600. Untimed exercises return 0 for the timer. Logic accepts 3–20 rounds. Both plugins support `language`, `difficulty` and `minAccuracy`. Education also validates `maxAttempts` from 1 to 20 for assignments. Free practice uses only participant settings allowed by the plugin.

Migrations `activity/005_activity_config_canonical.sql` and `education/030_activity_config_canonical.sql` normalized stored settings. The [Education adapter](../../contracts/openapi/education-activities.yaml) rejects outdated fields such as `durationSeconds` and `roundCount` in the configuration with `422 invalid_input`. When finishing a Typing attempt through Education, send `typedText` or `typed`. If supplied, `elapsedSeconds` must match the exercise timer. Read `durationSeconds` from the result. For Logic, the options are strings. Send `answers` keyed by round ID or a list of `roundId` and `optionId` pairs. An omitted answer counts as incorrect.

The catalog calls `POST /api/activity/plugins/{id}/bootstrap` on demand for typing and CPS. CPS measures clicks over a fixed interval or time to a fixed click count. The client sends `clicks` and `elapsedMs`. The server validates the goal and calculates the rate. Results carry `telemetryVerified=false`. Analytics for `platform-cps` returns personal bests by goal over the entire authorized history. A quiz requires a published board. See [quiz authoring and play](ASSESSMENT_ARCHITECTURE.en.md).

For an enabled quiz plugin, `bootstrap` returns `422 quiz_requires_questions`. For other registered and enabled plugins, the server serializes concurrent requests per organization and plugin. It looks for a published entry with no author (`author_person_id IS NULL`), an active version and `public_catalog` or `organization` visibility, excluding trashed entries. It selects the first match by `created_at`, then `id`, and creates a built-in entry if none qualifies. Opening it first grants no right to edit the entry or view other people's attempts. [Migration 008](../../apps/backend/migrations/activity/008_built_in_activities.sql) removed the accidental author from earlier built-in entries that nobody had edited.

Editing or closing an item requires active membership, `activity.use`, `activity.create` and either authorship or a `core.admin` or `core.superadmin` role. A built-in entry has no author. The `core.organizations.manage` grant allows module switches and grants no access to other authors' work by itself. [Workspace](WORKSPACE_ARCHITECTURE.en.md) checks trash operations. Moving a built-in entry to the trash requires `workspace.use` plus one of those roles or `workspace.manage`. Active assignments block the operation with `409 activity_active_cannot_trash`.

## Memory

In `grid` mode all cells appear together. In `sequence` mode they appear one at a time in server order during `previewMs`. Both modes grade the set of selected cells. For `sequence`, the server numbers rounds within each attempt starting at 1. It stores all rounds and their numbers with the attempt in one transaction. Retrying a start with the same `idempotencyKey` returns the saved attempt. Gaps in the numbering are preserved. The client submits answers by round ID. Older snapshots without round numbers still show all cells together.

## Mafia

The `platform-mafia` module uses the [room API](../../contracts/openapi/activity.yaml) with the required `X-Platform-Organization` header. A host with `activity.create` opens a room at `/activities/mafia`. Online play requires 6 to 25 players. The host and all players need `activity.use` and `realtime.connect`. Players mark themselves ready on their own devices. At the table the host enters 4 to 25 names, chooses the roles and records moves.

The server deals roles and determines turn order. The mafia, doctor and detective act at night. Dawn leads to discussion and voting. A tie or a winning abstention leaves everyone in the game. Citizens win when the last mafia member is eliminated. The mafia wins when it has at least as many players as the rest of the town.

[Migration 007](../../apps/backend/migrations/activity/007_mafia.sql) stores games, seats, ballots and command IDs in `activity`. `MafiaService` locks the game, checks current memberships and grants, then commits the command and its event together. The `step` changes on phase transitions. Players can vote concurrently in one step. The `revision` advances on each accepted change. Retrying the same `commandId` with the original input returns the current snapshot. The `scheduler:run` worker advances expired online phases by server time. The host can advance manually.

The current host and participants receive personalized snapshots. Players see their own role and vote and the roles of eliminated players. Mafia members see their teammates. The host sees all roles and ballots. A resolved investigation is visible to the detective and host. `MafiaPrivacy` handles participant export and erasure. See [live updates](REALTIME_ARCHITECTURE.en.md).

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

Assignments and attempts reference a specific version. New records use the `activity` schema. Assignments, attempt history, progress and achievements read from Activity. Both `assessment:` and `activity:` Realtime channels use `ActivityAccess::canSubscribe`, which denies subscriptions to trashed items.

[Education](EDUCATION_BACKEND.en.md) uses `education.activity_definitions` to list and validate the exercises available to an organization. The journal uses `education.activity_journal_sync.delivery_key` to ignore repeated or older revisions of an attempt.

Migrations [002](../../apps/backend/migrations/activity/002_activity_consolidation.sql) and [004](../../apps/backend/migrations/activity/004_activity_final_consolidation.sql) import earlier records by identifier. When Education is enabled and its ledger does not yet contain `025_workspace_and_homework_integrity.sql`, the [migration timeline](../../apps/backend/src/Shared/Database/MigrationTimeline.php) checks assessment, version, assignment and attempt IDs and fills gaps in the question bank before Activity 004. During student erasure, [ActivityPrivacy](../../apps/backend/src/Education/Infrastructure/ActivityPrivacy.php) removes historical results before deleting the student's attempts. When an assignment is removed, retained attempts by other participants have their `assignment_id` cleared.

[Education migration 034](../../apps/backend/migrations/education/034_activity_privacy_history.sql) verifies the source, participant, organization, version and result ownership. It fills missing typing and logic metrics, corrects revocation timestamps and removes account links that do not belong to the participant. Original snapshots remain available for reconciliation. Inconsistent ownership stops the migration.

[Participant export and erasure](../../apps/backend/src/Activity/Application/ActivityPrivacyService.php) use `participant_person_id`. Exports read attempts and results from Activity and exclude exercise snapshots, answer keys and reviewer notes. Assessment results appear after publication. During erasure Education releases homework references and removes the participant's source records. Removing an assignment preserves other participants' attempts.

The `activity.attempts` resource in the `activity` category covers a participant's attempts across organizations. Activity registers it independently of Education and exports a separate section in pages of 200 attempts. Erasure requires a separate Core case item authorized for `delete`. Attempts remain when a policy or trigger is missing or a hold applies.

When a case also includes `education.workspace`, Education declares the references to attempts through [ReleasesErasureReferences](../../apps/backend/src/Core/Privacy/Application/ReleasesErasureReferences.php). Core blocks attempt erasure until the workspace item finishes. Journal replay follows the same order and leaves cases with unresolved items open.

`ActivityAuthoringService` locks the item inside the write transaction before reading the current
version and status. Saving edits updates a draft. First publication requires `publish: true` and
keeps that version. Republishing creates a new version so the published snapshot remains immutable.
Editors send the last `updatedAt` as `expectedUpdatedAt`. A mismatch returns HTTP 409
(`activity_changed`). Attempts use their own optimistic revision.

The review, regrade and publication actions send `revision`. The server compares it while holding the attempt lock and returns HTTP 409 on a mismatch. A result has one version. A reviewer must withdraw a published result before saving a private draft with `publish: false`. Participants see the current grade and comments allowed by the reveal policy after publication. Review history metadata stays with reviewers. The participant events `activity.attempt.results_published` and `activity.attempt.results_unpublished` carry only `attemptId` for a fresh read.

The question bank and reviewable attempts accept `offset` and `limit` for up to 200 records per page.
The server applies filters and permissions before calculating `nextOffset`, which is `null` on the last page.
Manual and imported questions use the same validation. Catalog and question searches treat `%` and `_` literally.

`GET /api/activity/items` counts only items the caller can access. Use `offset` and `limit`
(1–100, default 100) and follow `nextOffset` until it is `null`. Items in the trash are excluded
from the catalog and cannot be edited, assigned or started until restored.

Submitted work remains in the review queue even after the trash is emptied. If the definition is unavailable,
reviewers open the individual attempt from the queue. The server checks access to the attempt and returns
`canReview`. Saving a grade checks permissions again.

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

`POST /api/activity/assignments/{id}/revoke` is available to the assigner, an organization administrator or a teacher with assignment permission and access to the target group or learner. Assignment lists expose this permission as `canRevoke`. An assignment created by homework is not revoked separately: `canRevoke` is `false` and the request fails with `409 assignment_managed_by_homework`. Revocation locks the assignment, sets it and unfinished attempts to `CANCELLED`, preserves answers, history and graded work, and notifies participants without a link to the revoked assignment. The open runner refreshes on `activity.attempt.cancelled`. Repeated requests return the original revocation time without sending duplicate notices.

`/api/activity` serves plugins, items, versions, assignments, attempts, results, analytics and the question bank. The catalog, editor and runner use the shared organization context from `/api/workspace/context` without requiring `chat.use`. The client ignores late responses after an organization switch.

The catalog and [Workspace search](WORKSPACE_ARCHITECTURE.en.md) show default built-in descriptions in the [request locale](INTERNATIONALIZATION.en.md). The `q` filter matches the title and displayed description before pagination. Translation applies only to recognized default text on authorless items. Item details return the saved description for editing. Duplicating an item saves the title suffix and any built-in default description in the request locale. Authored descriptions are copied as written.

The API returns a system message in the request locale or the teacher’s original comment in `evaluation.feedback`. The server first checks access and removes undisclosed results. Until publication the participant sees a pending notice and has no access to scores or comments. Changing language leaves attempt history intact.

The client sends `X-Platform-Organization`. Exercise endpoints also accept `X-Education-Organization` and `organizationId` in the query or JSON body. Conflicting identifiers return `400 conflicting_organization_context`.

[Activity permissions](../../apps/backend/migrations/activity/001_activity_engine.sql) govern browsing and running activities (`activity.use`), creation (`activity.create`), assignment (`activity.assign`) and review (`activity.review`). Only the author or an organization administrator with `activity.create` can edit an activity.

Another person's attempt can be reviewed by an organization administrator or, with `activity.review`, by the activity author or the person who assigned it. With Education enabled, the student's teacher and a teacher allowed to assign to the same group or student can review it too. Authors and assigners cannot review their own attempts.

When the `activity` module is disabled, its API returns `404 module_unavailable`. Activity subscriptions and assignment notifications are unavailable. Disabling Education preserves personal assignments and assignments in accessible chats.

Assigning to `targetType=room` requires `activity.assign` and current access to the chat. `ChatRoomVisibility` selects participants with `activity.use` for their actual account, organization and room context. Leaving the room ends access through that assignment.

`ActivityDomainPolicyInterface::assignmentAccess` checks assignment access. `GET /api/activity/assignments` applies `offset` and `limit` (1–100, default 100) after checking access and module availability. Assignments are ordered newest first. Pass `nextOffset` as `offset` with the same filters until it is `null`.

Authors, reviewers and parents need a separate participant grant to run an assignment. For Education targets, `EducationActivityDomainPolicy` checks the student's current account link, group enrollment and processing restrictions. Parents can view a child's data only through a confirmed family link. Attempts restricted for the family are excluded from history and aggregate calculations.

For metadata changes alone, the editor omits `content` to preserve questions and answer keys.

With `EDUCATION_ENABLED=1`, `EducationActivityDomainPolicy` combines Activity permissions with
organization membership and the Education role. `HomeworkAttemptLinker` links the stored result to
the homework assignment. With Education disabled the runtime uses `DefaultActivityDomainPolicy`.

For homework, Education requests the built-in catalog entry or specifies a published assessment.
`ActivityAuthoringService` checks access to the activity and student, creates the assignment and
synchronizes the deadline. Moving the deadline requires access to the homework itself and applies to
all its recipients, including those who have left. Education sends the publication notice. Submissions notify the assigner.
Each regrade advances the attempt revision to update the journal.

## Adding a plugin

Registration, exercise generation, and grading are described in the [plugin contract](ACTIVITY_PLUGIN_CONTRACT.en.md).
