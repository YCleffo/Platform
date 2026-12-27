<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityAttemptRows;
use App\Activity\Application\ActivityEngineService;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityScopedAvailabilityTest extends ActivityEngineFixture
{
    public function testSchedulerUsesLockedParticipantAndDoesNotLetDeniedAttemptsBlockTheNextBatch(): void
    {
        $rows = $this->container->get(ActivityAttemptRows::class);
        $org = $this->teacher->organizationId;
        $denied = $this->startActivity()['attempt']['id'];
        $allowed = $this->startActivity(scope: $this->peer['scope'])['attempt']['id'];
        $transaction = $this->db->beginTransaction();
        try {
            $this->db->createCommand(
                "UPDATE activity.attempts
                 SET expires_at=now() - CASE WHEN id=:denied THEN interval '2 hours' ELSE interval '1 hour' END
                 WHERE id IN (:denied, :allowed)",
                [':denied' => $denied, ':allowed' => $allowed],
            )->execute();
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (code,enabled,rollout_percent,config) VALUES
                 ('module.activity',false,0,CAST(:module AS jsonb)), ('activity.platform-typing',true,0,CAST(:plugin AS jsonb))",
                [
                    ':module' => json_encode([
                        'organizations' => [$org => true],
                        'users' => [$this->learner['identity']->accountId => false],
                    ], JSON_THROW_ON_ERROR),
                    ':plugin' => json_encode([
                        'organizations' => [$org => false],
                        'users' => [$this->peer['identity']->accountId => true],
                    ], JSON_THROW_ON_ERROR),
                ],
            )->execute();
            self::assertSame(0, $rows->processDue(1));
            self::assertNull($this->savedAttempt($denied)['expiry_retry_at']);
            $this->db->createCommand("UPDATE core.feature_flags SET enabled=true WHERE code='module.activity'")->execute();
            self::assertSame(0, $rows->processDue(1));
            self::assertNotNull($this->savedAttempt($denied)['expiry_retry_at']);
            self::assertSame('IN_PROGRESS', $this->savedAttempt($denied)['state']);
            self::assertSame(1, $rows->processDue(1));
            self::assertSame('EXPIRED', $this->savedAttempt($allowed)['state']);
            self::assertSame(0, $rows->processDue(1));

            // Older attempts can lack an account. A per-account grant cannot be inferred.
            $this->db->createCommand(
                'UPDATE activity.attempts SET participant_account_id=NULL, expiry_retry_at=NULL WHERE id=:id',
                [':id' => $denied],
            )->execute();
            self::assertSame(0, $rows->processDue(1));
            self::assertSame('IN_PROGRESS', $this->savedAttempt($denied)['state']);
        } finally {
            $transaction->rollBack();
        }
    }

    public function testSubscriptionAndAssignmentVisibilityUseRecipientEvenWithoutHttpRequest(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $access = $this->container->get(ActivityAccess::class);
        $org = $this->teacher->organizationId;
        $item = $engine->createActivity($this->teacherIdentity(), $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Scoped practice', 'publish' => true,
        ]);
        $assignment = $engine->assignActivity($this->teacherIdentity(), $org, $item['id'], [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $learner = $this->learner['identity'];
        $teacher = $this->teacherIdentity();
        $visible = fn() => $access->visibleAssignments($learner->accountId, $learner->personId, $org, [$assignment['id']]);
        self::assertSame([$assignment['id']], $visible());
        $transaction = $this->db->beginTransaction();
        try {
            foreach (['activity.platform-typing', 'module.activity'] as $key) {
                $this->db->createCommand(
                    'INSERT INTO core.feature_flags (code,enabled,rollout_percent,config) VALUES (:code,true,0,CAST(:config AS jsonb))',
                    [':code' => $key, ':config' => json_encode(['organizations' => [$org => true], 'users' => [$learner->accountId => false]], JSON_THROW_ON_ERROR)],
                )->execute();
                self::assertSame([], $visible());
                self::assertFalse($access->canSubscribe($learner->accountId, $org, $learner->personId, $item['id']));
                self::assertTrue($access->canSubscribe($teacher->accountId, $org, $teacher->personId, $item['id']));
                $this->db->createCommand('DELETE FROM core.feature_flags WHERE code=:code', [':code' => $key])->execute();
            }
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (module_id,code,enabled,rollout_percent,config)
                 SELECT id,'activity.platform-typing',true,100,'{}' FROM core.modules WHERE code='activity'",
            )->execute();
            $this->db->createCommand(
                "INSERT INTO core.feature_flags (code,enabled,rollout_percent,config)
                 VALUES ('module.activity',true,0,CAST(:config AS jsonb))",
                [':config' => json_encode(['organizations' => [$org => true]], JSON_THROW_ON_ERROR)],
            )->execute();
            self::assertSame([$assignment['id']], $visible());
        } finally {
            $transaction->rollBack();
        }
    }
}
