<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class ActivityAssignmentRevocation
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityAttemptRows $rows,
        private NotificationsService $notifications,
        private RealtimeService $realtime,
    ) {}

    /**
     * @param list<string> $ids
     * @return array<string,true>
     */
    public function allowedIds(AuthenticatedIdentity $identity, string $org, array $ids): array
    {
        if ($ids === [] || !$this->access->availability->activityEnabled()) {
            return [];
        }
        $this->access->assertAccess($identity, $org, 'activity.use');
        /** @var list<array{id:string,assignedByPersonId:string,targetType:string,targetId:string,pluginCode:string}> $rows */
        $rows = $this->db->createCommand(
            <<<'SQL'
            SELECT a.id::text, a.assigned_by_person_id::text AS "assignedByPersonId", a.target_type AS "targetType",
                   a.target_id::text AS "targetId", i.plugin_code AS "pluginCode"
            FROM activity.assignments a JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
            WHERE a.organization_id=CAST(:org AS uuid) AND a.status='ACTIVE' AND a.revoked_at IS NULL AND i.deleted_at IS NULL
              AND a.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)
            SQL,
            [':org' => $org, ':ids' => json_encode($ids, JSON_THROW_ON_ERROR)],
        )->queryAll();
        $enabled = $this->access->availability->enabledCodes($org);
        $allowed = $this->access->revocableAssignments($identity, $org, $rows);
        $result = [];
        foreach ($rows as $slot => $row) {
            if (isset($allowed[$slot]) && in_array($row['pluginCode'], $enabled, true)) {
                $result[$row['id']] = true;
            }
        }

        return $result;
    }

    /** @return array{id:string,status:string,revokedAt:string} */
    public function revoke(AuthenticatedIdentity $identity, string $organizationId, string $assignmentId): array
    {
        $org = Uuid::assertAny($organizationId, 'organizationId');
        $id = Uuid::assertAny($assignmentId, 'assignmentId');
        $result = $this->db->transaction(function () use ($identity, $org, $id): array {
            $actor = $this->access->assertAccess($identity, $org, 'activity.use');
            $params = [':org' => $org, ':id' => $id];
            // Match startAttempt: item, plugin availability, then the assignment. A queued
            // exclusive module change can block new shared plugin locks.
            $plugin = $this->db->createCommand(
                'SELECT i.plugin_code
                 FROM activity.assignments a JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
                 WHERE a.id=CAST(:id AS uuid) AND a.organization_id=CAST(:org AS uuid)
                 FOR SHARE OF i',
                $params,
            )->queryScalar();
            if (!is_string($plugin)) {
                throw new HttpError(404, 'assignment_not_found');
            }
            $this->access->availability->lockEnabled($org, $plugin);
            $assignment = $this->db->createCommand(
                'SELECT a.target_type AS "targetType", a.target_id::text AS "targetId",
                        a.assigned_by_person_id::text AS "assignedByPersonId", a.status,
                        a.revoked_at::text AS "revokedAt", i.plugin_code AS "pluginCode"
                 FROM activity.assignments a JOIN activity.items i ON i.id=a.activity_id AND i.organization_id=a.organization_id
                 WHERE a.id=CAST(:id AS uuid) AND a.organization_id=CAST(:org AS uuid)
                 FOR UPDATE OF a',
                $params,
            )->queryOne();
            if (!is_array($assignment) || $assignment['pluginCode'] !== $plugin) {
                throw new HttpError(404, 'assignment_not_found');
            }
            $policy = $this->access->policy();
            if (!isset($policy->revocableAssignments($identity, $org, [ActivityPayload::assoc($assignment)])[0])) {
                throw new HttpError(403, 'assignment_forbidden');
            }
            if ($assignment['status'] === 'CANCELLED' && is_string($assignment['revokedAt'])) {
                return ['id' => $id, 'status' => 'CANCELLED', 'revokedAt' => $assignment['revokedAt']];
            }
            if ($assignment['status'] !== 'ACTIVE' || $assignment['revokedAt'] !== null) {
                throw new HttpError(409, 'assignment_unavailable');
            }
            if ($policy->homeworkAssignments($org, [$id]) !== []) {
                throw new HttpError(409, 'assignment_managed_by_homework');
            }
            $recipients = $policy->resolveAssignmentRecipients($org, (string) $assignment['targetType'], (string) $assignment['targetId'], $actor);
            $revokedAt = (string) $this->db->createCommand(
                "UPDATE activity.assignments SET status='CANCELLED', revoked_at=clock_timestamp()
                 WHERE id=CAST(:id AS uuid) AND organization_id=CAST(:org AS uuid) RETURNING revoked_at::text",
                $params,
            )->queryScalar();
            // The lock serializes a concurrent grading or expiry. Completed attempts are immutable here.
            $attempts = $this->db->createCommand(
                "SELECT id::text, state, participant_person_id::text AS participant FROM activity.attempts
                 WHERE assignment_id=CAST(:id AS uuid) AND organization_id=CAST(:org AS uuid)
                   AND state IN ('CREATED','IN_PROGRESS') ORDER BY id FOR UPDATE",
                $params,
            )->queryAll();
            foreach ($attempts as $attempt) {
                $attemptId = (string) $attempt['id'];
                $participant = (string) $attempt['participant'];
                $this->db->createCommand(
                    "UPDATE activity.attempts SET state='CANCELLED', revision=revision+1, updated_at=clock_timestamp()
                     WHERE id=CAST(:attempt AS uuid)",
                    [':attempt' => $attemptId],
                )->execute();
                $this->rows->recordTransition($attemptId, (string) $attempt['state'], 'CANCELLED', $actor, 'assignment_revoked');
                $this->realtime->publish(
                    organizationId: $org,
                    channel: 'user:' . $participant,
                    eventType: 'activity.attempt.cancelled',
                    payload: ['attemptId' => $attemptId],
                    actorAccountId: $identity->accountId,
                    actorPersonId: $actor,
                    targetPersonIds: [$participant],
                    aggregateType: 'activity_attempt',
                    aggregateId: $attemptId,
                );
            }
            foreach (array_chunk($recipients, 250) as $batch) {
                $this->notifications->notifyBatch(
                    organizationId: $org,
                    personIds: $batch,
                    request: new NotificationRequest(
                        category: $assignment['pluginCode'] === 'platform-assessment' ? 'assessment' : 'activity',
                        kind: 'activity_assignment_revoked',
                        title: 'Activity assignment revoked',
                        eventKey: 'activity:assignment:revoked:' . $id,
                    ),
                );
            }
            return ['id' => $id, 'status' => 'CANCELLED', 'revokedAt' => $revokedAt];
        });
        $this->realtime->relayCommittedPending(50);

        return $result;
    }
}
