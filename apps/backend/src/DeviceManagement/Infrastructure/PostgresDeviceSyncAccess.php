<?php

declare(strict_types=1);

namespace App\DeviceManagement\Infrastructure;

use App\DeviceManagement\Application\DeviceSyncAccess;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresDeviceSyncAccess implements DeviceSyncAccess
{
    public function __construct(private ConnectionInterface $db) {}

    public function hasUnclosedSession(array $students): bool
    {
        if ($students === []) {
            return false;
        }
        $found = $this->db->createCommand(<<<'SQL'
            SELECT 1 FROM device_management.device_sessions s
            JOIN jsonb_to_recordset(CAST(:students AS jsonb)) AS target("organizationId" uuid, "studentId" uuid)
                ON target."organizationId"=s.organization_id AND target."studentId"=s.student_id
            WHERE s.status<>'CLOSED' LIMIT 1
            SQL, [':students' => json_encode($students, JSON_THROW_ON_ERROR)])->queryScalar();
        return $found !== false && $found !== null;
    }

    public function lockSession(string $deviceId, string $organizationId, string $studentId): ?array
    {
        if ($this->db->getTransaction() === null) {
            return null;
        }
        // Keep the same lock order as transitionSession even if the SQL planner reorders joins.
        $device = $this->db->createCommand(
            "SELECT id FROM device_management.devices WHERE id=CAST(:device AS uuid)
                AND organization_id=CAST(:org AS uuid) AND enrollment_state='confirmed' FOR SHARE",
            [':device' => $deviceId, ':org' => $organizationId],
        )->queryScalar();
        if (!is_string($device)) {
            return null;
        }
        $session = $this->db->createCommand(
            "SELECT s.id::text, s.started_at::text, s.desired_status, s.status, s.evidence,
                (SELECT MIN(e.created_at)::text FROM device_management.device_events e
                    WHERE e.device_id=s.device_id AND e.kind='session_state'
                    AND e.payload->>'sessionId'=s.id::text AND e.payload->>'status'='SYNCING_OUT') AS sync_out_started_at,
                (SELECT c.id::text FROM device_management.device_commands c WHERE c.device_id=s.device_id
                    AND c.kind='end_session' AND c.payload->>'sessionId'=s.id::text
                    AND c.authorized_by_account_id IS NOT NULL LIMIT 1) AS end_command
            FROM device_management.device_sessions s
            WHERE s.device_id=CAST(:device AS uuid) AND s.organization_id=CAST(:org AS uuid)
                AND s.student_id=CAST(:student AS uuid) AND s.status<>'CLOSED'
            ORDER BY s.created_at DESC LIMIT 1 FOR SHARE OF s",
            [':device' => $deviceId, ':org' => $organizationId, ':student' => $studentId],
        )->queryOne();
        if (!is_array($session)) {
            return null;
        }
        $evidence = is_string($session['evidence']) ? json_decode($session['evidence'], true) : $session['evidence'];
        return [
            'sessionId' => (string) $session['id'],
            'startedAt' => (string) $session['started_at'],
            'syncOutStartedAt' => is_string($session['sync_out_started_at']) ? $session['sync_out_started_at'] : null,
            'rebaseAllowed' => $session['end_command'] !== null && $session['desired_status'] === 'ENDING'
                && is_array($evidence) && ($evidence['sessionEnded'] ?? false) === true
                && in_array($session['status'], ['ENDING', 'SYNCING_OUT', 'SYNC_PENDING', 'RECOVERY_REQUIRED'], true),
        ];
    }
}
