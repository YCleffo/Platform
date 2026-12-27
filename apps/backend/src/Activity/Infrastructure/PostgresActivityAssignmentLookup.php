<?php

declare(strict_types=1);

namespace App\Activity\Infrastructure;

use App\Activity\Application\ActivityAssignmentLookup;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresActivityAssignmentLookup implements ActivityAssignmentLookup
{
    private const ACTIVE = <<<'SQL'
        SELECT a.id::text, a.target_type AS "targetType", a.target_id::text AS "targetId", i.plugin_code AS "pluginCode"
        FROM activity.assignments a
        JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
        WHERE a.organization_id = CAST(:org AS uuid)
          AND a.status = 'ACTIVE' AND a.revoked_at IS NULL
          AND i.deleted_at IS NULL AND i.status <> 'ARCHIVED'
        SQL;

    public function __construct(private ConnectionInterface $db) {}

    public function activeForActivity(string $organization, string $activity): array
    {
        /** @var list<array{id:string,targetType:string,targetId:string,pluginCode:string}> $rows */
        $rows = $this->db->createCommand(
            self::ACTIVE . ' AND a.activity_id = CAST(:activity AS uuid)',
            [':org' => $organization, ':activity' => $activity],
        )->queryAll();
        return $rows;
    }

    public function activeByIds(string $organization, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<array{id:string,targetType:string,targetId:string,pluginCode:string}> $rows */
        $rows = $this->db->createCommand(
            self::ACTIVE . " AND a.id IN (
                SELECT CASE WHEN pg_input_is_valid(value, 'uuid') THEN value::uuid END
                FROM jsonb_array_elements_text(CAST(:ids AS jsonb))
            )",
            [':org' => $organization, ':ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        )->queryAll();
        return $rows;
    }

    public function attemptsByIds(string $organization, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<array{id:string,participant:string,recipient:?string,published:?string,pluginCode:string,assignmentId:?string,state:string}> $rows */
        $rows = $this->db->createCommand(
            'SELECT a.id::text, a.participant_person_id::text AS participant, a.assignment_id::text AS "assignmentId", a.state,
                    CASE WHEN a.assignment_id IS NULL THEN i.author_person_id ELSE s.assigned_by_person_id END::text AS recipient,
                    a.results_published_at::text AS published, i.plugin_code AS "pluginCode"
             FROM activity.attempts a
             JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id AND i.deleted_at IS NULL
             LEFT JOIN activity.assignments s ON s.id=a.assignment_id AND s.organization_id=a.organization_id
                AND s.activity_id=a.activity_id AND s.revoked_at IS NULL
             WHERE a.organization_id=CAST(:org AS uuid)
               AND a.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
            [':org' => $organization, ':ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        )->queryAll();
        return $rows;
    }

    public function forReview(string $organization, string $assignment): ?array
    {
        /** @var array{targetType:string,targetId:string,assignedBy:string}|false $row */
        $row = $this->db->createCommand(
            'SELECT target_type AS "targetType", target_id::text AS "targetId", assigned_by_person_id::text AS "assignedBy"
             FROM activity.assignments WHERE organization_id = CAST(:org AS uuid) AND id = CAST(:assignment AS uuid)',
            [':org' => $organization, ':assignment' => $assignment],
        )->queryOne();
        return is_array($row) ? $row : null;
    }
}
