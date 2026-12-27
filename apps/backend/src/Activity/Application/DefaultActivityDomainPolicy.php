<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Chat\Application\ChatRoomVisibility;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Organization\Application\OrganizationRepository;
use App\Core\Rbac\Application\PermissionService;

/**
 * Default domain policy used when no product-specific adapter (such as Education) is bound.
 * Contains zero product-specific SQL.
 */
readonly class DefaultActivityDomainPolicy implements ActivityDomainPolicyInterface
{
    public function __construct(
        protected ActivityAssignmentLookup $assignments,
        protected OrganizationRepository $organizations,
        protected PermissionService $permissions,
        private ChatRoomVisibility $chat,
    ) {}

    public function canAccessActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $activityRow,
    ): bool {
        $personId = $identity->personId ?? '';
        if ($personId === '') {
            return false;
        }

        $authorId = (string) ($activityRow['authorPersonId'] ?? $activityRow['author_person_id'] ?? '');
        if ($authorId === $personId || $this->isOrgAdmin($identity->accountId)) {
            return true;
        }

        $status = (string) ($activityRow['status'] ?? 'DRAFT');
        if ($status !== 'PUBLISHED') {
            return false;
        }

        $visibility = (string) ($activityRow['visibility'] ?? 'organization');
        $activityId = (string) ($activityRow['id'] ?? '');

        if ($visibility === 'private') {
            return $activityId !== '' && $this->hasActiveAssignmentForActivity($identity, $organizationId, $activityId);
        }

        if ($visibility === 'group') {
            return $this->canBrowseRestricted($identity, $organizationId, false)
                || ($activityId !== '' && $this->hasActiveAssignmentForActivity($identity, $organizationId, $activityId));
        }

        $config = ActivityPayload::assoc($activityRow['config'] ?? null);
        if (!empty($config['examOnly']) || (array_key_exists('openPractice', $config) && $config['openPractice'] === false)) {
            if ($this->canBrowseRestricted($identity, $organizationId, true)) {
                return true;
            }
            return $activityId !== '' && $this->hasActiveAssignmentForActivity($identity, $organizationId, $activityId);
        }

        return true;
    }

    protected function canBrowseRestricted(AuthenticatedIdentity $identity, string $organizationId, bool $includeReviewers): bool
    {
        return $this->permissions->hasPermission($identity->accountId, 'activity.create')
            || $this->permissions->hasPermission($identity->accountId, 'activity.assign')
            || ($includeReviewers && $this->permissions->hasPermission($identity->accountId, 'activity.review'));
    }

    public function canStartOpenPractice(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $activityRow,
    ): bool {
        if (($activityRow['status'] ?? '') !== 'PUBLISHED') {
            return false;
        }

        $config = ActivityPayload::assoc($activityRow['config'] ?? null);
        if (!empty($config['examOnly'])) {
            return false;
        }
        if (array_key_exists('openPractice', $config) && $config['openPractice'] === false) {
            return false;
        }

        $visibility = (string) ($activityRow['visibility'] ?? 'organization');
        if (in_array($visibility, ['private', 'group'], true)) {
            return false;
        }

        return in_array($visibility, ['public_catalog', 'organization'], true);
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
        return match ($targetType) {
            'person' => $this->organizations->activeMember($targetId, $organizationId),
            'room' => $this->chat->allows($identity->accountId, $personId, $organizationId, $targetId),
            'organization' => $targetId === $organizationId && $this->isOrgAdmin($identity->accountId),
            default => false,
        };
    }

    public function canCreateAssignments(AuthenticatedIdentity $identity, string $organizationId, string $targetType, array $targetIds): bool
    {
        foreach ($targetIds as $target) {
            if (!$this->canAssignTarget($identity, $organizationId, $targetType, $target, creating: true)) {
                return false;
            }
        }
        return $targetIds !== [];
    }

    public function resolveAssignmentRecipients(
        string $organizationId,
        string $targetType,
        string $targetId,
        string $assignerPersonId,
    ): array {
        if ($targetType === 'room') {
            return $this->chat->otherParticipants($organizationId, $targetId, $assignerPersonId, ['activity.use']);
        }
        if ($targetType !== 'person' && ($targetType !== 'organization' || $targetId !== $organizationId)) {
            return [];
        }
        return array_keys($this->organizations->grantedMembers(
            $organizationId,
            ['activity.use'],
            $targetType === 'person' ? [$targetId] : null,
            $assignerPersonId,
        ));
    }

    public function isAssignmentRecipient(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $assignmentRow,
    ): bool {
        return $this->assignmentAccess($identity, $organizationId, [$assignmentRow]) !== [];
    }

    /** @return list<string> */
    protected function targetTypes(): array
    {
        return ['person', 'organization', 'room'];
    }

    public function assignmentAccess(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $rows,
        bool $includeViewers = false,
    ): array {
        $personId = $identity->personId;
        if ($personId === null || $personId === '' || $rows === []) {
            return [];
        }
        $admin = $includeViewers && $this->isOrgAdmin($identity->accountId);
        $types = $this->targetTypes();
        $rooms = null;
        $allowed = [];
        foreach ($rows as $index => $row) {
            $author = $row['assignedByPersonId'] ?? $row['assigned_by_person_id'] ?? null;
            $kind = $row['targetType'] ?? $row['target_type'] ?? null;
            $target = $row['targetId'] ?? $row['target_id'] ?? null;
            if (!in_array($kind, $types, true)) {
                continue;
            }
            if ($admin || ($includeViewers && $author === $personId)
                || ($kind === 'person' && $target === $personId)
                || ($kind === 'organization' && $target === $organizationId)) {
                $allowed[$index] = true;
            } elseif ($kind === 'room' && is_string($target)) {
                $rooms ??= array_fill_keys($this->chat->visibleIds($identity->accountId, $personId, [$organizationId]), true);
                if (isset($rooms[$target])) {
                    $allowed[$index] = true;
                }
            }
        }
        return $allowed;
    }

    public function revocableAssignments(AuthenticatedIdentity $identity, string $organizationId, array $rows): array
    {
        if ($identity->personId === null || $identity->personId === '') {
            return [];
        }
        $admin = $this->isOrgAdmin($identity->accountId);
        $allowed = [];
        foreach ($rows as $slot => $row) {
            if ($admin || ($row['assignedByPersonId'] ?? null) === $identity->personId) {
                $allowed[$slot] = true;
            }
        }

        return $allowed;
    }

    public function homeworkAssignments(string $organizationId, array $assignmentIds): array
    {
        return [];
    }

    public function assignmentAttemptLimit(string $organizationId, string $assignmentId): ?int
    {
        return null;
    }

    public function canViewAssignment(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $assignmentRow,
    ): bool {
        return $this->assignmentAccess($identity, $organizationId, [$assignmentRow], includeViewers: true) !== [];
    }

    public function canAccessParticipantAttempt(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $participantPersonId,
        ?string $assignmentId,
        ?string $activityAuthorPersonId,
        string $attemptId,
    ): bool {
        return $identity->personId === $participantPersonId
            || $this->canReviewParticipantAttempt($identity, $organizationId, $participantPersonId, $assignmentId, $activityAuthorPersonId);
    }

    public function canReviewParticipantAttempt(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $participantPersonId,
        ?string $assignmentId,
        ?string $activityAuthorPersonId,
    ): bool {
        $personId = $identity->personId ?? '';
        if ($personId === '') {
            return false;
        }
        if ($this->isOrgAdmin($identity->accountId)) {
            return true;
        }
        if ($participantPersonId === $personId || !$this->permissions->hasPermission($identity->accountId, 'activity.review')) {
            return false;
        }
        if ($activityAuthorPersonId === $personId || $this->supervisesParticipant($identity, $organizationId, $participantPersonId)) {
            return true;
        }
        $assignment = $assignmentId === null ? null : $this->assignments->forReview($organizationId, $assignmentId);
        return $assignment !== null && ($assignment['assignedBy'] === $personId
            || $this->supervisesTarget($identity, $organizationId, $assignment['targetType'], $assignment['targetId']));
    }

    /** Products with teaching relations let the responsible person review attempts in activities of other authors. */
    protected function supervisesParticipant(AuthenticatedIdentity $identity, string $organizationId, string $participantPersonId): bool
    {
        return false;
    }

    protected function supervisesTarget(AuthenticatedIdentity $identity, string $organizationId, string $targetType, string $targetId): bool
    {
        return false;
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
        return $targetPersonId === $personId || $this->isOrgAdmin($identity->accountId)
            || $this->permissions->hasPermission($identity->accountId, 'activity.review') ? [] : null;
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

    private function hasActiveAssignmentForActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
    ): bool {
        $rows = $this->assignments->activeForActivity($organizationId, $activityId);
        return $this->assignmentAccess($identity, $organizationId, $rows) !== [];
    }
}
