<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityEngineService;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityScopedAvailabilityTest extends ActivityEngineFixture
{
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
