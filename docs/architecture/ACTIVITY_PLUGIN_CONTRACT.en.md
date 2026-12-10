# Activity plugin contract

[Русский](ACTIVITY_PLUGIN_CONTRACT.md) · English

Every exercise type uses the [Activity Engine](ACTIVITY_ENGINE_V3.en.md). Education and Homework use `/api/activity`. Consumers do not implement their own grading handlers.

## Plugin methods

The owning contract is [ActivityPluginInterface](../../apps/backend/src/Activity/Application/ActivityPluginInterface.php).

| Methods | Purpose |
| --- | --- |
| `code()`, `version()`, `title()`, `category()`, `capabilities()` | Stable code, integer version, title, category, and capabilities |
| `configSchema()`, `defaultConfig()` | Supported settings, types, ranges, and defaults |
| `safeParticipantConfigKeys()` | Settings that participants may change only in open practice |
| `generateExercise(config, seed, content)` | Builds the exercise server-side from configuration, a seed, and optional content |
| `evaluate(config, exercise, submission, telemetry, content)` | Grades an attempt and returns scores, percentage, pass status, breakdown, metrics, manual review flag, telemetry verification status, and feedback |

## Adding a plugin

1. Implement the interface in `App\Activity\Infrastructure\Plugins` and register one plugin per code in `ActivityPluginRegistry`.
2. Define supported settings and defaults. Do not add aliases for retired codes or a parallel client-side final grader.
3. Test seed reproducibility, config validation, server grading, masking of answer keys, and replay of attempt completion.
4. Register the user-facing exercise in the shared runner so the editor, preview, and results use one implementation.

For example, `platform-math-sprint` generates mental arithmetic tasks and checks answers using the same contract. `HomeworkAttemptLinker` links results to homework. Sending the same completion key again does not create another result.
