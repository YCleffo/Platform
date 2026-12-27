<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Infrastructure\ActivityRetention;
use App\Core\Audit\Application\AuditService;
use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\DestructionEvidencePolicy;
use App\Core\Privacy\Application\ErasureCaseService;
use App\Core\Privacy\Application\ErasureCaseStateMachine;
use App\Core\Privacy\Application\ErasureExecutor;
use App\Core\Privacy\Application\ErasureRequestCompletionService;
use App\Core\Privacy\Application\ErasureRestoreJournal;
use App\Core\Privacy\Application\LawfulProcessingBasisContributorRegistry;
use App\Core\Privacy\Application\LawfulProcessingBasisResolver;
use App\Core\Privacy\Application\LegalDestructionPackageService;
use App\Core\Privacy\Application\LegalHoldService;
use App\Core\Privacy\Application\PersonalDataErasureHandlerRegistry;
use App\Core\Privacy\Application\PrivacyDeadlinePolicy;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionCandidateContributorRegistry;
use App\Core\Privacy\Application\RetentionDecisionService;
use App\Core\Privacy\Application\RetentionDependencyContributorRegistry;
use App\Core\Privacy\Application\RetentionEvaluator;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Application\SubjectLifecycle;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Core\Time\Application\ClockInterface;
use App\Education\Application\HomeworkActivityService;
use App\Education\Infrastructure\RetentionCandidateContributor;
use App\Notifications\Application\NotificationPrivacy;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityErasureOrderTest extends ActivityEngineFixture
{
    public function testHomeworkReferencesAreReleasedBeforeAttemptsInSingleItemBatchesAndOnRestore(): void
    {
        $assignment = $this->publish(['type' => 'typing', 'activityConfig' => ['timeLimitSeconds' => 15, 'language' => 'en']]);
        $attempt = $this->container->get(HomeworkActivityService::class)->start($this->learner['scope'], $assignment['id']);
        $id = $attempt['attempt']['id'];
        $this->education->write('student_finish_attempt', $this->learner['scope'], ['typed' => 'sample', 'elapsedSeconds' => 15], $id);
        $this->submit($assignment['id']);
        $person = $this->learner['personId'];
        $actor = $this->teacherIdentity();
        $installation = $this->id();
        $this->db->createCommand(
            "UPDATE core.accounts SET archived_at=now()-interval '1 day', status='archived' WHERE person_id=:person",
            [':person' => $person],
        )->execute();

        // Synthetic policy for these two resources only. Place attempts first in the original plan.
        $policies = new RetentionPolicyRegistry([
            new RetentionPolicyDefinition('test.activity', 'account_archived', null, 'delete', durationUnit: 'event_only'),
        ]);
        $purposes = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition('test.activity', 'consent', true, false, ['education', 'activity'], ['person'], 'test.activity', 'operator'),
        ], $this->container->get(DataCategoryRegistry::class), $policies);
        $activity = new ActivityRetention($this->db, $purposes, $policies);
        $education = new RetentionCandidateContributor(
            $this->db,
            $purposes,
            $policies,
            $this->container->get(NotificationPrivacy::class),
            $this->container->get(SubjectLifecycle::class),
        );
        $candidates = new RetentionCandidateContributorRegistry([$activity, $education]);
        $clock = $this->container->get(ClockInterface::class);
        $holds = $this->container->get(LegalHoldService::class);
        $audit = $this->container->get(AuditService::class);
        $decisions = new RetentionDecisionService($this->db, new RetentionEvaluator(
            $purposes,
            $policies,
            $this->container->get(PrivacyDeadlinePolicy::class),
            $holds,
            new LawfulProcessingBasisResolver($purposes, new LawfulProcessingBasisContributorRegistry(), $this->db),
            new RetentionDependencyContributorRegistry(),
            $clock,
        ), $clock, $audit);
        $handlers = $this->container->get(PersonalDataErasureHandlerRegistry::class);
        $cases = new ErasureCaseService($this->db, $clock, $candidates, $purposes, $decisions, $handlers, $audit);
        $policy = $this->container->get(DestructionEvidencePolicy::class);
        $executor = new ErasureExecutor(
            $this->db,
            $clock,
            $candidates,
            $purposes,
            $decisions,
            $handlers,
            $policy,
            new ErasureCaseStateMachine(),
            $audit,
            $this->container->get(ErasureRequestCompletionService::class),
            new LegalDestructionPackageService(
                $this->db,
                $purposes,
                ['name' => 'Test', 'address' => 'Test'],
                ['informationSystemName' => 'Core', 'informationSystemCode' => 'core', 'destructionMethod' => 'transactional_delete'],
            ),
        );
        $journal = new ErasureRestoreJournal($this->db, $policy, $executor, $holds);
        $blocked = $this->db->beginTransaction();
        try {
            $holds->create($actor, $person, 'resource', null, 'education.workspace', $person, 'review');
            $case = $cases->create($actor, $person, 'verified_erasure');
            $result = $executor->executeBatch($actor, $case);
            self::assertSame(2, $result['blocked']);
            self::assertSame(0, $result['failed']);
            self::assertSame([$person], $education->resourceIds($person));
            self::assertSame([$person], $activity->resourceIds($person));
        } finally {
            $blocked->rollBack();
        }
        $snapshot = $this->db->beginTransaction();
        try {
            $case = $cases->create($actor, $person, 'verified_erasure');
            $first = $executor->executeBatch($actor, $case, 1);
            self::assertSame(1, $first['completed']);
            self::assertSame(0, $first['failed']);
            self::assertSame([], $education->resourceIds($person));
            self::assertSame([$person], $activity->resourceIds($person));
            self::assertSame('completed', $executor->executeBatch($actor, $case, 1)['status']);
            self::assertSame([], $activity->resourceIds($person));
            $sealed = $journal->export($installation);
            self::assertSame(['education.workspace', 'activity.attempts'], array_column($journal->verify($installation, $sealed), 'resource_type'));
        } finally {
            $snapshot->rollBack();
        }
        self::assertSame([$person], $education->resourceIds($person));
        self::assertSame([$person], $activity->resourceIds($person));
        $dependency = $this->db->beginTransaction();
        try {
            $holds->create($actor, $person, 'resource', null, 'education.workspace', $person, 'review');
            $result = $journal->replay($installation, $actor, $sealed);
            self::assertSame(['blocked_by_legal_hold', 'blocked_by_dependency'], array_column($result->unresolved, 'reason'));
            self::assertSame(0, $result->replayed);
            self::assertSame([$person], $activity->resourceIds($person));
        } finally {
            $dependency->rollBack();
        }
        $heldSnapshot = $this->db->beginTransaction();
        try {
            $hold = $holds->create($actor, $person, 'resource', null, 'activity.attempts', $person, 'review');
            $held = $journal->replay($installation, $actor, $sealed);
            self::assertSame(['blocked_by_legal_hold'], array_column($held->unresolved, 'reason'));
            self::assertSame(1, $held->replayed);
            self::assertSame([$person], $activity->resourceIds($person));
            self::assertNotSame('completed', $this->db->createCommand(
                'SELECT status FROM core.privacy_erasure_cases WHERE id=:id',
                [':id' => $case],
            )->queryScalar());
            $holds->release($actor, $hold, 'review_complete');
            self::assertSame(1, $journal->replay($installation, $actor, $sealed)->replayed);
        } finally {
            $heldSnapshot->rollBack();
        }
        $restore = $journal->replay($installation, $actor, $sealed);
        self::assertSame([], $restore->unresolved);
        self::assertSame(2, $restore->replayed);
        self::assertSame([], $activity->resourceIds($person));
        self::assertSame(0, $journal->replay($installation, $actor, $sealed)->replayed);
    }
}
