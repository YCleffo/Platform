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

Clients submitting a final answer without a draft do not provide a first-character timestamp to the server. Direct submissions keep the existing time bound from exercise issuance for timed attempts and the client duration for untimed attempts.

The `typing.incentive` module setting controls the reward for a passing attempt in an eligible mode with at least 20 correct characters. The default award is 1 and the maximum positive value is 100. These are non-transferable practice points, not money. The result stores `incentiveCurrency` once, even if the submission is retried. [Reward rule](../../apps/backend/src/Activity/Application/TypingIncentive.php)

The Records and statistics tab displays the personal best WPM, average speed, accuracy, consistency, number of published completed sessions and practice-point balance in the current organization. `GET /api/activity/analytics?pluginCode=platform-typing` computes all-time statistics from authorized results. The table and charts display the 30 latest results. Expired partial attempts appear in recent history under the existing Activity rules.
