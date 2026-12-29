<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Api\ActivityFeedback;
use App\Activity\Application\ActivityAccess;
use App\Activity\Application\ActivityDomainPolicyInterface;
use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\DefaultActivityDomainPolicy;
use App\Core\Client\Application\ClientContextResolver;
use App\Education\Application\Scope;
use App\Tests\Support\OpenApiResponse;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;
use Yiisoft\Db\Driver\Pdo\PdoConnectionInterface;

require_once __DIR__ . '/ActivityEngineFixture.php';

/** Built-in catalogue entries belong to the organization, not to the person who opened them first. */
final class ActivityBuiltInTest extends ActivityEngineFixture
{
    public function testSubmissionNotifiesTheAssignerInsteadOfTheActivityAuthor(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $activity = $engine->createActivity($this->teacherIdentity($this->colleague), $org, [
            'pluginCode' => 'platform-typing', 'title' => 'Shared practice', 'publish' => true,
        ]);
        $assigned = $engine->assignActivity($this->teacherIdentity(), $org, $activity['id'], [
            'targetType' => 'student', 'targetId' => $this->learner['id'],
        ]);
        $identity = $this->learner['identity'];
        $start = $engine->startAttempt($identity, $org, $activity['id'], ['assignmentId' => $assigned['id']]);
        $engine->submitAttempt($identity, $org, $start['id'], [
            'revision' => $start['revision'],
            'submission' => ['typedText' => mb_substr($start['exercise']['promptText'], 0, 20), 'elapsedSeconds' => 15],
        ]);
        self::assertSame([$this->teacher->personId], $this->db->createCommand(
            'SELECT person_id::text FROM notifications.items WHERE event_key = :key',
            [':key' => 'activity:submitted:' . $start['id']],
        )->queryColumn());
        $details = json_decode((string) $this->db->createCommand(
            'SELECT payload::text FROM notifications.items WHERE event_key = :key',
            [':key' => 'activity:submitted:' . $start['id']],
        )->queryScalar(), true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($details);
        self::assertEqualsCanonicalizing(['score', 'maxScore'], array_keys($details));
        self::assertSame((float) $this->savedAttempt($start['id'])['raw_score'], (float) $details['score']);
        $access = $this->container->get(ActivityAccess::class);
        $ids = [$start['id']];
        self::assertSame($ids, $access->visibleAttemptNotices($this->teacherIdentity(), $org, [], $ids)['activity_submitted']);
        self::assertSame([], $access->visibleAttemptNotices($this->teacherIdentity($this->colleague), $org, [], $ids)['activity_submitted']);
    }

    public function testOpeningABuiltInActivityFirstGivesNoAccessToAttemptsOfTheOrganization(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $opener = $this->teacherIdentity($this->colleague);
        $activityId = $engine->bootstrapTypingActivity($opener, $org)['id'];
        self::assertSame(['author_person_id' => null, 'author_account_id' => null], $this->authors($activityId));

        $practice = $this->finishTyping();
        $attempt = $this->savedAttempt($practice['attemptId']);
        self::assertSame($activityId, $attempt['activity_id']);
        self::assertNull($attempt['assignment_id']);

        self::assertSame([], $engine->listActivityAttempts($opener, $org, $activityId)['items']);
        $this->assertActivityError(403, 'attempt_forbidden', fn() => $engine->getAttempt($opener, $org, $attempt['id']));
        $review = ['revision' => (int) $attempt['revision'], 'rawScore' => 1];
        $this->assertActivityError(403, 'attempt_forbidden', fn() => $engine->reviewAttempt($opener, $org, $attempt['id'], $review));

        $teacher = $this->teacherIdentity();
        self::assertSame([$attempt['id']], array_column($engine->listActivityAttempts($teacher, $org, $activityId)['items'], 'id'));
        self::assertSame($attempt['id'], $engine->getAttempt($teacher, $org, $attempt['id'])['id']);
    }

    public function testOrganizationTrashSeparatesBuiltInsFromPublishedAuthoredActivities(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $org = $this->teacher->organizationId;
        $this->grantAdministrator($this->teacher);
        $admin = $this->teacherIdentity();
        $builtIn = $engine->bootstrapTypingActivity($admin, $org);
        $authored = $engine->createActivity($admin, $org, [
            'pluginCode' => 'platform-typing', 'title' => 'My published typing',
            'visibility' => 'organization', 'publish' => true,
        ]);
        $trash->moveToTrash($admin, $org, 'activity.definition', $builtIn['id']);
        $trash->moveToTrash($admin, $org, 'activity.definition', $authored['id']);

        self::assertSame(1, $trash->emptyTrash($admin, $org)['purgedCount']);
        self::assertSame([$builtIn['id']], array_column($trash->listTrash($admin, $org)['items'], 'entityId'));
    }

    public function testLocalizedCatalogUsesTheSameTextForFilteringAndWorkspaceWithoutChangingAuthoredContent(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $search = $this->container->get(WorkspaceSearchService::class);
        $org = $this->teacher->organizationId;
        $teacher = $this->teacherIdentity();
        $builtIn = $engine->bootstrapTypingActivity($teacher, $org);
        $description = $builtIn['description'];
        $authored = $engine->createActivity($teacher, $org, [
            'pluginCode' => 'platform-typing', 'publish' => true,
            'title' => 'Practice 101', 'description' => $description,
        ]);
        foreach ([
            'ru-RU' => ['точность печати', 'копия'],
            'en-US' => ['typing accuracy', 'copy'],
        ] as $tag => [$term, $suffix]) {
            $locale = $this->container->get(ClientContextResolver::class)
                ->resolve(new ServerRequest(headers: ['X-Client-Locale' => $tag]))->locale;
            $catalog = $engine->listActivities($teacher, $org, [], $locale);
            OpenApiResponse::assertComponent('activity.yaml', 'ActivityList', $catalog);
            OpenApiResponse::assertComponent('activity.yaml', 'ActivityItem', $builtIn);
            $items = array_column($catalog['items'], null, 'id');
            self::assertStringContainsString($term, $items[$builtIn['id']]['description']);
            self::assertSame($description, $items[$authored['id']]['description']);
            $filtered = $engine->listActivities($teacher, $org, ['q' => $term, 'limit' => 1], $locale);
            self::assertSame([$builtIn['id']], array_column($filtered['items'], 'id'));
            $hits = $search->search($teacher, $org, ['q' => $term, 'category' => 'activities'], $locale);
            self::assertSame($items[$builtIn['id']]['description'], array_column($hits['items'], 'snippet', 'entityId')[$builtIn['id']]);
            $copy = $engine->duplicateActivity($teacher, $org, $authored['id'], $locale);
            self::assertSame("Practice 101 ($suffix)", $copy['title']);
            self::assertSame($description, $copy['description']);
            $copyOfDefault = $engine->duplicateActivity($teacher, $org, $builtIn['id'], $locale);
            self::assertSame($items[$builtIn['id']]['description'], $copyOfDefault['description']);
            OpenApiResponse::assertComponent('activity.yaml', 'ActivityItem', $copyOfDefault);
        }

        self::assertSame($description, $engine->getActivity($teacher, $org, $builtIn['id'])['description']);
        $this->grantAdministrator($this->teacher);
        $engine->updateActivity($teacher, $org, $builtIn['id'], ['description' => 'Custom instructions', 'publish' => true]);
        $updated = array_column($engine->listActivities($teacher, $org)['items'], null, 'id');
        self::assertSame('Custom instructions', $updated[$builtIn['id']]['description']);
    }

    public function testFeedbackUsesTheRequestLocaleAndLeavesAuthoredAndUnmeasuredResultsIntact(): void
    {
        $messages = $this->container->get(ActivityFeedback::class);
        $resolver = $this->container->get(ClientContextResolver::class);
        $ru = $resolver->resolve(new ServerRequest(headers: ['X-Client-Locale' => 'ru-RU']))->locale;
        $en = $resolver->resolve(new ServerRequest(headers: ['X-Client-Locale' => 'en-US']))->locale;
        $evaluation = [
            'feedback' => 'Stored text', 'rawScore' => 1.5, 'maxScore' => 2, 'percentage' => 75,
            'metrics' => ['speedMeasured' => true, 'accuracy' => 96.5, 'wpm' => 20, 'cpm' => 100],
        ];
        self::assertSame('Набрано баллов: 1,5 из 2 (75%).', $messages->message('platform-assessment', $evaluation, null, $ru));
        self::assertSame('Scored 1.5 / 2 (75%).', $messages->message('platform-assessment', $evaluation, null, $en));
        self::assertSame('Stored text', $messages->message('platform-assessment', $evaluation, 'Stored text', $ru));
        self::assertSame('Stored text', $messages->message('custom', $evaluation, null, $ru));
        self::assertSame('', $messages->message('platform-cps', ['feedback' => ''], null, $ru));
        self::assertSame('Скорость: 20 слов/мин (100 знаков/мин). Точность: 96,5%.', $messages->message('platform-typing', $evaluation, null, $ru));
        $evaluation['passed'] = true;
        self::assertSame('Target met: 20 WPM (100 CPM) at 96.5% accuracy.', $messages->message('platform-typing', $evaluation, null, $en));
        $evaluation['metrics']['speedMeasured'] = false;
        self::assertSame('Скорость не измерена. Точность: 96,5%.', $messages->message('platform-typing', $evaluation, null, $ru));
        self::assertSame('Speed not measured. Accuracy: 96.5%.', $messages->message('platform-typing', $evaluation, null, $en));
    }

    public function testOnlyAnAdministratorManagesABuiltInActivity(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $org = $this->teacher->organizationId;
        $opener = $this->teacherIdentity();
        $activity = $engine->bootstrapPluginActivity($opener, $org, 'platform-logic');
        $update = ['title' => 'Mine', 'publish' => true];
        $this->assertActivityError(403, 'activity_forbidden', fn() => $engine->updateActivity($opener, $org, $activity['id'], $update));
        $this->assertActivityError(403, 'access_denied', fn() => $trash->moveToTrash($opener, $org, 'activity.definition', $activity['id']));
        $copy = $engine->duplicateActivity($opener, $org, $activity['id']);
        self::assertSame($opener->personId, $this->authors($copy['id'])['author_person_id']);

        $this->grantAdministrator($this->teacher);
        self::assertSame('Mine', $engine->updateActivity($opener, $org, $activity['id'], $update)['title']);
        self::assertNull($this->authors($activity['id'])['author_person_id']);
    }

    public function testModuleManagementDoesNotGrantAccessToOtherAuthorsWork(): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $manager = $this->teacherIdentity();
        $activity = $engine->createActivity($this->teacherIdentity($this->colleague), $org, [
            'pluginCode' => 'platform-logic', 'title' => 'Practice', 'publish' => true,
        ]);
        $role = $this->grantModuleManagement();
        self::assertTrue($engine->listModules($manager, $org)['canManage']);
        $edit = fn() => $engine->updateActivity($manager, $org, $activity['id'], ['title' => 'New', 'publish' => true]);
        $this->assertActivityError(403, 'activity_forbidden', $edit);

        // A custom permission outside the Core catalog cannot confer an administrator role.
        $this->db->createCommand(
            "WITH extra AS (
                INSERT INTO core.permissions(code, name) VALUES ('organizations.manage', 'Custom') RETURNING id
            )
            INSERT INTO core.role_permissions(role_id, permission_id) SELECT CAST(:role AS uuid), id FROM extra",
            [':role' => $role],
        )->execute();
        $this->assertActivityError(403, 'activity_forbidden', $edit);
        $this->grantAdministrator($this->teacher);
        self::assertSame('New', $edit()['title']);
    }

    /** @return iterable<string, array{bool}> */
    public static function policies(): iterable
    {
        yield 'Core' => [false];
        yield 'Education' => [true];
    }

    #[DataProvider('policies')]
    public function testAuthorsAndAssignersNeverReviewTheirOwnAttempt(bool $education): void
    {
        $engine = $this->container->get(ActivityEngineService::class);
        $org = $this->teacher->organizationId;
        $teacher = $this->teacherIdentity();
        $assigned = $engine->assignActivity(
            $teacher,
            $org,
            $engine->bootstrapTypingActivity($teacher, $org)['id'],
            ['targetType' => 'person', 'targetId' => $this->learner['personId']],
        );
        $policy = $education
            ? $this->container->get(ActivityDomainPolicyInterface::class)
            : $this->withClock(DefaultActivityDomainPolicy::class);
        self::assertSame($education, $policy::class !== DefaultActivityDomainPolicy::class);
        $review = fn(Scope $viewer, string $participant, ?string $assignment, ?string $author): bool => $policy
            ->canReviewParticipantAttempt($this->teacherIdentity($viewer), $org, $participant, $assignment, $author);
        $learner = $this->learner['personId'];

        self::assertTrue($review($this->colleague, $learner, null, $this->colleague->personId));
        self::assertFalse($review($this->colleague, $this->colleague->personId, null, $this->colleague->personId));
        self::assertFalse($review($this->teacher, $this->teacher->personId, $assigned['id'], $this->teacher->personId));
        self::assertTrue($review($this->teacher, $learner, $assigned['id'], null));
        self::assertFalse($review($this->colleague, $learner, $assigned['id'], null));
        self::assertFalse($review($this->colleague, $learner, null, null));

        $this->grantAdministrator($this->colleague);
        self::assertTrue($review($this->colleague, $learner, null, null));
    }

    public function testExistingBootstrapEntriesLoseTheirAccidentalAuthor(): void
    {
        $typing = '{"mode":"words","submode":"time","timeLimitSeconds":60,"wordCount":30,"difficulty":1,"targetWpm":0,"minAccuracy":85,'
            . '"language":"en","punctuation":false,"numbers":false,"customText":"","revealAnswersPolicy":"immediate"}';
        $logic = '{"rounds":8,"difficulty":1,"language":"en","minAccuracy":70,"revealAnswersPolicy":"immediate"}';
        $catalogTyping = ['platform-typing', 'Typing Arena', 'Universal Monkeytype-grade touch typing trainer', '["typing","platform-typing"]', $typing, 60, 85];
        $homeworkTyping = ['platform-typing', 'Typing Arena', 'Canonical Typing Arena 4.0 activity', '[]', $typing, 60, 65];
        $catalogLogic = ['platform-logic', 'Logic & Patterns Lab', 'Canonical Logic & Patterns Lab activity', '["logic","platform-logic"]', $logic, null, 70];
        $repaired = array_map($this->authoredEntry(...), [$catalogTyping, $homeworkTyping, $catalogLogic]);
        $closed = $this->authoredEntry($catalogTyping);
        $this->db->createCommand("UPDATE activity.items SET status='CLOSED' WHERE id=CAST(:id AS uuid)", [':id' => $closed])->execute();
        $repaired[] = $closed;

        $kept = [
            'title' => $this->authoredEntry(array_replace($catalogTyping, [1 => 'My typing'])),
            'description' => $this->authoredEntry(array_replace($catalogTyping, [2 => 'For my group'])),
            'tags' => $this->authoredEntry(array_replace($catalogTyping, [3 => '["mine"]'])),
            'config' => $this->authoredEntry(array_replace($catalogTyping, [4 => str_replace('"wordCount":30', '"wordCount":40', $typing)])),
            'limit' => $this->authoredEntry(array_replace($catalogTyping, [5 => 30])),
            'passing' => $this->authoredEntry(array_replace($catalogTyping, [6 => 90])),
            'visibility' => $this->authoredEntry($catalogTyping, 'organization'),
            'edited' => $this->authoredEntry($catalogTyping),
        ];
        $this->db->createCommand(
            "INSERT INTO activity.versions(activity_id,version_number,title) VALUES(CAST(:id AS uuid),2,'Typing Arena')",
            [':id' => $kept['edited']],
        )->execute();

        $this->applyBuiltInMigration();
        $this->applyBuiltInMigration();

        foreach ($repaired as $id) {
            self::assertSame(['author_person_id' => null, 'author_account_id' => null], $this->authors($id));
        }
        $author = ['author_person_id' => $this->teacher->personId, 'author_account_id' => $this->teacher->accountId];
        foreach ($kept as $difference => $id) {
            self::assertSame($author, $this->authors($id), $difference);
        }
    }

    /** @return array<string,mixed> */
    private function authors(string $activity): array
    {
        $row = $this->db->createCommand(
            'SELECT author_person_id::text, author_account_id::text FROM activity.items WHERE id=CAST(:id AS uuid)',
            [':id' => $activity],
        )->queryOne();
        self::assertIsArray($row);
        return $row;
    }

    private function grantAdministrator(Scope $scope): void
    {
        $this->db->createCommand(
            "INSERT INTO core.account_roles(account_id,role_id) SELECT CAST(:id AS uuid),id FROM core.roles WHERE code='core.admin'",
            [':id' => $scope->accountId],
        )->execute();
    }

    /** Reproduces the rows written before built-in entries lost their author. */
    private function authoredEntry(array $entry, string $visibility = 'public_catalog'): string
    {
        [$code, $title, $description, $tags, $config, $limit, $passing] = $entry;
        $id = $this->id();
        $author = [':person' => $this->teacher->personId];
        $this->db->createCommand(
            "INSERT INTO activity.items(id,organization_id,plugin_code,author_person_id,author_account_id,title,description,status,visibility,tags)
             VALUES(CAST(:id AS uuid),CAST(:org AS uuid),:code,CAST(:person AS uuid),CAST(:account AS uuid),:title,:description,'PUBLISHED',:visibility,CAST(:tags AS jsonb))",
            [':id' => $id, ':org' => $this->teacher->organizationId, ':code' => $code, ':account' => $this->teacher->accountId,
                ':title' => $title, ':description' => $description, ':visibility' => $visibility, ':tags' => $tags] + $author,
        )->execute();
        $this->db->createCommand(
            "WITH version AS (
                INSERT INTO activity.versions(activity_id,version_number,title,instructions,config,content,time_limit_seconds,max_attempts,
                    passing_score_percent,grading_policy,reveal_answers_policy,auto_publish_results,created_by_person_id)
                VALUES(CAST(:id AS uuid),1,:title,'',CAST(:config AS jsonb),'{}'::jsonb,:limit,0,:passing,'highest','immediate',true,CAST(:person AS uuid))
                RETURNING id
             ) UPDATE activity.items SET active_version_id=(SELECT id FROM version) WHERE id=CAST(:id AS uuid)",
            [':id' => $id, ':title' => $title, ':config' => $config, ':limit' => $limit, ':passing' => $passing] + $author,
        )->execute();
        return $id;
    }

    private function applyBuiltInMigration(): void
    {
        self::assertInstanceOf(PdoConnectionInterface::class, $this->db);
        $sql = file_get_contents(dirname(__DIR__, 2) . '/migrations/activity/008_built_in_activities.sql');
        self::assertIsString($sql);
        $this->db->getActivePdo()->exec($sql);
    }
}
