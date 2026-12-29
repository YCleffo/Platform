# Activity plugin contract

[Русский](ACTIVITY_PLUGIN_CONTRACT.md) · English

Every exercise type uses the [Activity Engine](ACTIVITY_ENGINE_V3.en.md). Clients call `/api/activity`. Education and Homework server adapters call `ActivityEngineService`.

## Plugin methods

The owning contract is [ActivityPluginInterface](../../apps/backend/src/Activity/Application/ActivityPluginInterface.php).

| Methods | Purpose |
| --- | --- |
| `code()`, `version()`, `title()`, `category()`, `capabilities()` | Stable code, integer version, title, category, and capabilities |
| `configSchema()`, `defaultConfig()` | Supported settings, types, ranges, and defaults |
| `safeParticipantConfigKeys()` | Settings that participants may change only in open practice |
| `generateExercise(config, seed, content)` | Builds the exercise server-side from configuration, a seed, and optional content |
| `evaluate(config, exercise, submission, telemetry, content)` | Grades an attempt and returns scores, percentage, pass status, breakdown, metrics, manual review flag, telemetry verification status, and feedback |

Initial grading and regrading receive the attempt configuration and the stored exercise. Generate the server snapshot with the fields needed for grading. The interface's `content` parameter is optional. The public attempt projection reveals answer details according to its reveal policy.

## Adding a plugin

1. Implement the interface in `App\Activity\Infrastructure\Plugins` and register one plugin per code in `ActivityPluginRegistry`.
2. Define supported settings and defaults. Do not add aliases for retired codes or a parallel client-side final grader.
3. Test seed reproducibility, config validation, server grading, masking of answer keys, and replay of attempt completion.
4. Add the entry to `activity.plugins` in a new Activity migration. The organization switch uses this code through `ActivityPluginAvailability`. Test disabling and re-enabling the module in one organization while another organization continues to use it.
5. Register the exercise in `activityRunnerPlugins.ts`, add its name in both languages to `activityI18n.ts` and document its settings in the catalog. Assessment preview uses the runner plugin. The shared results panel displays saved attempts for review.
6. For built-in exercises that create a default item, add `activity.description.<code>` to both Core catalogs. `ActivityCatalogText` translates recognized default descriptions on authorless items in the catalog and search. `QuizActivityPlugin` requires an authored board and has no default item.
7. If the plugin produces result text, register it in `ActivityFeedback` and add RU/EN translations. Score summaries use `activity.feedback.<code>` with `score`, `max` and `percent`. Typing also accounts for whether speed was measured. Preserve the reviewer’s own words and check that translation cannot reveal unpublished results.

The multiplayer `platform-mafia` module uses the same catalog and a dedicated [room contract](ACTIVITY_ENGINE_V3.en.md#mafia). The API returns a personal snapshot for the host and each player. WebSocket events signal state changes.

For example, `platform-math-sprint` generates mental arithmetic tasks and checks answers using the same contract. `HomeworkAttemptLinker` links results to homework. Sending the same completion key again does not create another result.
