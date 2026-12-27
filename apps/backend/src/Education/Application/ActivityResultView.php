<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityPayload;
use App\Activity\Application\ActivityPluginAvailability;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Safe projection. Callers authorize the student/assignment before reading it. */
final readonly class ActivityResultView
{
    public function __construct(private ConnectionInterface $db, private ActivityPluginAvailability $activityPlugins) {}

    /** @return array<string, mixed>|null */
    public function forAttempt(string $organizationId, string $attemptId, bool $publishedOnly = false): ?array
    {
        $engine = $this->db->createCommand(
            'SELECT a.id::text AS "attemptId", i.plugin_code AS "pluginCode",
                    a.raw_score AS "rawScore", a.max_score AS "maxScore",
                    a.percentage, a.passed, a.state, a.evaluation::text AS "evJson",
                    a.results_published_at::text AS "resultsPublishedAt"
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
               AND a.state IN (\'EVALUATED\', \'COMPLETED\', \'EXPIRED\')',
            [':id' => $attemptId, ':org' => $organizationId],
        )->queryOne();
        if (!is_array($engine) || ($publishedOnly && $engine['resultsPublishedAt'] === null)
            || !$this->activityPlugins->isEnabled($organizationId, (string) $engine['pluginCode'])) {
            return null;
        }
        $eval = Input::json($engine['evJson'] ?? []);
        $metrics = ActivityPayload::assoc($eval['metrics'] ?? null);
        $score = (float) ($engine['rawScore'] ?? ($metrics['score'] ?? 0));
        $maxScore = (float) ($engine['maxScore'] ?? ($metrics['maxScore'] ?? 0));
        $typedChars = $metrics['typedCharacters'] ?? $metrics['totalTypedChars'] ?? $metrics['keystrokes'] ?? null;

        $out = [
            'attemptId' => $attemptId,
            ...$metrics,
            'type' => $engine['pluginCode'] === 'platform-assessment' ? 'assessment' : (string) $engine['pluginCode'],
            'score' => $score,
            'maxScore' => $maxScore,
            'accuracy' => (float) ($engine['percentage'] ?? ($metrics['accuracy'] ?? 0.0)),
            'percentage' => (float) ($engine['percentage'] ?? ($metrics['percentage'] ?? 0.0)),
            'errors' => (int) ($metrics['errorCount'] ?? $metrics['errors'] ?? max(0, (int) round($maxScore - $score))),
            'passed' => (bool) ($engine['passed'] ?? false),
            'resultsPublished' => $engine['resultsPublishedAt'] !== null,
        ];
        if ($typedChars !== null) {
            $out['typedCharacters'] = (int) $typedChars;
            $out['keystrokes'] = (int) $typedChars;
        }
        if (isset($metrics['wpm'])) {
            $out['wpm'] = (float) $metrics['wpm'];
        } elseif (($metrics['speedMeasured'] ?? null) === false) {
            $out['wpm'] = (float) ($metrics['estimatedWpm'] ?? 0);
        }
        if (!isset($out['durationSeconds']) && isset($metrics['elapsedSeconds'])) {
            $out['durationSeconds'] = (int) round((float) $metrics['elapsedSeconds']);
        }
        if ($engine['pluginCode'] === 'platform-logic' && is_array($eval['breakdown'] ?? null)) {
            $out['rounds'] = $eval['breakdown'];
        }

        return $out;
    }
}
