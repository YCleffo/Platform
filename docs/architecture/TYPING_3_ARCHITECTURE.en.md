# Typing trainer

[Русский](TYPING_3_ARCHITECTURE.md) · English

The typing trainer uses the `platform-typing` plugin in the [Activity Engine](ACTIVITY_ENGINE_V3.en.md). Open practice and assigned exercises create separate attempts, so multiple exercises on the same day have separate results. Activity enforces any assignment-specific limits.

## Input and chart

- [typingEngine.ts](../../apps/frontend/src/modules/activity/typing/typingEngine.ts) splits text into graphemes with `Intl.Segmenter`, compares input against the exercise, and prepares chart data.
- WPM is correct characters divided by five and then by elapsed minutes. Raw WPM uses all typed characters. Accuracy is the share of correct characters. Consistency is calculated from variation in WPM samples.
- Speed and error samples are stored in `wpmSamples`. After completion, the UI reads the saved attempt result. `Tab` and `Shift+Tab` move focus without restarting the exercise.
- The on-screen keyboard indicates physical RU/EN keys, Shift and Caps Lock, and reflects key presses. The server generates `keys`, `python` and `js` exercises alongside existing exercises. Programming exercises use the English keyboard layout.
- In open practice, `repeatAttemptId` starts a fresh attempt with the server-stored exercise and configuration of the participant's own attempt from the active version. Assigned exercises retain their assignment restrictions.

## Server grading and rewards

[TypingActivityPlugin](../../apps/backend/src/Activity/Infrastructure/Plugins/TypingActivityPlugin.php) recalculates metrics from the submitted text, saved exercise, and bounded duration. The chart and consistency value come from client telemetry. They do not prove authentic input, so the plugin returns `telemetryVerified: false`.

The first character is saved immediately and starts the server clock. Waiting before input does not count. Deleting text, inactivity and closing a tab leave the clock running. Commands `typingAction: pause` and `typingAction: resume` use the current revision without new answers. The server blocks drafts and submission while paused. Resuming extends the deadline by the pause duration. Grading and regrading use active time only.

On upgrade, unfinished drafts with text use `started_at` or, if missing, `created_at` as an estimate of the first character time. The original deadline is preserved. Empty drafts wait for the first character.

The server observes the start when the first non-empty draft contains one Unicode grapheme. A multi-character first edit, including an IME commit, stays intact. In this case or for a direct submission without a draft the result has `speedMeasured=false`. Later drafts and regrading cannot promote an unobserved start. Migration 013 preserves historical results without marking old attempts as measured.

Migration 014 compares the start of typing or submission time with the application time of migration 013. Earlier attempts have `typing_first_key_observed` set to `NULL` because first draft evidence was not collected. Regrading preserves the recorded speed, accuracy, pass status and reward, including Education imports without typed text and results graded after 013 by an earlier release without `speedMeasured`. Explicitly resetting a manual grade restores the automatic result. If typing started before the upgrade, the server continues the existing clock and deducts pauses. An empty attempt follows the current first input rules even if it was opened before the upgrade.

An unmeasured result retains accuracy and completion. Speed contributes no score and cannot meet a speed target, earn incentives or count towards records or average speed. Activity returns `null` for `wpm`, `rawWpm` and `cpm`. For a multi-character first draft the personal `estimatedWpm` uses server time since issue minus explicit pauses. Direct timed submissions use the full limit for the estimate. Direct untimed submissions keep client duration for reference and provide no estimate. The numeric `wpm` in the existing Education API carries the estimate or zero. The UI marks `speedMeasured=false` as unconfirmed.

On first grading the server counts every Unicode grapheme in the submitted text, including mistakes. The average pace over active time must be at most 35 characters per second. From 60 active seconds onward, it must also exceed 10 characters per minute. The comparison uses unrounded server time. Explicit pauses are excluded and idle time while the clock is running counts.

Outside those limits the server keeps the text and accuracy, returns `speedMeasured=false` and provides no speed estimate. Regrading preserves previously credited measurements. An average pace check cannot prove that the whole text was typed manually.

The `typing.incentive` module setting controls the reward for a passing attempt in an eligible mode with at least 20 correct characters. The default award is 1 and the maximum positive value is 100. These are non-transferable practice points, not money. The result stores `incentiveCurrency` once, even if the submission is retried. [Reward rule](../../apps/backend/src/Activity/Application/TypingIncentive.php)

The Records and statistics tab displays the personal best WPM, average speed, accuracy, consistency, number of published completed sessions and practice-point balance in the current organization. `GET /api/activity/analytics?pluginCode=platform-typing` computes all-time statistics from authorized results. The table and charts display the 30 latest results. Expired partial attempts appear in recent history under the existing Activity rules.

## Checking regrades between migrations 013 and 014

Migration 014 preserves the current score, including a zero from an earlier regrade. After 014, use the [Activity event query](../../apps/backend/resources/diagnostics/typing_regrades.sql) to check the entire installation. This requires authorization to read across organizations and access to `activity.module_migrations`, `activity.attempt_events`, `activity.attempts` and `activity.items`. Run these commands in a dedicated `psql` session started from the repository root for the Core database under review.

```sql
\set ON_ERROR_STOP on
BEGIN READ ONLY;
\i apps/backend/resources/diagnostics/typing_regrades.sql
COMMIT;
```

The query returns only counts of distinct attempts in each group. The first six counters cover historical typing attempts with `typing_first_key_observed IS NULL` and events from the application timestamp of 013 inclusive to that of 014 exclusive.

- `regraded` counts all such attempts with a `regrade` event.
- `positive_to_zero` counts positive scores that dropped to zero with `resetManual=false`. Of these, `still_zero` counts current scores of zero and `pass_lost` counts cases where the same regrade changed `passed` from `true` to `false`.
- `reset_to_zero` counts similar drops with an explicit manual grade reset. Review them separately.
- `submitted_without_speed` counts attempts started before 013 and first graded before 014 on submission or expiry. They have correct characters, but their speed is still not credited and the score is zero. They may have no `regrade` event.

A separate `imported_reset_still_zero` counter checks Education typing imports across all available history, even if 013 and 014 were applied together. The first manual review must record a positive original score, the reset must have produced zero and the current score must still be zero. A later manual decision or a restored positive score excludes the attempt until another reset. The counters can overlap. Do not add them together.

Missing or reversed timestamps produce no row. Equal timestamps mean an empty interval. Timestamps reflect transaction start times. Deleted events, incomplete grade metadata and transactions overlapping deployment can leave gaps. Zero counts cannot rule out losses.

The event records previous and new scores, percentages and pass status. It lacks a full copy of the original evaluation. Another regrade may compute speed again from a surviving timer or leave the score at zero. Do not use it for recovery. Check an authorized historical source before deciding how to handle affected grades.
