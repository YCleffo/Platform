<?php

declare(strict_types=1);

namespace App\Realtime\Infrastructure;

use App\Activity\Application\ActivityDomainPolicyInterface;
use App\Activity\Application\ActivityPayload;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeChannelAuthorizerInterface;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class DefaultRealtimeChannelAuthorizer implements RealtimeChannelAuthorizerInterface
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private ActivityDomainPolicyInterface $activityPolicy,
        private bool $educationEnabled,
    ) {}

    public function canSubscribe(string $accountId, string $personId, string $organizationId, string $channel): bool
    {
        if (!$this->organizations->activeMember($personId, $organizationId)) {
            return false;
        }
        if (!$this->permissions->hasPermission($accountId, 'realtime.connect')) {
            return false;
        }

        $parts = explode(':', $channel, 2);
        if (count($parts) !== 2) {
            return false;
        }
        [$prefix, $targetId] = $parts;
        if (preg_match('/\A[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}\z/i', $targetId) !== 1) {
            return false;
        }
        $targetId = strtolower($targetId);

        return match ($prefix) {
            'org' => strcasecmp($targetId, $organizationId) === 0,
            'user' => strcasecmp($targetId, $personId) === 0,
            'room' => $this->permissions->hasPermission($accountId, 'chat.use')
                && $this->isRoomMember($organizationId, $personId, $targetId),
            'assessment' => $this->canAccessAssessment($accountId, $organizationId, $personId, $targetId),
            'activity' => $this->canAccessActivity($accountId, $organizationId, $personId, $targetId) ?? false,
            default => false,
        };
    }

    private function isRoomMember(string $organizationId, string $personId, string $roomId): bool
    {
        $exists = $this->db->createCommand(
            'SELECT 1 FROM chat.active_members m
             JOIN chat.rooms r ON r.id = m.room_id AND r.organization_id = m.organization_id
             WHERE m.room_id = CAST(:room AS uuid)
               AND m.organization_id = CAST(:org AS uuid)
               AND m.person_id = CAST(:person AS uuid)
               AND m.left_at IS NULL',
            [':room' => $roomId, ':org' => $organizationId, ':person' => $personId],
        )->queryScalar();
        return $exists !== false;
    }

    private function canAccessActivity(string $accountId, string $organizationId, string $personId, string $activityId): ?bool
    {
        $activity = $this->db->createCommand(
            'SELECT i.id::text, i.author_person_id::text AS "authorPersonId", i.status, i.visibility,
                    v.config::text AS "configJson"
             FROM activity.items i
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id
             WHERE i.id = CAST(:id AS uuid) AND i.organization_id = CAST(:org AS uuid)',
            [':id' => $activityId, ':org' => $organizationId],
        )->queryOne();

        if (!is_array($activity)) {
            return null;
        }
        $identity = new AuthenticatedIdentity($accountId, $personId, '', [], [], null, null);
        $activity['config'] = ActivityPayload::decodeObject((string) ($activity['configJson'] ?? '{}'));
        if (!$this->permissions->hasPermission($accountId, 'activity.use')
            || !$this->activityPolicy->canAccessActivity($identity, $organizationId, $activity)) {
            return false;
        }
        if (strcasecmp((string) $activity['authorPersonId'], $personId) === 0) {
            return true;
        }
        if (
            $this->permissions->hasPermission($accountId, 'activity.review')
            || $this->permissions->hasPermission($accountId, 'activity.create')
        ) {
            return true;
        }

        $isParticipant = $this->db->createCommand(
            'SELECT 1 FROM activity.attempts
             WHERE activity_id = CAST(:id AS uuid)
               AND organization_id = CAST(:org AS uuid)
               AND participant_person_id = CAST(:person AS uuid)
             LIMIT 1',
            [':id' => $activityId, ':org' => $organizationId, ':person' => $personId],
        )->queryScalar();
        if ($isParticipant !== false) {
            return true;
        }

        $assignments = $this->db->createCommand(
            "SELECT a.id::text, a.target_type AS \"targetType\", a.target_id::text AS \"targetId\"
             FROM activity.assignments a
             WHERE a.activity_id = CAST(:id AS uuid)
               AND a.organization_id = CAST(:org AS uuid)
               AND a.status = 'ACTIVE'
               AND a.revoked_at IS NULL",
            [':id' => $activityId, ':org' => $organizationId],
        )->queryAll();
        foreach ($assignments as $assignment) {
            if ($this->activityPolicy->isAssignmentRecipient($identity, $organizationId, ActivityPayload::assoc($assignment))) {
                return true;
            }
        }
        return false;
    }

    private function canAccessAssessment(string $accountId, string $organizationId, string $personId, string $assessmentId): bool
    {
        $canonical = $this->canAccessActivity($accountId, $organizationId, $personId, $assessmentId);
        if ($canonical !== null) {
            return $canonical;
        }
        if (!$this->educationEnabled) {
            return false;
        }

        $author = $this->db->createCommand(
            'SELECT author_person_id::text FROM education.assessments
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)',
            [':id' => $assessmentId, ':org' => $organizationId],
        )->queryScalar();

        if (!is_string($author)) {
            return false;
        }
        if (strcasecmp($author, $personId) === 0) {
            return true;
        }
        if (
            $this->permissions->hasPermission($accountId, 'activity.review')
            || $this->permissions->hasPermission($accountId, 'activity.create')
            || $this->permissions->hasPermission($accountId, 'education.activities.manage')
        ) {
            return true;
        }

        $isParticipant = $this->db->createCommand(
            'SELECT 1 FROM education.assessment_attempts aa
             JOIN education.assessment_versions av ON av.id = aa.version_id
             JOIN education.students s ON s.id = aa.student_id AND s.organization_id = aa.organization_id
             WHERE av.assessment_id = CAST(:id AS uuid)
               AND aa.organization_id = CAST(:org AS uuid)
               AND s.person_id = CAST(:person AS uuid)
             LIMIT 1',
            [':id' => $assessmentId, ':org' => $organizationId, ':person' => $personId],
        )->queryScalar();

        return $isParticipant !== false;
    }
}
