<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Activity\Application\ActivityEngineService;
use App\Activity\Application\ActivityPluginAvailability;
use App\Chat\Application\ChatService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Client\Application\ClientContextResolver;
use App\Core\Internationalization\Application\TranslationService;
use App\Core\Organization\Application\OrganizationRepository;
use App\Education\Application\ParentReadService;
use App\Media\Application\MediaProcessingQueue;
use App\Media\Infrastructure\MediaAssetPurger;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use App\Storage\Infrastructure\StorageCapacity;
use App\Workspace\Application\TrashProviderRegistry;
use App\Workspace\Application\TrashRestoreName;
use App\Workspace\Application\WorkspaceDashboardService;
use App\Workspace\Application\WorkspaceSearchService;
use App\Workspace\Application\WorkspaceTrashService;
use App\Workspace\Domain\WorkspaceAccess;
use HttpSoft\Message\ServerRequest;
use PHPUnit\Framework\Attributes\DataProvider;

require_once __DIR__ . '/HomeworkFixture.php';

final class WorkspaceProviderTest extends HomeworkFixture
{
    private WorkspaceDashboardService $dashboard;
    private WorkspaceSearchService $search;
    private string $org;

    protected function setUp(): void
    {
        parent::setUp();
        $this->db->createCommand(
            "UPDATE core.modules SET enabled=true,enabled_at=now(),disabled_at=NULL
             WHERE code IN ('workspace','activity','chat','notifications','device_management')",
        )->execute();
        $this->dashboard = $this->container->get(WorkspaceDashboardService::class);
        $this->search = $this->container->get(WorkspaceSearchService::class);
        $this->org = $this->teacher->organizationId;
    }

    private function teacherIdentity(?string $extraRole = null, string $locale = 'en-US'): AuthenticatedIdentity
    {
        $roles = ['education.teacher'];
        if ($extraRole !== null) {
            $roles[] = $extraRole;
            $this->db->createCommand(
                'INSERT INTO core.account_roles(account_id,role_id)
                 SELECT CAST(:account AS uuid),id FROM core.roles WHERE code=:role',
                [':account' => $this->teacher->accountId, ':role' => $extraRole],
            )->execute();
        }
        return new AuthenticatedIdentity($this->teacher->accountId, $this->teacher->personId, $this->id(), $roles, [], $locale, 'UTC');
    }

    private function denied(callable $action, int ...$statuses): void
    {
        try {
            $action();
            self::fail('The requested resource should be unavailable.');
        } catch (HttpError $error) {
            self::assertContains($error->status, $statuses);
        }
    }

    private function blockMembership(string $person): void
    {
        $count = $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks(subject_person_id,scope_type,resource_type,resource_id,
                 reason_code,created_by_account_id,started_at)
             SELECT person_id,'resource','core.organization_membership',id,'subject_request',CAST(:actor AS uuid),now()-interval '1 minute'
             FROM core.organization_memberships
             WHERE person_id=CAST(:person AS uuid) AND organization_id=CAST(:org AS uuid) AND status='active'",
            [':actor' => $this->teacher->accountId, ':person' => $person, ':org' => $this->org],
        )->execute();
        self::assertSame(1, $count);
    }

    public function testHomeworkTrashRestoresDraftsAndRejectsPublishedWork(): void
    {
        $teacher = $this->teacherIdentity();
        $draft = $this->draft();
        $published = $this->publish(['title' => 'Current assignment']);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $this->denied(fn() => $trash->moveToTrash($teacher, $this->org, 'education.homework', $published['id']), 409);
        $removed = $trash->moveToTrash($teacher, $this->org, 'education.homework', $draft['id']);
        $this->denied(fn() => $trash->moveToTrash($teacher, $this->org, 'education.homework', $draft['id']), 409);
        $this->rejection(404, fn() => $this->homework->write('publish', $this->teacher, ['version' => $draft['version']], $draft['id']));
        $trash->restore($teacher, $this->org, $removed['id']);
        self::assertSame(1, (int) $this->db->createCommand(
            'SELECT count(*) FROM education.homework_assignments WHERE id = CAST(:id AS uuid) AND deleted_at IS NULL',
            [':id' => $draft['id']],
        )->queryScalar());
    }

    public function testTrashedHomeworkKeepsHistoryButRevokesDirectReadAndReplayUntilRestored(): void
    {
        $teacher = $this->teacherIdentity();
        $assignment = $this->publish();
        $id = $assignment['id'];
        $work = $this->answer($id)['submission'];
        $input = ['version' => $work['version'], 'idempotencyKey' => $this->id()];
        $submit = fn() => $this->homework->write('submit', $this->learner['scope'], $input, $id);
        $saved = $submit();
        $closed = $this->homework->write('close', $this->teacher, ['version' => $assignment['version']], $id)['assignment'];
        $this->homework->write('archive', $this->teacher, ['version' => $closed['version']], $id);
        $this->sameResponse($saved, $submit());
        $trash = $this->container->get(WorkspaceTrashService::class);
        $removed = $trash->moveToTrash($teacher, $this->org, 'education.homework', $id);
        $this->rejection(404, $submit);
        $this->rejection(404, fn() => $this->detail($id));
        $this->rejection(404, fn() => $this->homework->read('teacher_submission_detail', $this->teacher, [], $work['id']));
        $trash->restore($teacher, $this->org, $removed['id']);
        $this->sameResponse($saved, $submit());
        self::assertCount(1, $this->detail($id)['submission']['versions']);
    }

    public function testTeacherDashboardExcludesOnlyTheRestrictedRecipientsPendingAnswer(): void
    {
        $id = $this->publish()['id'];
        $this->answer($id);
        $this->submit($id);
        $this->answer($id, 'Another answer', $this->peer['scope']);
        $visible = $this->submit($id, $this->peer['scope'])['submission']['id'];
        $pending = function (): array {
            $dashboard = $this->dashboard->getDashboard($this->teacherIdentity(), $this->org);
            $widgets = array_column($dashboard['widgets'], 'data', 'id');
            return array_column($widgets['education.overview']['pendingReviews'], 'submissionId');
        };
        self::assertCount(2, $pending());
        $this->db->createCommand(
            "INSERT INTO core.privacy_processing_blocks
            (subject_person_id,scope_type,resource_type,resource_id,reason_code,created_by_account_id,started_at)
            VALUES(:person::uuid,'resource','education.homework',:id::uuid,'subject_request',:actor::uuid,now()-interval '1 minute')",
            [':person' => $this->learner['personId'], ':id' => $id, ':actor' => $this->teacher->accountId],
        )->execute();
        self::assertSame([$visible], $pending());
    }

    public static function restoredNames(): iterable
    {
        yield 'activity' => ['activity.definition', 'Unit 1.2', 'title', 'Unit 1.2 (restored 2)'];
        yield 'homework' => ['education.homework', 'Unit 1.2', 'title', 'Unit 1.2 (restored)'];
        yield 'second homework collision' => ['education.homework', 'Lesson', 'title', 'Lesson (restored 2)'];
        yield 'long homework' => ['education.homework', str_repeat('Я', 160), 'title', str_repeat('Я', 149) . ' (restored)'];
        yield 'media' => ['media.asset', 'photo.test.png', 'originalName', 'photo.test (restored 2).png'];
        yield 'long filename' => ['media.asset', str_repeat('Я', 251) . '.png', 'originalName', str_repeat('Я', 240) . ' (restored).png'];
        yield 'ru activity' => ['activity.definition', 'Unit 1.2', 'title', 'Unit 1.2 (восстановлено 2)', 'ru-RU'];
        yield 'ru long homework' => ['education.homework', str_repeat('Я', 160), 'title', str_repeat('Я', 144) . ' (восстановлено)', 'ru-RU'];
        yield 'ru media' => ['media.asset', 'photo (restored).png', 'originalName', 'photo (restored) (восстановлено).png', 'ru-RU'];
    }

    #[DataProvider('restoredNames')]
    public function testTrashConflictsOfferTheSameNameThatWillBeRestored(
        string $type,
        string $original,
        string $field,
        string $expected,
        string $locale = 'en-US',
    ): void {
        $teacher = $this->teacherIdentity(locale: $locale);
        $trash = $this->container->get(WorkspaceTrashService::class);
        $create = fn(string $name): string => match ($type) {
            'activity.definition' => $this->container->get(ActivityEngineService::class)->createActivity(
                $teacher,
                $this->org,
                ['title' => $name, 'publish' => true, 'pluginCode' => 'platform-typing'],
            )['id'],
            'education.homework' => $this->draft(['title' => $name])['id'],
            'media.asset' => (string) $this->db->createCommand(
                "INSERT INTO media.assets (organization_id, owner_person_id, owner_account_id, kind, original_name,
                    original_mime, size_bytes, sha256, storage_key, status)
                 VALUES (CAST(:org AS uuid), CAST(:person AS uuid), CAST(:account AS uuid), 'image',
                    :name, 'image/png', 1, repeat('5',64), uuidv7(), 'READY') RETURNING id::text",
                [':org' => $this->org, ':person' => $teacher->personId, ':account' => $teacher->accountId, ':name' => $name],
            )->queryScalar(),
        };
        $id = $create($original);
        $removed = $trash->moveToTrash($teacher, $this->org, $type, $id);
        $labels = match ($type) {
            'activity.definition' => ['en-US' => 'Typing · Published', 'ru-RU' => 'Печать · Опубликовано'],
            'education.homework' => ['en-US' => 'Homework · Text (Draft)', 'ru-RU' => 'Домашнее задание · Текст (Черновик)'],
            'media.asset' => ['en-US' => 'Image · image/png', 'ru-RU' => 'Изображение · image/png'],
        };
        self::assertSame($labels[$locale], $removed['subtitle']);
        foreach ($labels as $tag => $subtitle) {
            $context = $this->container->get(ClientContextResolver::class)
                ->resolve(new ServerRequest(headers: ['X-Client-Locale' => $tag]))->locale;
            $page = $trash->listTrash($teacher, $this->org, ['entityType' => $type], $context);
            $item = array_column($page['items'], null, 'id')[$removed['id']];
            self::assertSame($subtitle, $item['subtitle']);
            self::assertSame($original, $item['title']);
            self::assertEquals($removed['metadata'], $item['metadata']);
        }
        $existingId = $create(strtoupper($original));
        if (str_contains($expected, '(restored 2)')) {
            $create(str_replace('(restored 2)', '(restored)', $expected));
        }
        if (str_contains($expected, '(восстановлено 2)')) {
            $create(str_replace('(восстановлено 2)', '(восстановлено)', $expected));
        }
        try {
            $trash->restore($teacher, $this->org, $removed['id']);
            self::fail('A conflict must leave the item in the trash.');
        } catch (HttpError $error) {
            self::assertSame(409, $error->status);
            self::assertSame('restore_conflict', $error->reason);
            self::assertSame($field, $error->meta['conflictField']);
            self::assertSame($existingId, $error->meta['existingId']);
            self::assertSame($expected, $error->meta['suggestedName']);
        }
        $restored = $trash->restore($teacher, $this->org, $removed['id'], true);
        self::assertSame($id, $restored['entityId']);
        self::assertTrue($restored['renamed']);
        self::assertSame($expected, $restored['restoredTitle']);
    }

    public function testTrashRestoreNamePreservesTheDirectoryAndChecksTheFinalCandidate(): void
    {
        $path = 'notes/' . str_repeat('я', 1014) . '.txt';
        $conflictId = $this->id();
        $names = new TrashRestoreName($this->container->get(TranslationService::class), 'en-US', true);
        $result = $names->resolve(
            $path,
            'path',
            1024,
            'Path conflict',
            static fn(string $candidate) => $candidate === $path ? $conflictId : false,
        );
        self::assertSame('notes/' . str_repeat('я', 1003) . ' (restored).txt', $result);
        $this->denied(
            static fn() => $names->resolve(
                'notes/file.txt',
                'path',
                1024,
                'Path conflict',
                static fn(string $candidate): string => $conflictId,
            ),
            409,
        );
    }

    public function testCoreTrashDoesNotLoadDisabledEducation(): void
    {
        $enabled = getenv('EDUCATION_ENABLED');
        try {
            putenv('EDUCATION_ENABLED=0');
            $configuration = require dirname(__DIR__, 2) . '/config/common/di/workspace.php';
            $registry = $configuration[TrashProviderRegistry::class](
                $this->db,
                $this->container->get(WorkspaceAccess::class),
                $this->container->get(RealtimeService::class),
                $this->container->get(ActivityPluginAvailability::class),
                $this->container->get(MediaAssetPurger::class),
                $this->container->get(MediaProcessingQueue::class),
                $this->container->get(StorageCapacity::class),
            );
            self::assertContains('activity.definition', $registry->entityTypes());
            self::assertContains('media.asset', $registry->entityTypes());
            self::assertContains('storage.file', $registry->entityTypes());
            self::assertNotContains('education.homework', $registry->entityTypes());
        } finally {
            putenv($enabled === false ? 'EDUCATION_ENABLED' : 'EDUCATION_ENABLED=' . $enabled);
        }
    }

    public function testAdminDoesNotInheritAnotherTeachersDevicesOrGroups(): void
    {
        $admin = $this->teacherIdentity('core.admin');
        $this->education->write('create_group', $this->colleague, ['name' => 'OutsideClassroom']);
        $install = function (string $account, string $owner, int $count): array {
            return $this->db->createCommand(
                "INSERT INTO device_management.devices(organization_id,owner_account_id,owner_person_id,name,number,status)
                 SELECT CAST(:org AS uuid),CAST(:account AS uuid),CAST(:owner AS uuid),'WorkspaceTools '||i,i::text,'AVAILABLE'
                 FROM generate_series(1,CAST(:count AS int)) i RETURNING id::text",
                [':org' => $this->org, ':account' => $account, ':owner' => $owner, ':count' => $count],
            )->queryColumn();
        };
        $owned = $install($this->teacher->accountId, $this->teacher->personId, 11);
        $foreign = $install($this->colleague->accountId, $this->colleague->personId, 1);
        $dashboard = $this->dashboard->getDashboard($admin, $this->org);
        $widgets = array_column($dashboard['widgets'], 'data', 'id');
        self::assertSame(11, $dashboard['summary']['deviceAlerts']);
        self::assertCount(10, $widgets['device_management.alerts']['items']);
        self::assertSame([$this->group['id']], array_column($widgets['education.overview']['currentGroups'], 'id'));
        self::assertNotContains($foreign[0], array_column($widgets['device_management.alerts']['items'], 'id'));
        $devices = $this->search->search($admin, $this->org, ['q' => 'WorkspaceTools', 'category' => 'devices', 'limit' => 20]);
        self::assertSame(11, $devices['total']);
        self::assertEqualsCanonicalizing($owned, array_column($devices['items'], 'entityId'));
        foreach ($devices['items'] as $item) {
            self::assertSame('/devices?deviceId=' . $item['entityId'], $item['route']);
            self::assertSame('Offline', $item['subtitle']);
        }
        // A stale device is still OFFLINE in the domain payload, independent of presentation.
        self::assertSame(['OFFLINE'], array_values(array_unique(array_column($widgets['device_management.alerts']['items'], 'status'))));
        self::assertSame(['Offline'], array_values(array_unique(array_column($widgets['device_management.alerts']['items'], 'badge'))));
        $ru = $this->search->search(
            $admin,
            $this->org,
            ['q' => 'WorkspaceTools', 'category' => 'devices', 'limit' => 20],
            $this->container->get(ClientContextResolver::class)->resolve(new ServerRequest(headers: ['X-Client-Locale' => 'ru-RU']))->locale,
        );
        self::assertEqualsCanonicalizing($owned, array_column($ru['items'], 'entityId'));
        foreach ($ru['items'] as $item) {
            self::assertSame('Не в сети', $item['subtitle']);
        }
        $groups = $this->search->search($admin, $this->org, ['q' => 'OutsideClassroom', 'category' => 'groups']);
        self::assertSame(0, $groups['total']);
        $this->db->createCommand("UPDATE core.modules SET enabled=false,disabled_at=now() WHERE code='education'")->execute();
        $hidden = $this->search->search($admin, $this->org, ['q' => 'WorkspaceTools', 'category' => 'devices']);
        self::assertSame(0, $hidden['total']);
        self::assertNotContains('/devices', array_column($this->dashboard->getDashboard($admin, $this->org)['quickActions'], 'route'));
    }

    public function testPublicNameAndActiveMembershipApplyToDirectoryAndEducation(): void
    {
        $admin = $this->teacherIdentity('core.admin');
        $this->db->createCommand(
            "UPDATE core.persons SET display_name='OpenAlias', given_name='HiddenMoniker', family_name='SealedSurname'
             WHERE id=CAST(:person AS uuid)",
            [':person' => $this->learner['personId']],
        )->execute();
        foreach (['people', 'students'] as $category) {
            $hidden = $this->search->search($admin, $this->org, ['q' => 'HiddenMoniker', 'category' => $category]);
            self::assertSame(0, $hidden['total']);
            $named = $this->search->search($admin, $this->org, ['q' => 'OpenAlias', 'category' => $category]);
            self::assertSame(1, $named['total']);
            self::assertSame('OpenAlias', $named['items'][0]['title']);
            self::assertSame('OpenAlias', $named['items'][0]['snippet']);
            self::assertSame($category === 'people' ? '/admin/persons' : '/students/' . $this->learner['id'], $named['items'][0]['route']);
        }
        $this->blockMembership($this->learner['personId']);
        $denied = $this->search->search($admin, $this->org, ['q' => 'OpenAlias']);
        self::assertSame(0, $denied['total']);
        self::assertSame([], $denied['items']);
        $dashboard = $this->dashboard->getDashboard($admin, $this->org);
        $widgets = array_column($dashboard['widgets'], 'data', 'id');
        self::assertSame(1, $widgets['education.overview']['currentGroups'][0]['studentCount']);
    }

    public function testDashboardLocalizesLabelsAndNotificationsWithoutChangingSourceData(): void
    {
        $teacher = $this->teacherIdentity('core.admin');
        $this->container->get(NotificationsService::class)->notify(
            $this->org,
            $teacher->personId,
            new NotificationRequest('homework', 'homework_published', 'Algebra'),
        );
        $ru = $this->container->get(ClientContextResolver::class)
            ->resolve(new ServerRequest(headers: ['X-Client-Locale' => 'ru-RU']))->locale;
        $english = $this->dashboard->getDashboard($teacher, $this->org);
        $russian = $this->dashboard->getDashboard($teacher, $this->org, locale: $ru);
        self::assertSame($english['summary'], $russian['summary']);
        self::assertSame(array_column($english['quickActions'], 'route'), array_column($russian['quickActions'], 'route'));
        foreach ([
            [$english, 'Notifications', 'New group', 'Homework published — Algebra'],
            [$russian, 'Уведомления', 'Новая группа', 'Опубликовано домашнее задание — Algebra'],
        ] as [$dashboard, $title, $label, $subject]) {
            self::assertSame([], $dashboard['unavailableProviders']);
            $widgets = array_column($dashboard['widgets'], null, 'id');
            $actions = array_column($dashboard['quickActions'], 'label', 'key');
            self::assertSame($label, $actions['education.group.create']);
            self::assertSame($title, $widgets['notifications.unread']['title']);
            $item = $widgets['notifications.unread']['data']['items'][0];
            self::assertSame('Algebra', $item['title']);
            self::assertSame($subject, $item['displayTitle']);
            self::assertSame($subject, array_column($dashboard['recentActivity'], 'title', 'id')[$item['id']]);
            foreach ([...array_column($widgets, 'title'), ...$actions] as $text) {
                self::assertMatchesRegularExpression($dashboard === $russian ? '/[А-Яа-я]/u' : '/^[A-Z]/', $text);
            }
        }
    }

    public function testChildSelectionDoesNotMixTeacherOrPersonalData(): void
    {
        $parent = $this->teacherIdentity('education.parent');
        $child = $this->learner['id'];
        $this->db->createCommand(
            "INSERT INTO education.student_guardians(organization_id,student_id,guardian_person_id,relationship,status,confirmed_at,confirmed_by_account_id)
             VALUES(CAST(:org AS uuid),CAST(:child AS uuid),CAST(:person AS uuid),'guardian','confirmed',now(),CAST(:teacher AS uuid))",
            [':org' => $this->org, ':child' => $child, ':person' => $parent->personId, ':teacher' => $this->colleague->accountId],
        )->execute();
        $this->db->createCommand(
            'INSERT INTO education.parent_accounts(organization_id,guardian_person_id,account_id)
             VALUES(CAST(:org AS uuid),CAST(:person AS uuid),CAST(:account AS uuid))',
            [':org' => $this->org, ':person' => $parent->personId, ':account' => $parent->accountId],
        )->execute();
        $this->container->get(NotificationsService::class)->notify(
            $this->org,
            $this->teacher->personId,
            new NotificationRequest(
                'homework',
                'homework_published',
                'Private teacher notice',
            ),
        );
        $personal = $this->dashboard->getDashboard($parent, $this->org);
        self::assertContains('/groups/new', array_column($personal['quickActions'], 'route'));
        self::assertGreaterThanOrEqual(1, $personal['summary']['unreadNotifications']);
        $storedScope = $this->access->parentScope($parent, $this->org, $child);
        $family = $this->dashboard->getDashboard($parent, $this->org, $child);
        $widgets = array_column($family['widgets'], 'data', 'id');
        self::assertEqualsCanonicalizing(['notifications.unread', 'education.overview'], array_keys($widgets));
        self::assertSame([], $widgets['education.overview']['currentGroups']);
        self::assertSame([], $widgets['notifications.unread']['items']);
        self::assertSame(0, $family['summary']['unreadNotifications']);
        $selection = '?child=' . $child . '&organization=' . $this->org;
        self::assertEqualsCanonicalizing(['/parent/notifications' . $selection, '/parent/home' . $selection], array_column($family['quickActions'], 'route'));
        $this->denied(fn() => $this->dashboard->getDashboard($parent, $this->org, $this->peer['id']), 403, 404);
        $this->denied(fn() => $this->dashboard->getDashboard($parent, $this->org, $child, true), 422);
        $this->blockMembership($this->learner['personId']);
        $this->denied(fn() => $this->dashboard->getDashboard($parent, $this->org, $child), 403, 404);
        $this->rejection([403, 404], fn() => $this->container->get(ParentReadService::class)->activityOverview($storedScope));
    }

    public function testArchivedChatIsExcludedFromDashboardAndSearch(): void
    {
        $teacher = $this->teacherIdentity();
        $chat = $this->container->get(ChatService::class);
        $room = $chat->createRoom($teacher, $this->org, [
            'roomType' => 'group', 'title' => 'ArchivedOrchid', 'memberPersonIds' => [$teacher->personId],
        ]);
        $chat->sendMessage($teacher, $this->org, $room['id'], ['body' => 'ArchivedOrchid']);
        $before = $this->search->search($teacher, $this->org, ['q' => 'ArchivedOrchid']);
        self::assertContains('chat.room', array_column($before['items'], 'entityType'));
        self::assertContains('chat.message', array_column($before['items'], 'entityType'));
        $chat->updateRoomPreferences($teacher, $this->org, $room['id'], ['archived' => true]);
        $after = $this->search->search($teacher, $this->org, ['q' => 'ArchivedOrchid']);
        self::assertSame(0, $after['facets']['chats']);
        self::assertSame(0, $after['facets']['messages']);
        $dashboard = $this->dashboard->getDashboard($teacher, $this->org);
        self::assertSame(0, $dashboard['summary']['chatRooms']);
    }

    public static function restrictions(): array
    {
        return [['membership'], ['privacy']];
    }

    #[DataProvider('restrictions')]
    public function testParticipantRestrictionPrecedesReviewPaginationAndWrites(string $reason): void
    {
        $teacher = $this->teacherIdentity();
        $engine = $this->container->get(ActivityEngineService::class);
        $activity = $engine->createActivity($teacher, $this->org, [
            'pluginCode' => 'platform-typing', 'title' => 'Teacher assessment', 'publish' => true,
        ]);
        $seed = function (array $participant, int $count) use ($activity): array {
            return $this->db->createCommand(
                "INSERT INTO activity.attempts(organization_id,activity_id,version_id,participant_person_id,participant_account_id,
                                              state,started_at,submitted_at)
                 SELECT i.organization_id,i.id,i.active_version_id,CAST(:person AS uuid),CAST(:account AS uuid),
                        'PENDING_REVIEW',now()-interval '2 hours',now()-interval '1 hour'+n*interval '1 second'
                 FROM activity.items i CROSS JOIN generate_series(1,CAST(:count AS int)) n
                 WHERE i.id=CAST(:activity AS uuid) RETURNING id::text",
                [':person' => $participant['personId'], ':account' => $participant['accountId'], ':count' => $count, ':activity' => $activity['id']],
            )->queryColumn();
        };
        $visible = $seed($this->peer, 1);
        $hidden = $seed($this->learner, 205);
        $attempt = $hidden[204];
        $before = $engine->listActivityAttempts($teacher, $this->org, $activity['id']);
        self::assertCount(200, $before['items']);
        self::assertSame(200, $before['nextOffset']);
        $next = $engine->listActivityAttempts($teacher, $this->org, $activity['id'], ['offset' => '200']);
        self::assertCount(6, $next['items']);
        self::assertNull($next['nextOffset']);
        self::assertSame([], array_intersect(array_column($before['items'], 'id'), array_column($next['items'], 'id')));
        self::assertSame($attempt, $before['items'][0]['id']);
        self::assertSame('PENDING_REVIEW', $engine->getAttempt($teacher, $this->org, $attempt)['state']);
        if ($reason === 'membership') {
            self::assertNotNull($this->container->get(OrganizationRepository::class)->leave($this->org, $this->learner['personId']));
        } else {
            $this->blockMembership($this->learner['personId']);
        }
        $after = $engine->listActivityAttempts($teacher, $this->org, $activity['id']);
        self::assertSame($visible, array_column($after['items'], 'id'));
        self::assertNull($after['nextOffset']);
        $dashboard = $this->dashboard->getDashboard($teacher, $this->org);
        $widgets = array_column($dashboard['widgets'], 'data', 'id');
        self::assertSame($visible, array_column($widgets['education.overview']['pendingManualGrading'], 'attemptId'));
        $this->denied(fn() => $engine->getAttempt($teacher, $this->org, $attempt), 403);
        $this->denied(fn() => $engine->reviewAttempt($teacher, $this->org, $attempt, ['rawScore' => 0]), 403);
        $this->denied(fn() => $engine->regradeAttempt($teacher, $this->org, $attempt), 403);
        $this->denied(fn() => $engine->publishAttemptResults($teacher, $this->org, $attempt), 403);
        $this->denied(fn() => $engine->invalidateAttempt($teacher, $this->org, $attempt), 403);
        self::assertSame(205, (int) $this->db->createCommand(
            "SELECT count(*) FROM activity.attempts WHERE participant_person_id=CAST(:person AS uuid) AND state='PENDING_REVIEW'",
            [':person' => $this->learner['personId']],
        )->queryScalar());
    }
}
