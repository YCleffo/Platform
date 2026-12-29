<?php

declare(strict_types=1);

namespace App\Activity\Api;

use App\Core\Internationalization\Application\LocaleContext;
use App\Core\Internationalization\Application\TranslationService;

/** Render only the evaluation already disclosed to this caller. */
final readonly class ActivityFeedback
{
    public function __construct(private TranslationService $translations) {}

    /** @param array<array-key, mixed> $evaluation */
    public function message(string $code, array $evaluation, ?string $reviewNotes, LocaleContext $locale): string
    {
        if (($evaluation['resultsPublished'] ?? null) === false) {
            return $this->translations->translate('activity.feedback.pending', $locale);
        }
        $original = (string) $evaluation['feedback'];
        if ($original === '' || $original === $reviewNotes) {
            return $original;
        }
        if (($evaluation['requiresManualReview'] ?? false) === true) {
            return $this->translations->translate('activity.feedback.manual', $locale);
        }

        if ($code === 'platform-typing' && $reviewNotes === null) {
            $metrics = $evaluation['metrics'] ?? null;
            if (!is_array($metrics) || !is_numeric($metrics['accuracy'] ?? null)) {
                return $original;
            }
            $params = ['accuracy' => (float) $metrics['accuracy']];
            if (($metrics['speedMeasured'] ?? null) === false) {
                return $this->translations->translate('activity.feedback.typing.unmeasured', $locale, $params);
            }
            if (!is_numeric($metrics['wpm'] ?? null) || !is_numeric($metrics['cpm'] ?? null)) {
                return $original;
            }
            return $this->translations->translate(
                ($evaluation['passed'] ?? false) === true ? 'activity.feedback.typing.passed' : 'activity.feedback.typing.completed',
                $locale,
                $params + ['wpm' => (float) $metrics['wpm'], 'cpm' => (float) $metrics['cpm']],
            );
        }

        if (!is_numeric($evaluation['rawScore'] ?? null) || !is_numeric($evaluation['maxScore'] ?? null)
            || !is_numeric($evaluation['percentage'] ?? null)) {
            return $original;
        }
        if ($reviewNotes === null && !in_array($code, [
            'platform-assessment', 'platform-math-sprint', 'platform-memory', 'platform-logic', 'platform-quiz',
        ], true)) {
            return $original;
        }
        return $this->translations->translate(
            $reviewNotes !== null ? 'activity.feedback.reviewed' : 'activity.feedback.' . $code,
            $locale,
            [
                'score' => (float) $evaluation['rawScore'],
                'max' => (float) $evaluation['maxScore'],
                'percent' => (float) $evaluation['percentage'],
            ],
        );
    }
}
