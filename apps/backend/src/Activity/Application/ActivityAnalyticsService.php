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

        if (!$this->access->policy()->canViewParticipantAnalytics($identity, $orgId, $targetPerson)) {
            throw new HttpError(403, 'access_denied');
        }

        $rawPlugin = is_string($query['pluginCode'] ?? null) && $query['pluginCode'] !== '' ? $query['pluginCode'] : null;
        $where = 'organization_id = CAST(:org AS uuid) AND participant_person_id = CAST(:person AS uuid)';
        $params = [':org' => $orgId, ':person' => $targetPerson];
        $whereJoin = 'a.organization_id = CAST(:org AS uuid) AND a.participant_person_id = CAST(:person AS uuid)';
        if ($rawPlugin !== null) {
            $where .= ' AND activity_id IN (SELECT id FROM activity.items WHERE organization_id = CAST(:org AS uuid) AND plugin_code = :pcode)';
            $whereJoin .= ' AND i.plugin_code = :pcode';
            $params[':pcode'] = $rawPlugin;
        }
        $typing = $rawPlugin === 'platform-typing';
        $completed = "COALESCE(CASE WHEN a.state = 'EXPIRED' THEN a.expires_at END, a.submitted_at, a.evaluated_at, a.created_at)";
        $completedState = "state IN ('EVALUATED', 'COMPLETED')";
        if ($typing) {
            $completedState = "($completedState OR
                (state = 'EXPIRED' AND (evaluation #>> '{metrics,totalTypedChars}') ~ '^[1-9][0-9]*$'))";
        }
        $recentScope = $typing
            ? $whereJoin . " AND a.results_published_at IS NOT NULL AND $completedState"
            : $whereJoin;
        $recentOrder = $typing ? "$completed DESC, a.id DESC" : 'a.created_at DESC, a.id DESC';
        $reward = $typing
            ? ", SUM(CASE WHEN (a.evaluation #>> '{metrics,incentiveCurrency}') ~ '^([1-9][0-9]?|100)$'
                        THEN CAST(a.evaluation #>> '{metrics,incentiveCurrency}' AS integer) ELSE 0 END)
                    OVER (ORDER BY $completed, a.id ROWS UNBOUNDED PRECEDING) AS \"currencyTotal\""
            : '';

        $summary = $this->db->createCommand(
            "SELECT
                count(*)::int AS \"totalAttempts\",
                count(*) FILTER (WHERE $completedState)::int AS \"completedAttempts\",
                count(*) FILTER (WHERE passed = true AND results_published_at IS NOT NULL)::int AS \"passedAttempts\",
                ROUND(AVG(percentage) FILTER (WHERE $completedState AND results_published_at IS NOT NULL), 2) AS \"averagePercentage\",
                MAX(percentage) FILTER (WHERE $completedState AND results_published_at IS NOT NULL) AS \"bestPercentage\"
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
             JOIN activity.items i ON i.id = a.activity_id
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
        return ['summary' => $summary, 'recentAttempts' => $recent];
    }
}
