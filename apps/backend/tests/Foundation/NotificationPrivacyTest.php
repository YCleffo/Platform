<?php

declare(strict_types=1);

namespace App\Tests\Foundation;

use App\Core\Privacy\Application\DataCategoryRegistry;
use App\Core\Privacy\Application\ProcessingPurposeRegistry;
use App\Core\Privacy\Application\RetentionPolicyRegistry;
use App\Core\Privacy\Domain\ProcessingPurposeDefinition;
use App\Core\Privacy\Domain\RetentionPolicyDefinition;
use App\Education\Infrastructure\RetentionCandidateContributor;
use App\Education\Infrastructure\WorkspaceErasureHandler as EducationErasureHandler;
use App\Workspace\Infrastructure\WorkspaceErasureHandler;
use App\Workspace\Infrastructure\WorkspaceRetention;

require_once __DIR__ . '/HomeworkFixture.php';

/** Notification rows that other modules erase or count for one subject. */
final class NotificationPrivacyTest extends HomeworkFixture
{
    private const array EMPTY = ['items' => 0, 'preferences' => 0, 'delivery_settings' => 0, 'push_subscriptions' => 0];

    public function testWorkspaceErasureRemovesEveryNotificationRecordOfTheSubjectOnly(): void
    {
        foreach ([$this->learner, $this->peer] as $person) {
            $this->notice($person['personId'], 'system');
            $this->settings($person);
        }
        $before = $this->counts($this->peer);
        self::assertNotContains(0, $before);
        $subject = $this->learner['personId'];
        $this->container->get(WorkspaceErasureHandler::class)->execute($subject, $subject, 'delete', $this->id());
        self::assertSame(self::EMPTY, $this->counts($this->learner));
        self::assertSame($before, $this->counts($this->peer));
    }

    public function testEducationErasureKeepsNotificationsOfOtherModules(): void
    {
        $subject = $this->learner['personId'];
        $this->settings($this->learner);
        $education = [$this->notice($subject, 'schedule'), $this->notice($subject, 'homework')];
        $others = [$this->notice($subject, 'message'), $this->notice($subject, 'security')];
        $peer = $this->notice($this->peer['personId'], 'schedule');
        $this->container->get(EducationErasureHandler::class)->execute($subject, $subject, 'delete', $this->id());
        self::assertSame([], $this->existing($education));
        self::assertEqualsCanonicalizing([...$others, $peer], $this->existing([...$others, $peer]));
        self::assertSame(1, $this->counts($this->learner)['push_subscriptions']);
    }

    public function testErasureRemovesFamilyNotificationsAboutTheChildAndHomeworkOfTheAuthor(): void
    {
        $parent = $this->person('Parent');
        $aboutLearner = $this->notice($parent, 'schedule', ['parent_student_id' => $this->learner['id']]);
        $aboutPeer = $this->notice($parent, 'schedule', ['parent_student_id' => $this->peer['id']]);
        $subject = $this->learner['personId'];
        $handler = $this->container->get(EducationErasureHandler::class);
        $handler->execute($subject, $subject, 'delete', $this->id());
        self::assertSame([$aboutPeer], $this->existing([$aboutLearner, $aboutPeer]));

        $assignment = $this->draft();
        $homework = $this->notice($this->peer['personId'], 'homework', ['resource_type' => 'homework', 'resource_id' => $assignment['id']]);
        $unrelated = $this->notice($this->peer['personId'], 'homework', ['resource_type' => 'homework', 'resource_id' => $this->id()]);
        $handler->execute($this->teacher->personId, $this->teacher->personId, 'delete', $this->id());
        self::assertSame([$unrelated], $this->existing([$homework, $unrelated]));
    }

    public function testRetentionFindsSubjectsKnownOnlyByNotifications(): void
    {
        $general = $this->person('Only notified');
        $scheduled = $this->person('Only scheduled');
        $this->notice($general, 'system');
        $this->notice($scheduled, 'schedule', ['created_at' => '2026-01-02T03:04:05Z']);
        $policies = new RetentionPolicyRegistry([
            new RetentionPolicyDefinition('test.event', 'event_only', 1, 'delete'),
        ]);
        $purposes = new ProcessingPurposeRegistry([
            new ProcessingPurposeDefinition('test.purpose', 'contract', false, false, ['workspace', 'education'], ['person'], 'test.event', 'operator'),
        ], $this->container->get(DataCategoryRegistry::class), $policies);
        $workspace = $this->withClock(WorkspaceRetention::class, [
            ProcessingPurposeRegistry::class => $purposes, RetentionPolicyRegistry::class => $policies,
        ]);
        $education = $this->withClock(RetentionCandidateContributor::class, [
            ProcessingPurposeRegistry::class => $purposes, RetentionPolicyRegistry::class => $policies,
        ]);
        self::assertSame([$general], $workspace->resourceIds($general));
        self::assertSame([], $education->resourceIds($general));
        self::assertSame([$scheduled], $education->resourceIds($scheduled));
        $candidates = [...$education->candidates(5, $scheduled)];
        self::assertCount(1, $candidates);
        self::assertSame('2026-01-02T03:04:05+00:00', $candidates[0]->triggeredAt?->setTimezone(new \DateTimeZone('UTC'))->format(DATE_ATOM));

        $everyone = array_map(static fn($candidate): string => $candidate->subjectPersonId, [...$workspace->candidates(10_000)]);
        self::assertContains($general, $everyone);
        self::assertSame(array_values(array_unique($everyone)), $everyone);
        $ordered = $everyone;
        sort($ordered, SORT_STRING);
        self::assertSame($ordered, $everyone);
        self::assertSame(array_slice($everyone, 0, 2), array_map(
            static fn($candidate): string => $candidate->subjectPersonId,
            [...$workspace->candidates(2)],
        ));
        $learners = array_map(static fn($candidate): string => $candidate->subjectPersonId, [...$education->candidates(10_000)]);
        self::assertContains($scheduled, $learners);
        self::assertNotContains($general, $learners);
    }

    /** @param array<string, string> $columns */
    private function notice(string $person, string $category, array $columns = []): string
    {
        $id = $this->id();
        $this->db->createCommand()->insert('notifications.items', [
            'id' => $id, 'organization_id' => $this->teacher->organizationId, 'person_id' => $person,
            'category' => $category, 'kind' => 'privacy_fixture', ...$columns,
        ])->execute();
        return $id;
    }

    private function settings(array $person): void
    {
        $scope = ['account_id' => $person['accountId'], 'organization_id' => $this->teacher->organizationId];
        $this->db->createCommand()->insert('notifications.preferences', [...$scope, 'category' => 'system'])->execute();
        $this->db->createCommand()->insert('notifications.delivery_settings', $scope)->execute();
        $this->db->createCommand()->insert('notifications.push_subscriptions', [
            ...$scope, 'person_id' => $person['personId'], 'endpoint' => 'https://push.example.test/' . $person['personId'],
        ])->execute();
    }

    /** @return array<string, int> */
    private function counts(array $person): array
    {
        $result = [];
        foreach (array_keys(self::EMPTY) as $table) {
            $column = in_array($table, ['items', 'push_subscriptions'], true) ? 'person_id' : 'account_id';
            $result[$table] = (int) $this->db->createCommand(
                "SELECT count(*) FROM notifications.{$table} WHERE {$column} = CAST(:id AS uuid)",
                [':id' => $column === 'person_id' ? $person['personId'] : $person['accountId']],
            )->queryScalar();
        }
        return $result;
    }

    /**
     * @param list<string> $ids
     * @return list<string>
     */
    private function existing(array $ids): array
    {
        return $this->db->createCommand(
            'SELECT id::text FROM notifications.items WHERE id = ANY(CAST(:ids AS uuid[])) ORDER BY id',
            [':ids' => '{' . implode(',', $ids) . '}'],
        )->queryColumn();
    }
}
