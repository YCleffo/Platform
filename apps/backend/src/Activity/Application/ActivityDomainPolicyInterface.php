<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;

/**
 * Domain authorization & recipient resolution port for the Universal Activity Engine.
 * Keeps App\Activity decoupled from product-specific schemas (e.g., Education groups/students/guardians).
 */
interface ActivityDomainPolicyInterface
{
    /**
     * @param array<string, mixed> $activityRow
     */
    public function canAccessActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $activityRow,
    ): bool;

    /**
     * Whether the identity may start an open-practice attempt (no assignmentId) on a PUBLISHED activity.
     *
     * @param array<string, mixed> $activityRow
     */
    public function canStartOpenPractice(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $activityRow,
    ): bool;

    /** Creating assignments runs in the insert transaction so the domain can lock mutable targets. */
    public function canAssignTarget(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $targetType,
        string $targetId,
        bool $creating = false,
    ): bool;

    /** @param list<string> $targetIds */
    public function canCreateAssignments(AuthenticatedIdentity $identity, string $organizationId, string $targetType, array $targetIds): bool;

    /**
     * @return list<string>
     */
    public function resolveAssignmentRecipients(
        string $organizationId,
        string $targetType,
        string $targetId,
        string $assignerPersonId,
    ): array;

    /**
     * @param array<string, mixed> $assignmentRow
     */
    public function isAssignmentRecipient(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $assignmentRow,
    ): bool;

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,true> Allowed row indexes. Reviewer access never authorizes participation or delivery.
     */
    public function assignmentAccess(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $rows,
        bool $includeViewers = false,
    ): array;

    public function isOrgAdmin(string $accountId): bool;

    public function assignmentAttemptLimit(string $organizationId, string $assignmentId): ?int;

    /**
     * @param list<array<string,mixed>> $rows
     * @return array<int,true> Authorized assignment indexes, independent of participation.
     */
    public function revocableAssignments(AuthenticatedIdentity $identity, string $organizationId, array $rows): array;

    /**
     * Assignments created by homework. The homework owns their lifecycle, so they are not revoked on their own.
     *
     * @param list<string> $assignmentIds
     * @return array<string,true>
     */
    public function homeworkAssignments(string $organizationId, array $assignmentIds): array;

    /**
     * Whether the identity may see an assignment row in listAssignments().
     *
     * @param array<string, mixed> $assignmentRow
     */
    public function canViewAssignment(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $assignmentRow,
    ): bool;

    public function canAccessParticipantAttempt(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $participantPersonId,
        ?string $assignmentId,
        ?string $activityAuthorPersonId,
        string $attemptId,
    ): bool;

    public function canReviewParticipantAttempt(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $participantPersonId,
        ?string $assignmentId,
        ?string $activityAuthorPersonId,
    ): bool;

    /** @return list<string>|null Attempt IDs excluded before aggregate calculations, or null when analytics are denied. */
    public function analyticsExclusions(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $targetPersonId,
    ): ?array;
}
