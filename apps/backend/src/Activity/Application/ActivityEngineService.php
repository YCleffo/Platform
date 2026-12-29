<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Internationalization\Application\LocaleContext;

/**
 * Public application entry point for the Universal Activity Engine (PLATFORM_11 / PLATFORM_12).
 *
 * Intentionally a thin delegation layer: existing consumers (ActivityAction,
 * EducationService) keep a stable facade while cohesive services own responsibilities.
 */
final readonly class ActivityEngineService
{
    public function __construct(
        private ActivityAuthoringService $authoring,
        private ActivityAttemptService $attempts,
        private ActivityGradingService $grading,
        private ActivityQuestionBankService $questionBank,
        private ActivityAnalyticsService $analytics,
        private ActivityPluginCatalogService $pluginCatalog,
        private ActivityAssignmentRevocation $revocation,
    ) {}
    /** @return array{items: list<array<string, mixed>>} */
    public function listPlugins(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->pluginCatalog->listPlugins($identity, $organizationId);
    }

    /** @return array{items:list<array{code:string,enabled:bool,available:bool}>,canManage:bool} */
    public function listModules(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->pluginCatalog->listModules($identity, $organizationId);
    }

    /** @param array<string,mixed> $input
     * @return array{items:list<array{code:string,enabled:bool,available:bool}>,canManage:bool}
     */
    public function setModule(AuthenticatedIdentity $identity, string $organizationId, string $code, array $input): array
    {
        return $this->pluginCatalog->setModule($identity, $organizationId, $code, $input);
    }

    /** @param array<string, mixed> $query @return array<string, mixed> */
    public function listActivities(
        AuthenticatedIdentity $identity,
        string $organizationId,
        array $query = [],
        ?LocaleContext $locale = null,
    ): array {
        return $this->authoring->listActivities($identity, $organizationId, $query, $locale);
    }
    /** @return array<string, mixed> */
    public function getActivity(AuthenticatedIdentity $identity, string $organizationId, string $activityId): array
    {
        return $this->authoring->getActivity($identity, $organizationId, $activityId);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function createActivity(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->authoring->createActivity($identity, $organizationId, $input);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function updateActivity(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $input): array
    {
        return $this->authoring->updateActivity($identity, $organizationId, $activityId, $input);
    }
    /** @return array<string, mixed> */
    public function duplicateActivity(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $activityId,
        ?LocaleContext $locale = null,
    ): array {
        return $this->authoring->duplicateActivity($identity, $organizationId, $activityId, $locale);
    }
    /** @return list<array<string, mixed>> */
    public function listVersions(AuthenticatedIdentity $identity, string $organizationId, string $activityId): array
    {
        return $this->authoring->listVersions($identity, $organizationId, $activityId);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function startAttempt(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $input = []): array
    {
        return $this->attempts->startAttempt($identity, $organizationId, $activityId, $input);
    }
    /** @param array<string, mixed> $input @return array{saved: bool, revision: int, serverNow: string, remainingSeconds: ?int, quiz?: array<string,mixed>} */
    public function saveDraft(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        return $this->attempts->saveDraft($identity, $organizationId, $attemptId, $input);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function submitAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        return $this->grading->submitAttempt($identity, $organizationId, $attemptId, $input);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function reviewAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        return $this->grading->reviewAttempt($identity, $organizationId, $attemptId, $input);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function regradeAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input = []): array
    {
        return $this->grading->regradeAttempt($identity, $organizationId, $attemptId, $input);
    }
    /** @return array<string, mixed> */
    public function publishAttemptResults(
        AuthenticatedIdentity $identity,
        string $organizationId,
        string $attemptId,
        bool $publish = true,
        ?int $expectedRevision = null,
    ): array {
        return $this->grading->publishAttemptResults($identity, $organizationId, $attemptId, $publish, $expectedRevision);
    }
    /** @return array<string, mixed> */
    public function invalidateAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, string $reason = ''): array
    {
        return $this->grading->invalidateAttempt($identity, $organizationId, $attemptId, $reason);
    }
    /** @param array<string, mixed> $query @return array{items: list<array<string, mixed>>, offset:int, limit:int, nextOffset:?int} */
    public function listActivityAttempts(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $query = []): array
    {
        return $this->attempts->listActivityAttempts($identity, $organizationId, $activityId, $query);
    }
    /** @param array<string, mixed> $input @return array<string, mixed> */
    public function assignActivity(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $input): array
    {
        return $this->authoring->assignActivity($identity, $organizationId, $activityId, $input);
    }
    /**
     * @param list<string> $ids
     * @return array<string,true>
     */
    public function revocableAssignmentIds(AuthenticatedIdentity $identity, string $org, array $ids): array
    {
        return $this->revocation->allowedIds($identity, $org, $ids);
    }

    /** @return array{id:string,status:string,revokedAt:string} */
    public function revokeAssignment(AuthenticatedIdentity $identity, string $organizationId, string $assignmentId): array
    {
        return $this->revocation->revoke($identity, $organizationId, $assignmentId);
    }

    /** @param array<string, mixed> $query @return array{items:list<array<string,mixed>>} */
    public function listAssignments(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        return $this->authoring->listAssignments($identity, $organizationId, $query);
    }
    /** @return array<string, mixed> */
    public function getAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId): array
    {
        return $this->attempts->getAttempt($identity, $organizationId, $attemptId);
    }
    /** @param array<string, mixed> $query */
    public function listQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        return $this->questionBank->listQuestionBank($identity, $organizationId, $query);
    }
    /** @param array<string, mixed> $input */
    public function createQuestionBankItem(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->questionBank->createQuestionBankItem($identity, $organizationId, $input);
    }
    public function archiveQuestionBankItem(AuthenticatedIdentity $identity, string $organizationId, string $id, bool $restore = false): array
    {
        return $this->questionBank->archiveQuestionBankItem($identity, $organizationId, $id, $restore);
    }
    /** @param array<string, mixed> $input */
    public function importQuestionBank(AuthenticatedIdentity $identity, string $organizationId, array $input): array
    {
        return $this->questionBank->importQuestionBank($identity, $organizationId, $input);
    }
    /** @return array<string, mixed> */
    public function analytics(AuthenticatedIdentity $identity, string $organizationId, array $query = []): array
    {
        return $this->analytics->analytics($identity, $organizationId, $query);
    }
    /** @return array<string, mixed> */
    public function bootstrapTypingActivity(AuthenticatedIdentity $identity, string $organizationId): array
    {
        return $this->pluginCatalog->bootstrapTypingActivity($identity, $organizationId);
    }
    /** @return array<string, mixed> */
    public function bootstrapPluginActivity(AuthenticatedIdentity $identity, string $organizationId, string $pluginCode): array
    {
        return $this->pluginCatalog->bootstrapPluginActivity($identity, $organizationId, $pluginCode);
    }
}
