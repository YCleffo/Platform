<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Activity\Application\ActivityAssignmentLookup;
use App\Activity\Application\DefaultActivityDomainPolicy;
use App\Chat\Application\ChatRoomVisibility;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;
use App\Education\Application\EducationAccess;
use App\Education\Application\EducationError;
use App\Education\Application\ParentScope;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class EducationActivityDomainPolicy extends DefaultActivityDomainPolicy
{
    /** @param \Closure():EducationAccess $education Resolved after the Activity and Education services have been built. */
    public function __construct(
        private ConnectionInterface $db,
        ActivityAssignmentLookup $assignments,
        OrganizationRepository $organizations,
        PermissionService $permissions,
        ChatRoomVisibility $chat,
        private \Closure $education,
    ) {
        parent::__construct($assignments, $organizations, $permissions, $chat);
    }

    protected function targetTypes(): array
    {
        $base = parent::targetTypes();
        return ($this->education)()->enabled() ? [...$base, 'group', 'lesson', 'student', 'homework'] : $base;
    }

    public function canCreateAssignments(AuthenticatedIdentity $identity, string $organizationId, string $targetType, array $targetIds): bool
    {
        if ($targetType !== 'student') {
            return parent::canCreateAssignments($identity, $organizationId, $targetType, $targetIds);
        }
        if ($targetIds === [] || $identity->personId === null || $identity->personId === '' || !($this->education)()->enabled()) {
            return false;
        }
        if ($this->isOrgAdmin($identity->accountId)) {
            return count($targetIds) === (int) $this->db->createCommand(
                'SELECT count(*) FROM education.students WHERE organization_id=CAST(:org AS uuid)
                    AND id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
                [':org' => $organizationId, ':ids' => json_encode($targetIds, JSON_THROW_ON_ERROR)],
            )->queryScalar();
        }
        $targets = [];
        foreach ($targetIds as $slot => $target) {
            $targets[] = ['slot' => $slot, 'kind' => 'student', 'target' => $target];
        }
        return count($targets) === count($this->teachingTargets($identity, $organizationId, $targets));
    }

    public function canAssignTarget(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $targetType,
        string $targetId,
        bool $creating = false,
    ): bool {
        $personId = $identity->personId ?? '';
        if ($personId === '') {
            return false;
        }
        if (in_array($targetType, ['room', 'organization'], true) || !($this->education)()->enabled()) {
            return parent::canAssignTarget($identity, $organizationId, $targetType, $targetId, $creating);
        }
        if ($targetType === 'person') {
            if (!$this->organizations->activeMember($targetId, $organizationId)) {
                return false;
            }
            if ($this->isOrgAdmin($identity->accountId)) {
                return true;
            }
        }
        if ($creating && $targetType === 'group') {
            return $this->db->createCommand(
                'SELECT g.id FROM education.groups g WHERE g.organization_id=CAST(:org AS uuid)
                AND g.id=CAST(:target AS uuid) AND g.archived_at IS NULL
                AND (CAST(:admin AS boolean) OR education.can_teach_group(g.organization_id,CAST(:actor AS uuid),g.id))
                FOR SHARE OF g',
                [':org' => $organizationId, ':target' => $targetId, ':actor' => $identity->accountId,
                    ':admin' => $this->isOrgAdmin($identity->accountId)],
            )->queryScalar() !== false;
        }
        if ($this->isOrgAdmin($identity->accountId)) {
            return $this->assignmentTargetExists($organizationId, $targetType, $targetId);
        }

        if ($targetType === 'person' && $targetId === $personId) {
            return true;
        }
        return $this->teachingTargets($identity, $organizationId, [
            ['slot' => 0, 'kind' => $targetType, 'target' => $targetId],
        ]) !== [];
    }

    /**
     * @param list<array{slot:int,kind:string,target:string,...}> $targets
     * @return array<int,true>
     */
    private function teachingTargets(AuthenticatedIdentity $identity, string $organization, array $targets): array
    {
        if ($targets === [] || !$this->permissions->hasPermission($identity->accountId, 'education.access')) {
            return [];
        }
        /** @var list<array{slot:int,student:?string,person:?string}> $rows */
        $rows = $this->db->createCommand(
            <<<'SQL'
            WITH targets AS (
                SELECT * FROM jsonb_to_recordset(CAST(:targets AS jsonb)) AS t(slot integer, kind text, target uuid)
            )
            SELECT t.slot, NULL::text AS student, NULL::text AS person FROM targets t
            JOIN education.groups g ON t.kind = 'group' AND g.id = t.target AND g.organization_id = CAST(:org AS uuid)
            WHERE education.can_teach_group(g.organization_id, CAST(:actor AS uuid), g.id)
            UNION ALL
            SELECT t.slot, s.id::text, s.person_id::text FROM targets t
            JOIN education.students s ON s.organization_id = CAST(:org AS uuid)
              AND ((t.kind = 'student' AND s.id = t.target) OR (t.kind = 'person' AND s.person_id = t.target))
            WHERE s.owner_account_id = CAST(:actor AS uuid) OR EXISTS (
                SELECT 1 FROM education.group_students gs
                WHERE gs.organization_id = s.organization_id AND gs.student_id = s.id
                  AND education.can_teach_group(gs.organization_id, CAST(:actor AS uuid), gs.group_id)
            )
            UNION ALL
            SELECT t.slot, NULL, NULL FROM targets t
            JOIN education.lessons l ON t.kind = 'lesson' AND l.id = t.target AND l.organization_id = CAST(:org AS uuid)
            WHERE education.can_teach_group(l.organization_id, CAST(:actor AS uuid), l.group_id)
            UNION ALL
            SELECT t.slot, NULL, NULL FROM targets t
            JOIN education.homework_assignments h ON t.kind = 'homework' AND h.id = t.target AND h.organization_id = CAST(:org AS uuid)
            WHERE h.author_account_id = CAST(:actor AS uuid)
               OR (h.group_id IS NOT NULL AND education.can_teach_group(h.organization_id, CAST(:actor AS uuid), h.group_id))
            SQL,
            [':targets' => json_encode($targets, JSON_THROW_ON_ERROR), ':org' => $organization, ':actor' => $identity->accountId],
        )->queryAll();
        $students = [];
        foreach ($rows as $row) {
            if ($row['student'] !== null && $row['person'] !== null) {
                $students[$row['student']] = $row['person'];
            }
        }
        $visible = $students === [] ? [] : ($this->education)()->visibleStudents($students, $organization);
        $allowed = [];
        foreach ($rows as $row) {
            if ($row['student'] === null || isset($visible[$row['student']])) {
                $allowed[$row['slot']] = true;
            }
        }
        return $allowed;
    }

    public function resolveAssignmentRecipients(
        string $organizationId,
        string $targetType,
        string $targetId,
        string $assignerPersonId,
    ): array {
        if (in_array($targetType, ['person', 'room', 'organization'], true) || !($this->education)()->enabled()) {
            return parent::resolveAssignmentRecipients($organizationId, $targetType, $targetId, $assignerPersonId);
        }

        $candidates = $this->assignmentStudents($organizationId, [
            ['slot' => 0, 'kind' => $targetType, 'target' => $targetId, 'assignment' => null],
        ]);
        if ($candidates === []) {
            return [];
        }
        $access = ($this->education)();
        $visible = $access->visibleStudents(array_column($candidates, 'person', 'student'), $organizationId);
        $members = $this->organizations->grantedMembers(
            $organizationId,
            ['activity.use', 'education.access', 'education.student.use'],
            array_values(array_unique(array_column($visible, 'personId'))),
            $assignerPersonId,
        );
        $recipients = [];
        foreach ($candidates as $candidate) {
            $person = $candidate['person'];
            if (isset($visible[$candidate['student']]) && in_array($candidate['account'], $members[$person]['accountIds'] ?? [], true)) {
                $recipients[$person] = true;
            }
        }
        return array_keys($recipients);
    }

    public function revocableAssignments(AuthenticatedIdentity $identity, string $organizationId, array $rows): array
    {
        $allowed = parent::revocableAssignments($identity, $organizationId, $rows);
        if ($identity->personId === null || count($allowed) === count($rows) || !($this->education)()->enabled()
            || !$this->permissions->hasPermission($identity->accountId, 'activity.assign')) {
            return $allowed;
        }

        $targets = [];
        foreach (array_diff_key($rows, $allowed) as $slot => $row) {
            $kind = $row['targetType'] ?? null;
            $target = $row['targetId'] ?? null;
            if (is_string($kind) && is_string($target)) {
                $targets[] = ['slot' => $slot, 'kind' => $kind, 'target' => $target];
            }
        }
        return $allowed + $this->teachingTargets($identity, $organizationId, $targets);
    }

    public function homeworkAssignments(string $organizationId, array $assignmentIds): array
    {
        if ($assignmentIds === []) {
            return [];
        }
        /** @var list<string> $ids */
        $ids = $this->db->createCommand(
            'SELECT activity_assignment_id::text FROM education.homework_recipients
             WHERE organization_id = CAST(:org AS uuid)
               AND activity_assignment_id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid)',
            [':org' => $organizationId, ':ids' => json_encode($assignmentIds, JSON_THROW_ON_ERROR)],
        )->queryColumn();
        return array_fill_keys($ids, true);
    }

    public function assignmentAccess(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $rows,
        bool $includeViewers = false,
    ): array {
        $allowed = parent::assignmentAccess($identity, $organizationId, $rows, $includeViewers);
        if ($identity->personId === null || $identity->personId === '' || count($allowed) === count($rows)
            || !($this->education)()->enabled()) {
            return $allowed;
        }
        $canReview = $includeViewers && (
            $this->permissions->hasPermission($identity->accountId, 'activity.assign')
            || $this->permissions->hasPermission($identity->accountId, 'activity.review')
            || $this->permissions->hasPermission($identity->accountId, 'education.activities.manage')
        );
        $targets = [];
        foreach (array_diff_key($rows, $allowed) as $slot => $row) {
            $kind = $row['targetType'] ?? $row['target_type'] ?? null;
            $target = $row['targetId'] ?? $row['target_id'] ?? null;
            if (!is_string($kind) || !is_string($target) || !in_array($kind, ['group', 'student', 'lesson', 'homework', 'person'], true)) {
                continue;
            }
            $id = $row['id'] ?? null;
            $targets[] = [
                'slot' => $slot,
                'kind' => $kind,
                'target' => $target,
                'assignment' => is_string($id) ? $id : null,
            ];
        }
        if ($canReview) {
            $allowed += $this->teachingTargets($identity, $organizationId, $targets);
            $targets = array_values(array_filter($targets, static fn(array $target): bool => !isset($allowed[$target['slot']])));
        }
        if ($targets === []) {
            return $allowed;
        }

        $access = ($this->education)();
        $students = [];
        if ($this->permissions->hasPermission($identity->accountId, 'education.student.use')) {
            try {
                $scope = $access->studentScope($identity, $organizationId, 'education.student.use');
                if ($scope->studentId !== null) {
                    $students[$scope->studentId] = $scope->personId;
                }
            } catch (EducationError $error) {
                if (!in_array($error->status, [403, 404], true)) {
                    throw $error;
                }
            }
        }
        if ($includeViewers) {
            foreach ($access->parentScopes($identity, $organizationId) as $child) {
                $students[$child->studentId] = $child->studentPersonId;
            }
        }
        if ($students !== []) {
            foreach ($this->assignmentStudents($organizationId, $targets, array_keys($students), $identity->personId) as $candidate) {
                if (($students[$candidate['student']] ?? null) === $candidate['person']
                    && ($candidate['person'] !== $identity->personId || $candidate['account'] === $identity->accountId)) {
                    $allowed[$candidate['slot']] = true;
                }
            }
        }
        return $allowed;
    }

    /**
     * Resolve a page of assignment targets and their resource restrictions in one pass for both delivery and reads.
     * @param list<array{slot:int,kind:string,target:string,assignment:?string}> $targets
     * @param list<string>|null $students
     * @return list<array{slot:int,student:string,person:string,account:?string,group:?string,lesson:?string,homework:?string}>
     */
    private function assignmentStudents(string $organization, array $targets, ?array $students = null, ?string $viewer = null): array
    {
        $params = [':org' => $organization, ':targets' => json_encode($targets, JSON_THROW_ON_ERROR)];
        $sql = <<<'SQL'
            WITH targets AS (
                SELECT * FROM jsonb_to_recordset(CAST(:targets AS jsonb)) AS t(slot integer, kind text, target uuid, assignment uuid)
            ), candidates AS (
                SELECT t.slot, s.id AS student, NULL::uuid AS group_id, NULL::uuid AS lesson_id, hr.assignment_id AS homework_id
                FROM targets t
                JOIN education.students s ON s.organization_id = CAST(:org AS uuid)
                  AND ((t.kind = 'student' AND s.id = t.target) OR (t.kind = 'person' AND s.person_id = t.target))
                LEFT JOIN education.homework_recipients hr ON hr.organization_id = s.organization_id
                  AND hr.activity_assignment_id = t.assignment AND hr.student_id = s.id AND hr.person_id = s.person_id
                UNION ALL
                SELECT t.slot, gs.student_id, g.id, l.id, NULL
                FROM targets t
                LEFT JOIN education.lessons l ON t.kind = 'lesson' AND l.id = t.target
                  AND l.organization_id = CAST(:org AS uuid) AND l.status <> 'cancelled'
                JOIN education.groups g ON g.organization_id = CAST(:org AS uuid) AND g.archived_at IS NULL
                  AND ((t.kind = 'group' AND g.id = t.target) OR (t.kind = 'lesson' AND g.id = l.group_id))
                JOIN education.group_students gs ON gs.organization_id = g.organization_id AND gs.group_id = g.id
                UNION ALL
                SELECT t.slot, hr.student_id, NULL, NULL, h.id
                FROM targets t
                JOIN education.homework_recipients hr ON t.kind = 'homework' AND hr.organization_id = CAST(:org AS uuid)
                  AND (hr.assignment_id = t.target OR hr.activity_assignment_id = t.assignment OR hr.activity_assignment_id = t.target)
                JOIN education.homework_assignments h ON h.organization_id = hr.organization_id AND h.id = hr.assignment_id
                  AND h.status = 'PUBLISHED' AND h.deleted_at IS NULL
            )
            SELECT c.slot, s.id::text AS student, s.person_id::text AS person, a.account_id::text AS account,
                   c.group_id::text AS "group", c.lesson_id::text AS lesson, c.homework_id::text AS homework
            FROM candidates c JOIN education.students s ON s.organization_id = CAST(:org AS uuid) AND s.id = c.student
            LEFT JOIN education.student_accounts a ON a.organization_id = s.organization_id AND a.student_id = s.id
              AND a.person_id = s.person_id AND a.revoked_at IS NULL
            SQL;
        if ($students !== null) {
            $sql .= ' WHERE s.id IN (SELECT jsonb_array_elements_text(CAST(:students AS jsonb))::uuid)';
            $params[':students'] = json_encode($students, JSON_THROW_ON_ERROR);
        }
        /** @var list<array{slot:int,student:string,person:string,account:?string,group:?string,lesson:?string,homework:?string}> $candidates */
        $candidates = $this->db->createCommand($sql, $params)->queryAll();
        $access = ($this->education)();
        foreach (['group', 'lesson', 'homework'] as $type) {
            $checks = [];
            foreach ($candidates as $candidate) {
                $resource = $candidate[$type];
                if ($resource !== null) {
                    $checks[] = ['subject' => $candidate['person'], 'resource' => $resource];
                    if ($viewer !== null && $viewer !== $candidate['person']) {
                        $checks[] = ['subject' => $viewer, 'resource' => $resource];
                    }
                }
            }
            if ($checks === []) {
                continue;
            }
            $blocked = $access->blockedPairs($type, $checks);
            foreach ($candidates as $index => $candidate) {
                $resource = $candidate[$type];
                if ($resource !== null && (isset($blocked[$resource][$candidate['person']])
                    || ($viewer !== null && isset($blocked[$resource][$viewer])))) {
                    unset($candidates[$index]);
                }
            }
        }
        return array_values($candidates);
    }

    private function assignmentTargetExists(string $organizationId, string $targetType, string $targetId): bool
    {
        $scope = match ($targetType) {
            'group' => 'education.groups WHERE id = CAST(:target AS uuid)',
            'student' => 'education.students WHERE id = CAST(:target AS uuid)',
            'lesson' => 'education.lessons WHERE id = CAST(:target AS uuid)',
            'homework' => 'education.homework_assignments WHERE id = CAST(:target AS uuid)',
            default => null,
        };
        if ($scope === null) {
            return false;
        }

        return (bool) $this->db->createCommand(
            "SELECT EXISTS(SELECT 1 FROM {$scope} AND organization_id = CAST(:org AS uuid))",
            [':target' => $targetId, ':org' => $organizationId],
        )->queryScalar();
    }

    public function assignmentAttemptLimit(string $organizationId, string $assignmentId): ?int
    {
        if (!($this->education)()->enabled()) {
            return null;
        }
        $limit = $this->db->createCommand(
            'SELECT h.max_attempts FROM education.homework_recipients r
             JOIN education.homework_assignments h ON h.id = r.assignment_id AND h.organization_id = r.organization_id
             WHERE r.activity_assignment_id = CAST(:assignment AS uuid) AND r.organization_id = CAST(:org AS uuid)',
            [':assignment' => $assignmentId, ':org' => $organizationId],
        )->queryScalar();

        return is_numeric($limit) ? (int) $limit : null;
    }

    public function canAccessParticipantAttempt(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $participantPersonId,
        ?string $assignmentId,
        ?string $activityAuthorPersonId,
        string $attemptId,
    ): bool {
        if (parent::canAccessParticipantAttempt(
            $identity,
            $organizationId,
            $participantPersonId,
            $assignmentId,
            $activityAuthorPersonId,
            $attemptId,
        )) {
            return true;
        }
        $child = $this->guardianScope($identity, $organizationId, $participantPersonId);
        return $child !== null && ($this->education)()->familyResourceAllowed($child, 'attempt', $attemptId);
    }

    protected function supervisesParticipant(AuthenticatedIdentity $identity, string $organizationId, string $participantPersonId): bool
    {
        return $this->teachesStudentPerson($identity, $organizationId, $participantPersonId);
    }

    protected function supervisesTarget(AuthenticatedIdentity $identity, string $organizationId, string $targetType, string $targetId): bool
    {
        return $this->canAssignTarget($identity, $organizationId, $targetType, $targetId);
    }

    /** @return list<string>|null Attempt IDs excluded before aggregate calculations, or null when analytics are denied. */
    public function analyticsExclusions(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $targetPersonId,
    ): ?array {
        $personId = $identity->personId ?? '';
        if ($personId === '') {
            return null;
        }
        if ($targetPersonId === $personId || $this->isOrgAdmin($identity->accountId)
            || ($this->permissions->hasPermission($identity->accountId, 'activity.review')
                && $this->teachesStudentPerson($identity, $organizationId, $targetPersonId))) {
            return [];
        }
        $child = $this->guardianScope($identity, $organizationId, $targetPersonId);
        return $child === null ? null : ($this->education)()->resourceExclusions($child, 'attempt');
    }

    private function teachesStudentPerson(AuthenticatedIdentity $identity, string $organizationId, string $studentPersonId): bool
    {
        return ($this->education)()->enabled() && $this->teachingTargets($identity, $organizationId, [
            ['slot' => 0, 'kind' => 'person', 'target' => $studentPersonId],
        ]) !== [];
    }

    private function guardianScope(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $studentPersonId,
    ): ?ParentScope {
        foreach (($this->education)()->parentScopes($identity, $organizationId) as $child) {
            if ($child->studentPersonId === $studentPersonId) {
                return $child;
            }
        }
        return null;
    }

    protected function canBrowseRestricted(AuthenticatedIdentity $identity, string $organizationId, bool $includeReviewers): bool
    {
        if (!($this->education)()->enabled()) {
            return parent::canBrowseRestricted($identity, $organizationId, $includeReviewers);
        }
        if (!$this->permissions->hasPermission($identity->accountId, 'activity.create')
            && !$this->permissions->hasPermission($identity->accountId, 'activity.assign')
            && !$this->permissions->hasPermission($identity->accountId, 'activity.review')
            && !$this->permissions->hasPermission($identity->accountId, 'education.activities.manage')) {
            return false;
        }
        return (bool) $this->db->createCommand(
            'SELECT EXISTS(
                SELECT 1 FROM education.teachers t
                WHERE t.organization_id = CAST(:org AS uuid) AND t.account_id = CAST(:account AS uuid)
                  AND t.person_id = CAST(:person AS uuid)
            )',
            [':org' => $organizationId, ':account' => $identity->accountId, ':person' => $identity->personId],
        )->queryScalar();
    }
}
