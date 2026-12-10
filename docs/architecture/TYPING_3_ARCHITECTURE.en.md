# Typing trainer

[Русский](TYPING_3_ARCHITECTURE.md) · English

The typing trainer uses the `platform-typing` plugin in the [Activity Engine](ACTIVITY_ENGINE_V3.en.md). Open practice and assigned exercises create separate attempts, so multiple exercises on the same day have separate results. Activity enforces any assignment-specific limits.

## Input and chart

- [typingEngine.ts](../../apps/frontend/src/modules/activity/typing/typingEngine.ts) splits text into graphemes with `Intl.Segmenter`, compares input against the exercise, and prepares chart data.
- WPM is correct characters divided by five and then by elapsed minutes. Raw WPM uses all typed characters. Accuracy is the share of correct characters. Consistency is calculated from variation in WPM samples.
- Speed and error samples are stored in `wpmSamples`. After completion, the UI reads the saved attempt result. `Tab` and `Shift+Tab` move focus without restarting the exercise.

## Server grading and rewards

[TypingActivityPlugin](../../apps/backend/src/Activity/Infrastructure/Plugins/TypingActivityPlugin.php) recalculates metrics from the submitted text, saved exercise, and bounded duration. The chart and consistency value come from client telemetry. They do not prove authentic input, so the plugin returns `telemetryVerified: false`.

The `typing.incentive` module setting controls the reward for a passing attempt in an eligible mode with at least 20 correct characters. The default award is 1 and the maximum positive value is 100. These are non-transferable practice points, not money. The result stores `incentiveCurrency` once, even if the submission is retried. [Reward rule](../../apps/backend/src/Activity/Application/TypingIncentive.php)
