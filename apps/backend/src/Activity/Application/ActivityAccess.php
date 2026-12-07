<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\DefaultActivityDomainPolicy;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Shared authorization and activity-loading helpers for the Universal Activity Engine services.
 */
final readonly class ActivityAccess
{
    public function __construct(
        private ConnectionInterface $db,
        private OrganizationRepository $organizations,
        private PermissionService $permissions,
        private ?ActivityDomainPolicyInterface $domainPolicy = null,
    ) {}

    public function assertAccess(AuthenticatedIdentity $identity, string $organizationId, string $permission): string
    {
        $personId = $identity->personId;
        if ($personId === null || $personId === '') {
            throw new HttpError(403, 'access_denied');
        }
        $orgId = RealtimeService::assertUuid($organizationId, 'organizationId');
        if (!$this->organizations->activeMember($personId, $orgId)) {
            throw new HttpError(403, 'organization_access_denied');
        }
        if (!$this->permissions->hasPermission($identity->accountId, $permission)) {
            throw new HttpError(403, 'access_denied');
        }
        return $personId;
    }

    public function policy(): ActivityDomainPolicyInterface
    {
        return $this->domainPolicy ?? new DefaultActivityDomainPolicy($this->db, $this->permissions);
    }

    public function isOrgAdmin(string $accountId): bool
    {
        if ($this->permissions->hasPermission($accountId, 'organizations.manage')) {
            return true;
        }
        foreach ($this->permissions->getRoles($accountId) as $role) {
            if (in_array($role->code, ['core.admin', 'core.superadmin'], true)) {
                return true;
            }
        }
        return false;
    }

    /** @return array<string, mixed>|null */
    public function loadActivityRow(string $orgId, string $aid): ?array
    {
        $row = $this->db->createCommand(
            'SELECT
                i.id::text, i.plugin_code AS "pluginCode", p.title AS "pluginTitle", p.category,
                i.author_person_id::text AS "authorPersonId", i.title, i.description, i.status, i.visibility,
                i.tags::text AS "tagsJson", i.active_version_id::text AS "activeVersionId",
                i.created_at::text AS "createdAt", i.updated_at::text AS "updatedAt",
                v.version_number AS "versionNumber", v.instructions, v.config::text AS "configJson",
                v.content::text AS "contentJson", v.time_limit_seconds AS "timeLimitSeconds",
                v.max_attempts AS "maxAttempts", v.passing_score_percent AS "passingScorePercent",
                v.grading_policy AS "gradingPolicy", v.reveal_answers_policy AS "revealAnswersPolicy"
             FROM activity.items i
             JOIN activity.plugins p ON p.code = i.plugin_code
             LEFT JOIN activity.versions v ON v.id = i.active_version_id
             WHERE i.id = CAST(:id AS uuid) AND i.organization_id = CAST(:org AS uuid)',
            [':id' => $aid, ':org' => $orgId],
        )->queryOne();

        return is_array($row) ? $row : null;
    }

    public function assertAttemptAssignmentAccess(AuthenticatedIdentity $identity, string $orgId, mixed $assignmentId): void
    {
        if (!is_string($assignmentId) || $assignmentId === '') {
            return;
        }

        $assignment = $this->db->createCommand(
            "SELECT id::text, target_type AS \"targetType\", target_id::text AS \"targetId\"
             FROM activity.assignments
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid)
               AND status = 'ACTIVE' AND revoked_at IS NULL",
            [':id' => $assignmentId, ':org' => $orgId],
        )->queryOne();
        if (!is_array($assignment)) {
            throw new HttpError(409, 'assignment_unavailable');
        }
        if (!$this->policy()->isAssignmentRecipient($identity, $orgId, ActivityPayload::assoc($assignment))) {
            throw new HttpError(403, 'assignment_forbidden');
        }
    }
}
