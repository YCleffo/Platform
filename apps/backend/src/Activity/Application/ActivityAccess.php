<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Account\Application\GetAccount;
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
        private ActivityDomainPolicyInterface $domainPolicy,
        private ActivityAssignmentLookup $assignments,
        private GetAccount $accounts,
        public ActivityPluginAvailability $availability,
    ) {}

    public function canManageModules(string $accountId): bool
    {
        return $this->permissions->hasPermission($accountId, 'core.organizations.manage');
    }

    public function assertAccess(AuthenticatedIdentity $identity, string $organizationId, string $permission): string
    {
        if (!$this->availability->activityEnabled($identity->accountId, $organizationId)) {
            throw new HttpError(404, 'module_unavailable');
        }
        $personId = $identity->personId;
        if ($personId === null || $personId === '' || $this->accounts->activePersonId($identity->accountId) !== $personId) {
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
        return $this->domainPolicy;
    }

    public function participantActive(string $organizationId, string $personId): bool
    {
        return $this->organizations->activeMember($personId, $organizationId);
    }

    /**
     * @param iterable<array<string, mixed>> $rows
     * @return \Generator<int, array<string, mixed>>
     */
    public function reviewableAttempts(AuthenticatedIdentity $identity, string $organizationId, iterable $rows): \Generator
    {
        foreach (self::batches($rows) as $batch) {
            yield from $this->reviewableBatch($identity, $organizationId, $batch);
        }
    }

    /**
     * @param iterable<array<string,mixed>> $rows
     * @return \Generator<int,array<string,mixed>>
     */
    public function viewableAssignments(AuthenticatedIdentity $identity, string $organization, iterable $rows): \Generator
    {
        foreach (self::batches($rows) as $batch) {
            $access = $this->domainPolicy->assignmentAccess($identity, $organization, $batch, includeViewers: true);
            foreach (array_intersect_key($batch, $access) as $row) {
                yield $row;
            }
        }
    }

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,true> Indexes of assignments this caller may revoke on their own.
     */
    public function revocableAssignments(AuthenticatedIdentity $identity, string $organization, array $rows): array
    {
        $allowed = $this->domainPolicy->revocableAssignments($identity, $organization, $rows);
        $ids = ActivityPayload::stringList(array_column(array_intersect_key($rows, $allowed), 'id'));
        $homework = $this->domainPolicy->homeworkAssignments($organization, $ids);
        return array_filter($allowed, static fn(int $slot): bool => !isset($homework[(string) ($rows[$slot]['id'] ?? '')]), ARRAY_FILTER_USE_KEY);
    }

    /**
     * @param iterable<array<string,mixed>> $rows
     * @return \Generator<int,list<array<string,mixed>>>
     */
    private static function batches(iterable $rows): \Generator
    {
        $batch = [];
        foreach ($rows as $row) {
            $batch[] = $row;
            if (count($batch) === 100) {
                yield $batch;
                $batch = [];
            }
        }
        if ($batch !== []) {
            yield $batch;
        }
    }

    /**
     * @param list<array<string, mixed>> $rows
     * @return \Generator<int, array<string, mixed>>
     */
    private function reviewableBatch(AuthenticatedIdentity $identity, string $organizationId, array $rows): \Generator
    {
        $participants = array_map(static fn(array $row): string => (string) $row['participantPersonId'], $rows);
        $names = $this->organizations->activeMemberNames(array_values(array_unique($participants)), $organizationId);
        $policy = $this->policy();
        $decisions = [];
        foreach ($rows as $row) {
            $participant = (string) $row['participantPersonId'];
            if (!isset($names[$participant])) {
                continue;
            }
            $assignment = is_string($row['assignmentId']) ? $row['assignmentId'] : null;
            $author = is_string($row['authorPersonId']) ? $row['authorPersonId'] : null;
            $key = implode(':', [$participant, $assignment ?? '', $author ?? '']);
            $decisions[$key] ??= $policy->canReviewParticipantAttempt($identity, $organizationId, $participant, $assignment, $author);
            if (!$decisions[$key]) {
                continue;
            }
            $row['participantName'] = $names[$participant];
            yield $row;
        }
    }

    public function isOrgAdmin(string $accountId): bool
    {
        return $this->domainPolicy->isOrgAdmin($accountId);
    }

    /** @return array<string, mixed>|null */
    public function loadActivityRow(string $orgId, string $aid, ?string $accountId = null): ?array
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
             LEFT JOIN activity.versions v ON v.id = i.active_version_id AND v.activity_id = i.id
             WHERE i.id = CAST(:id AS uuid) AND i.organization_id = CAST(:org AS uuid) AND i.deleted_at IS NULL',
            [':id' => $aid, ':org' => $orgId],
        )->queryOne();

        if (!is_array($row)) {
            return null;
        }
        $this->availability->assertEnabled($orgId, (string) $row['pluginCode'], $accountId);
        return $row;
    }

    /** Read the active version after acquiring the item lock, in a separate statement. */
    public function lockLiveActivity(string $orgId, string $aid, bool $exclusive = true): void
    {
        $lock = $exclusive ? 'FOR UPDATE' : 'FOR SHARE';
        $found = $this->db->createCommand(
            "SELECT plugin_code FROM activity.items
             WHERE id = CAST(:id AS uuid) AND organization_id = CAST(:org AS uuid) AND deleted_at IS NULL
             {$lock}",
            [':id' => $aid, ':org' => $orgId],
        )->queryScalar();
        if ($found === false) {
            throw new HttpError(404, 'activity_not_found');
        }
        $this->availability->lockEnabled($orgId, (string) $found);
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

    /**
     * Recheck persisted notifications and events against their current assignment, including older events without a room ID.
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleAssignments(string $accountId, string $personId, string $organizationId, array $ids): array
    {
        if ($ids === [] || !$this->availability->activityEnabled($accountId, $organizationId)) {
            return [];
        }
        $members = $this->organizations->grantedMembers($organizationId, ['activity.use'], [$personId]);
        if (!in_array($accountId, $members[$personId]['accountIds'] ?? [], true)) {
            return [];
        }
        $rows = $this->assignments->activeByIds($organizationId, $ids);
        $allowedCodes = $this->availability->enabledCodes($organizationId, $accountId);
        $rows = array_values(array_filter($rows, static fn(array $row): bool => in_array($row['pluginCode'], $allowedCodes, true)));
        $identity = new AuthenticatedIdentity($accountId, $personId, '', [], [], null, null);
        $allowed = $this->domainPolicy->assignmentAccess($identity, $organizationId, $rows);
        return array_column(array_intersect_key($rows, $allowed), 'id');
    }

    public function submissionRecipient(string $organization, string $attempt): ?string
    {
        return $this->assignments->attemptsByIds($organization, [$attempt])[0]['recipient'] ?? null;
    }

    /**
     * Submissions target the assigner or, for unassigned activities, the author. Released results target the participant or their authorized parent.
     * @param list<string> $results
     * @param list<string> $submissions
     * @return array{activity_attempt:list<string>,activity_submitted:list<string>}
     */
    public function visibleAttemptNotices(
        AuthenticatedIdentity $identity,
        string $organization,
        array $results,
        array $submissions,
        ?string $child = null,
    ): array {
        $visible = ['activity_attempt' => [], 'activity_submitted' => []];
        $viewer = $identity->personId;
        if ($viewer === null || !$this->availability->activityEnabled($identity->accountId, $organization) || ($results === [] && $submissions === [])) {
            return $visible;
        }
        $accounts = $this->organizations->grantedMembers($organization, ['activity.use'], [$viewer]);
        if (!in_array($identity->accountId, $accounts[$viewer]['accountIds'] ?? [], true)) {
            return $visible;
        }
        $excluded = $child === null ? [] : $this->domainPolicy->analyticsExclusions($identity, $organization, $child);
        if ($excluded === null) {
            return $visible;
        }
        $released = array_fill_keys(array_diff($results, $excluded), true);
        $review = $child === null && $submissions !== []
            && ($this->isOrgAdmin($identity->accountId) || $this->permissions->hasPermission($identity->accountId, 'activity.review'));
        $submitted = $review ? array_fill_keys($submissions, true) : [];
        $rows = $this->assignments->attemptsByIds($organization, array_keys($released + $submitted));
        $allowedCodes = $this->availability->enabledCodes($organization, $identity->accountId);
        $members = $this->organizations->activeMemberNames(array_values(array_unique(array_column($rows, 'participant'))), $organization);
        foreach ($rows as $row) {
            if (!isset($members[$row['participant']]) || !in_array($row['pluginCode'], $allowedCodes, true)) {
                continue;
            }
            if (isset($released[$row['id']]) && $row['participant'] === ($child ?? $viewer) && $row['published'] !== null) {
                $visible['activity_attempt'][] = $row['id'];
            }
            if (isset($submitted[$row['id']]) && $row['recipient'] === $viewer && $row['participant'] !== $viewer) {
                $visible['activity_submitted'][] = $row['id'];
            }
        }
        return $visible;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    public function visibleAttemptEvents(string $accountId, string $personId, string $organizationId, array $ids): array
    {
        if ($ids === [] || !$this->availability->activityEnabled($accountId, $organizationId)) {
            return [];
        }
        $members = $this->organizations->grantedMembers($organizationId, ['activity.use'], [$personId]);
        if (!in_array($accountId, $members[$personId]['accountIds'] ?? [], true)) {
            return [];
        }
        $codes = $this->availability->enabledCodes($organizationId, $accountId);
        $rows = array_filter(
            $this->assignments->attemptsByIds($organizationId, $ids),
            static fn(array $row): bool =>
            $row['participant'] === $personId && in_array($row['pluginCode'], $codes, true),
        );
        $assignments = [];
        foreach ($rows as $row) {
            if ($row['state'] === 'IN_PROGRESS' && $row['assignmentId'] !== null) {
                $assignments[] = $row['assignmentId'];
            }
        }
        $visible = $this->visibleAssignments($accountId, $personId, $organizationId, $assignments);
        return array_column(array_filter(
            $rows,
            static fn(array $row): bool =>
            $row['state'] !== 'IN_PROGRESS' || $row['assignmentId'] === null || in_array($row['assignmentId'], $visible, true),
        ), 'id');
    }

    public function canSubscribe(string $accountId, string $organizationId, string $personId, string $activityId): bool
    {
        if (!$this->availability->activityEnabled($accountId, $organizationId) || $this->accounts->activePersonId($accountId) !== $personId
            || !$this->organizations->activeMember($personId, $organizationId)) {
            return false;
        }
        try {
            $activity = $this->loadActivityRow($organizationId, $activityId, $accountId);
        } catch (HttpError $error) {
            if ($error->reason !== 'module_unavailable') {
                throw $error;
            }
            return false;
        }
        if ($activity === null) {
            return false;
        }
        $identity = new AuthenticatedIdentity($accountId, $personId, '', [], [], null, null);
        $activity['config'] = ActivityPayload::decodeObject((string) ($activity['configJson'] ?? '{}'));
        if (!$this->permissions->hasPermission($accountId, 'activity.use')
            || !$this->policy()->canAccessActivity($identity, $organizationId, $activity)) {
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

        $assignments = $this->assignments->activeForActivity($organizationId, $activityId);
        return $this->domainPolicy->assignmentAccess($identity, $organizationId, $assignments) !== [];
    }
}
