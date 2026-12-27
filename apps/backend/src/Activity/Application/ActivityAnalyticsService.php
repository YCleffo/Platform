<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Real-time analytics responsibilities of the Universal Activity Engine.
 */
final readonly class ActivityAnalyticsService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
    ) {}

    /** @return array<string, mixed> */
    public function analytics(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        $rawPersonId = $query['personId'] ?? null;
        $targetPerson = is_string($rawPersonId) && $rawPersonId !== ''
            ? RealtimeService::assertUuid($rawPersonId, 'personId') : $personId;

        $excluded = $this->access->policy()->analyticsExclusions($identity, $orgId, $targetPerson);
        if ($excluded === null || ($targetPerson !== $personId && !$this->access->participantActive($orgId, $targetPerson))) {
            throw new HttpError(403, 'access_denied');
        }

        $rawPlugin = is_string($query['pluginCode'] ?? null) && $query['pluginCode'] !== '' ? $query['pluginCode'] : null;
        $where = 'organization_id = CAST(:org AS uuid) AND participant_person_id = CAST(:person AS uuid)';
        $params = [':org' => $orgId, ':person' => $targetPerson];
        $whereJoin = 'a.organization_id = CAST(:org AS uuid) AND a.participant_person_id = CAST(:person AS uuid)';
        if ($excluded !== []) {
            $where .= ' AND id <> ALL(CAST(:blocked AS uuid[]))';
            $whereJoin .= ' AND a.id <> ALL(CAST(:blocked AS uuid[]))';
            $params[':blocked'] = '{' . implode(',', $excluded) . '}';
        }
        $allowed = $this->access->availability->enabledCodes($orgId);
        if ($rawPlugin !== null) {
            if (!in_array($rawPlugin, $allowed, true)) {
                throw new HttpError(404, 'module_unavailable');
            }
            $where .= ' AND activity_id IN (SELECT id FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND plugin_code = :pcode)';
            $whereJoin .= ' AND i.plugin_code = :pcode';
            $params[':pcode'] = $rawPlugin;
        } else {
            $where .= ' AND activity_id IN (SELECT id FROM activity.items WHERE organization_id = CAST(:org AS uuid)
                       AND plugin_code IN (SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb))))';
            $whereJoin .= ' AND i.plugin_code IN (SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb)))';
            $params[':plugins'] = json_encode($allowed, JSON_THROW_ON_ERROR);
        }
        $typing = $rawPlugin === 'platform-typing';
        $cps = $rawPlugin === 'platform-cps';
        $completed = "COALESCE(CASE WHEN a.state = 'EXPIRED' THEN a.expires_at END, a.submitted_at, a.evaluated_at, a.created_at)";
        $completedState = "state IN ('EVALUATED', 'COMPLETED')";
        if ($typing) {
            $completedState = "($completedState OR
                (state = 'EXPIRED' AND (evaluation #>> '{metrics,totalTypedChars}') ~ '^[1-9][0-9]*$'))";
        }
        $recentScope = $typing || $cps
            ? $whereJoin . " AND a.results_published_at IS NOT NULL AND $completedState"
            : $whereJoin;
        $recentOrder = $typing || $cps ? "$completed DESC, a.id DESC" : 'a.created_at DESC, a.id DESC';
        $reward = $typing
            ? ", SUM(CASE WHEN (a.evaluation #>> '{metrics,incentiveCurrency}') ~ '^([1-9][0-9]?|100)$'
                        THEN CAST(a.evaluation #>> '{metrics,incentiveCurrency}' AS integer) ELSE 0 END)
                    OVER (ORDER BY $completed, a.id ROWS UNBOUNDED PRECEDING) AS \"currencyTotal\""
            : '';
        // Match the all-time personal record shown in the Education student portal.
        // Expired partial attempts remain in the recent activity history.
        $published = "state IN ('EVALUATED', 'COMPLETED') AND results_published_at IS NOT NULL";
        $wpm = "CASE WHEN evaluation #>> '{metrics,speedMeasured}' IS DISTINCT FROM 'false' THEN COALESCE(NULLIF(evaluation #>> '{metrics,wpm}', '')::numeric, raw_score, 0) END";
        $accuracy = "COALESCE(NULLIF(evaluation #>> '{metrics,accuracy}', '')::numeric, percentage, 0)";
        $typingSummary = $typing ? ",
                count(*) FILTER (WHERE $published)::int AS \"typingResultCount\",
                MAX($wpm) FILTER (WHERE $published)::float AS \"typingBestWpm\",
                MAX($accuracy) FILTER (WHERE $published)::float AS \"typingBestAccuracy\",
                ROUND(AVG($wpm) FILTER (WHERE $published), 1)::float AS \"typingAverageWpm\",
                MAX(NULLIF(evaluation #>> '{metrics,consistency}', '')::numeric) FILTER (WHERE $published)::float AS \"typingBestConsistency\""
            : '';

        $summary = $this->db->createCommand(
            "SELECT
                count(*)::int AS \"totalAttempts\",
                count(*) FILTER (WHERE $completedState)::int AS \"completedAttempts\",
                count(*) FILTER (WHERE passed = true AND results_published_at IS NOT NULL)::int AS \"passedAttempts\",
                ROUND(AVG(percentage) FILTER (WHERE $completedState AND results_published_at IS NOT NULL), 2) AS \"averagePercentage\",
                MAX(percentage) FILTER (WHERE $completedState AND results_published_at IS NOT NULL) AS \"bestPercentage\" $typingSummary
             FROM activity.attempts
             WHERE {$where}",
            $params,
        )->queryOne();

        $recent = $this->db->createCommand(
            "SELECT
                a.id::text, a.activity_id::text AS \"activityId\", i.plugin_code AS \"pluginCode\",
                i.title, a.state,
                CASE WHEN a.results_published_at IS NOT NULL THEN a.raw_score END AS \"rawScore\",
                CASE WHEN a.results_published_at IS NOT NULL THEN a.max_score END AS \"maxScore\",
                CASE WHEN a.results_published_at IS NOT NULL THEN a.percentage END AS percentage,
                CASE WHEN a.results_published_at IS NOT NULL THEN a.passed END AS passed,
                CASE WHEN a.results_published_at IS NOT NULL THEN a.evaluation::text END AS \"evJson\",
                $completed::text AS \"completedAt\" $reward
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             WHERE {$recentScope}
             ORDER BY $recentOrder LIMIT 30",
            $params,
        )->queryAll();

        foreach ($recent as &$r) {
            $ev = ActivityPayload::decodeObject((string) ($r['evJson'] ?? '{}'));
            $metrics = is_array($ev['metrics'] ?? null) ? ActivityPayload::assoc($ev['metrics']) : [];
            unset($metrics['answerKey'], $metrics['answer_key'], $metrics['explanation']);
            $r['metrics'] = $metrics;
            if ($typing) {
                $r['currencyTotal'] = (int) $r['currencyTotal'];
            }
            unset($r['evJson']);
        }
        unset($r);

        $summary = $summary ?: [];
        if ($typing) {
            $summary['currencyBalance'] = $recent[0]['currencyTotal'] ?? 0;
        }
        if ($cps) {
            // Within one goal the exact ranking uses click count or elapsed milliseconds,
            // avoiding ties introduced by rounding the displayed CPS to two decimals.
            $records = $this->db->createCommand(
                "SELECT DISTINCT ON (mode, target) metrics::text AS metrics
                 FROM (
                    SELECT evaluation->'metrics' AS metrics, evaluation #>> '{metrics,mode}' AS mode,
                           (evaluation #>> '{metrics,target}')::int AS target, id
                    FROM activity.attempts
                    WHERE {$where} AND {$published}
                 ) results
                 ORDER BY mode, target, CASE WHEN mode = 'time' THEN -(metrics->>'clicks')::int
                                           ELSE (metrics->>'elapsedMs')::int END, id",
                $params,
            )->queryAll();
            $summary['cpsRecords'] = array_map(
                static fn(array $row): array => ActivityPayload::decodeObject((string) $row['metrics']),
                $records,
            );
        }
        return ['summary' => $summary, 'recentAttempts' => $recent];
    }
}
