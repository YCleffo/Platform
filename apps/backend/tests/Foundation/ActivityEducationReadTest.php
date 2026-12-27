<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Education\Application\ActivityResultView;
use App\Education\Application\EducationStore;

require_once __DIR__ . '/ActivityEngineFixture.php';

final class ActivityEducationReadTest extends ActivityEngineFixture
{
    public function testAttemptProjectionSeparatesOrganizationsPublicationAndAvailability(): void
    {
        $results = $this->container->get(ActivityResultView::class);
        $org = $this->teacher->organizationId;
        $id = $this->finishTyping(25)['attemptId'];
        self::assertNull($results->forAttempt($this->organization(), $id));
        self::assertNull($results->forAttempt($org, $this->id()));
        $published = $results->forAttempt($org, $id, true);
        self::assertTrue($published['resultsPublished']);
        self::assertEquals(20, $published['wpm']);
        $this->db->createCommand(
            'UPDATE activity.attempts SET results_published_at=NULL WHERE id=CAST(:id AS uuid)',
            [':id' => $id],
        )->execute();
        self::assertNull($results->forAttempt($org, $id, true));
        self::assertFalse($results->forAttempt($org, $id)['resultsPublished']);
        $this->assertActivityError(403, 'access_denied', fn() => $this->container->get(ActivityEngineService::class)->setModule($this->teacherIdentity(), $org, 'platform-typing', ['enabled' => false]));
        $this->grantModuleManagement();
        $this->container->get(ActivityEngineService::class)->setModule($this->teacherIdentity(), $org, 'platform-typing', ['enabled' => false]);
        self::assertNull($results->forAttempt($org, $id));
    }

    public function testTypingAndAttemptPagesFilterBeforeOffsetAndUseStableTieBreakers(): void
    {
        $scope = $this->learner['scope'];
        $peer = $this->peer['scope'];
        $store = $this->container->get(EducationStore::class);
        $best = $this->finishTyping(25)['attemptId'];
        $other = $this->finishTyping(35, scope: $peer)['attemptId'];
        // A real start uses clock_timestamp(), whereas now() is fixed when the fixture
        // transaction begins. Offset all ties from the source row, regardless of setup time.
        $this->db->createCommand(
            "INSERT INTO activity.attempts (organization_id, activity_id, version_id, participant_person_id, participant_account_id,
                        state, started_at, submitted_at, evaluated_at, results_published_at, evaluation)
             SELECT organization_id, activity_id, version_id, participant_person_id, participant_account_id,
                    'EVALUATED', started_at+interval '1 second', submitted_at+interval '1 second',
                    evaluated_at+interval '1 second', results_published_at+interval '1 second',
                    jsonb_build_object('metrics',jsonb_build_object('wpm',1,'accuracy',50))
             FROM activity.attempts CROSS JOIN generate_series(1,52)
             WHERE id=CAST(:id AS uuid)",
            [':id' => $best],
        )->execute();
        $first = $store->studentTypingResults($scope, 0);
        $second = $store->studentTypingResults($scope, 50);
        self::assertCount(51, $first);
        self::assertCount(3, $second);
        self::assertSame($first[50], $second[0]);
        self::assertSame($best, $second[2]['attemptId']);
        self::assertSame($best, $store->bestTyping($scope)['attemptId']);
        self::assertSame($other, $store->bestTyping($peer)['attemptId']);
        $ids = array_column($first, 'attemptId');
        $ordered = $ids;
        rsort($ordered);
        self::assertSame($ordered, $ids);
        self::assertNotContains($other, $ids);
        self::assertSame($ids, array_column($store->studentAttempts($scope, 0), 'id'));
        self::assertSame(array_column($second, 'attemptId'), array_column($store->studentAttempts($scope, 50, publishedOnly: true), 'id'));
        self::assertSame([], $store->studentAttempts($scope, 0, runningOnly: true));
        self::assertSame([], $store->studentTypingResults($scope, 53));
        $this->assertActivityError(403, 'access_denied', fn() => $this->container->get(ActivityEngineService::class)->setModule($this->teacherIdentity(), $scope->organizationId, 'platform-typing', ['enabled' => false]));
        $this->grantModuleManagement();
        $this->container->get(ActivityEngineService::class)->setModule($this->teacherIdentity(), $scope->organizationId, 'platform-typing', ['enabled' => false]);
        self::assertSame([], $store->studentTypingResults($scope, 0));
        self::assertNull($store->bestTyping($scope));
        self::assertSame([], $store->studentAttempts($scope, 0));
    }
}
