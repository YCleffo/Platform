<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityPayload;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Safe projection. Callers authorize the student/assignment before reading it. */
final readonly class ActivityResultView
{
    public function __construct(private ConnectionInterface $db) {}

    /** @return array<string, mixed>|null */
    public function forAttempt(string $organizationId, string $attemptId, bool $publishedOnly = false): ?array
    {
        $engine = $this->db->createCommand(
            'SELECT a.id::text AS "attemptId", i.plugin_code AS "pluginCode",
                    a.raw_score AS "rawScore", a.max_score AS "maxScore",
                    a.percentage, a.passed, a.state, a.evaluation::text AS "evJson",
                    a.results_published_at::text AS "resultsPublishedAt"
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id
             WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
               AND a.state IN (\'EVALUATED\', \'COMPLETED\', \'EXPIRED\')',
            [':id' => $attemptId, ':org' => $organizationId],
        )->queryOne();
        if (is_array($engine)) {
            if ($publishedOnly && $engine['resultsPublishedAt'] === null) {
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
            }
            if (!isset($out['durationSeconds']) && isset($metrics['elapsedSeconds'])) {
                $out['durationSeconds'] = (int) round((float) $metrics['elapsedSeconds']);
            }
            if ($engine['pluginCode'] === 'platform-logic' && is_array($eval['breakdown'] ?? null)) {
                $out['rounds'] = $eval['breakdown'];
            }

            return $out;
        }

        // Read-only fallback for unmigrated historical non-assessment activity rows
        $row = $this->db->createCommand(
            'SELECT r.metrics FROM education.activity_results r JOIN education.activity_attempts a ON a.id=r.attempt_id
            WHERE a.id=CAST(:id AS uuid) AND a.organization_id=CAST(:org AS uuid) AND r.organization_id=a.organization_id
            AND a.status=\'finished\' AND a.revoked_at IS NULL
            AND NOT EXISTS (SELECT 1 FROM activity.attempts canonical WHERE canonical.id=a.id AND canonical.organization_id=a.organization_id)',
            [':id' => $attemptId, ':org' => $organizationId],
        )->queryOne();
        if (is_array($row)) {
            return ['attemptId' => $attemptId, ...ActivityPayload::assoc(Input::json($row['metrics']))];
        }

        $old = $this->db->createCommand(
            'SELECT t.attempt_id::text AS "attemptId",t.duration_seconds AS "durationSeconds",t.language,t.keystrokes,
            t.correct_chars AS "correctChars",t.errors,t.wpm::float,t.accuracy::float FROM education.typing_results t
            JOIN education.activity_attempts a ON a.id=t.attempt_id WHERE a.id=CAST(:id AS uuid) AND a.organization_id=CAST(:org AS uuid)
            AND t.organization_id=a.organization_id AND a.status=\'finished\' AND a.revoked_at IS NULL AND a.contract_version=1
            AND NOT EXISTS (SELECT 1 FROM activity.attempts canonical WHERE canonical.id=a.id AND canonical.organization_id=a.organization_id)',
            [':id' => $attemptId, ':org' => $organizationId],
        )->queryOne();

        return is_array($old) ? [...$old, 'typedCharacters' => (int) $old['keystrokes'], 'passed' => (int) $old['keystrokes'] > 0] : null;
    }
}
