# Universal Activity Engine

[Русский](ACTIVITY_ENGINE_V3.md) · English

The Activity Engine is the single runtime for typing trainers, math sprints, logic games, memory
exercises and assessments in Platform. Education and Homework consume it through the canonical
`/api/activity` contracts instead of maintaining per-module activity implementations.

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
Old keys (`durationSeconds`, `roundCount`, `mode: phrases`) are rejected with `422 invalid_input`.

## Runtime model

- `activity.items` stores the authoring descriptor and active version per organization.
- `activity.versions` stores immutable published config, content and policies.
- `activity.assignments` binds group, student or homework targets with an optional config override.
- `activity.attempts` stores participant state, answers, exercise snapshot, telemetry, evaluation
  and manual review.
- `activity.question_bank` stores reusable assessment questions per organization.

Attempt creation, draft saving and submission run through the Activity Engine with server time,
optimistic revisions, idempotency and assignment limits. Participants never receive answer keys
before results are published.

## Application services

`ActivityEngineService` is a thin application boundary. Authoring (items, versions, duplication,
assignments) is owned by `ActivityAuthoringService`; attempt start/draft/read by
`ActivityAttemptService`; evaluation, review, regrade, publication and invalidation by
`ActivityGradingService`; the question bank, analytics and plugin catalog are separate services.
`ActivityAccess` holds shared authorization/row access, and `ActivityAttemptRows` holds shared
expiry/finalization SQL. Transactions, revision checks, idempotency and after-commit events stay in
the owning service operation.

The frontend runner (`ActivityRunnerView.vue`) keeps the single authoritative countdown in
`useActivityCountdown.ts`, renders plugins through `activityRunnerPlugins.ts` and
`ActivityRunnerStage.vue`, saves drafts through one debounced in-flight queue, and applies only
responses with a current generation and a non-stale revision. Constructor preview, runner and
results all mount the same canonical plugin/runner components.

## API and permissions

The canonical API is `/api/activity`: plugins, items, versions, assignments, attempts, results,
analytics, question bank and assignment targets. Permissions are `activity.use`, `activity.create`,
`activity.assign`, `activity.review` and `activity.manage`.

When `EDUCATION_ENABLED=1`, `EducationActivityDomainPolicy` is bound, so Activity permissions are
checked together with Education organization membership and teacher/student roles. Homework links
attempts to assignments through `HomeworkAttemptLinker` and never duplicates grading logic.

## Adding a plugin

1. Implement `ActivityPluginInterface` in `App\Activity\Infrastructure\Plugins`.
2. Register it in `ActivityPluginRegistry`.
3. Define a canonical config schema and default config; choose a unique stable code.
4. Add contract tests for deterministic generation, grading, masking and config validation.
5. Document the activity in `docs/architecture/` and the plugin catalog if it is user-facing.

Do not add per-module handlers, aliases for removed codes, or client-side grading.
