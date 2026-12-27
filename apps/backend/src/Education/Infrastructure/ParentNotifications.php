<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\Scope;
use App\Notifications\Application\NotificationRequest;
use App\Notifications\Application\NotificationsService;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Resolves the Education family audience for platform notifications. */
final readonly class ParentNotifications
{
    public function __construct(
        private ConnectionInterface $db,
        private NotificationsService $notifications,
    ) {}

    public function activity(Scope $actor, string $student, string $attempt): void
    {
        foreach ($this->audience($actor, [$student])[$student] ?? [] as $guardian => $account) {
            $this->notify(
                $actor,
                $student,
                $guardian,
                'activity_finished',
                $attempt,
                'activity_finished',
                'parent:activity:' . $attempt,
                'progress',
                $account,
            );
        }
    }

    public function achievement(Scope $actor, string $student, string $unlock): void
    {
        foreach ($this->audience($actor, [$student])[$student] ?? [] as $guardian => $account) {
            $this->notify(
                $actor,
                $student,
                $guardian,
                'achievement_unlocked',
                $unlock,
                'achievement_unlocked',
                'parent:achievement:' . $unlock,
                'progress',
                $account,
            );
        }
    }

    public function family(Scope $actor, string $student, string $guardian, string $event, string $sourceId): void
    {
        if (!in_array($event, ['added', 'updated', 'confirmed', 'revoked', 'invited', 'invitation_revoked', 'relationship_changed'], true)) {
            throw new \InvalidArgumentException('Unsupported family notification event.');
        }
        $account = $this->db->createCommand(
            'SELECT account_id::text FROM education.parent_accounts
             WHERE organization_id=CAST(:org AS uuid) AND guardian_person_id=CAST(:guardian AS uuid) AND revoked_at IS NULL',
            [':org' => $actor->organizationId, ':guardian' => $guardian],
        )->queryScalar();
        if (!is_string($account)) {
            return;
        }
        $this->familyEvent($actor, $student, $guardian, $account, $event, $sourceId);
    }

    /** The accepted invitation is the source, even if several codes were issued in the same second. */
    public function activated(Scope $parent, string $student, string $invite): void
    {
        if (!$this->notifications->enabled()) {
            return;
        }
        $row = $this->db->createCommand(<<<'SQL'
            SELECT i.created_at::text AS invited, g.confirmed_at::text AS confirmed, confirmation.id::text AS history
            FROM education.parent_invites i
            JOIN education.student_guardians g ON g.organization_id=i.organization_id AND g.student_id=i.student_id
              AND g.guardian_person_id=i.guardian_person_id AND g.status='confirmed'
            JOIN LATERAL (
                SELECT h.id FROM education.family_history h
                WHERE h.organization_id=g.organization_id AND h.student_id=g.student_id
                  AND h.guardian_person_id=g.guardian_person_id AND h.action='confirmed'
                  AND h.actor_account_id=g.confirmed_by_account_id AND h.created_at >= g.confirmed_at
                ORDER BY h.created_at DESC, h.id DESC LIMIT 1
            ) confirmation ON true
            WHERE i.id=CAST(:invite AS uuid) AND i.organization_id=CAST(:org AS uuid)
              AND i.student_id=CAST(:student AS uuid) AND i.guardian_person_id=CAST(:guardian AS uuid)
              AND i.used_account_id=CAST(:account AS uuid) AND i.used_at IS NOT NULL AND i.revoked_at IS NULL
            SQL, [
            ':invite' => $invite, ':org' => $parent->organizationId, ':student' => $student,
            ':guardian' => $parent->personId, ':account' => $parent->accountId,
        ])->queryOne();
        if (!is_array($row)) {
            return;
        }
        $this->familyEvent($parent, $student, $parent->personId, $parent->accountId, 'confirmed', (string) $row['history'], (string) $row['confirmed']);
        $this->familyEvent($parent, $student, $parent->personId, $parent->accountId, 'invited', $invite, (string) $row['invited']);
    }

    public static function familyEventKey(string $event, string $sourceId): string
    {
        return 'family:' . $event . ':' . $sourceId;
    }

    private function familyEvent(
        Scope $actor,
        string $student,
        string $guardian,
        string $account,
        string $event,
        string $sourceId,
        ?string $historyCreatedAt = null,
    ): void {
        // Invitation codes, names, contact details and actor comments never enter the center.
        $this->notify(
            $actor,
            $student,
            $guardian,
            'family_' . $event,
            $student,
            'family_' . $event,
            self::familyEventKey($event, $sourceId),
            'notifications',
            $account,
            $historyCreatedAt,
        );
    }

    public function homework(Scope $actor, string $event, array $assignment, ?array $submission = null, ?array $studentIds = null): void
    {
        if (!in_array($event, ['published', 'recipient_added', 'deadline_changed', 'reviewed', 'returned'], true)) {
            return;
        }
        $params = [':assignment' => $assignment['id'], ':org' => $actor->organizationId];
        $where = '';
        if ($submission !== null) {
            $where .= ' AND r.id=CAST(:recipient AS uuid)';
            $params[':recipient'] = $submission['recipientId'];
        } elseif ($event === 'recipient_added' && is_array($studentIds) && $studentIds !== []) {
            $where .= ' AND r.student_id = ANY(CAST(:students AS uuid[]))';
            $params[':students'] = '{' . implode(',', array_values(array_filter($studentIds, 'is_string'))) . '}';
        }
        /** @var list<string> $students */
        $students = $this->db->createCommand('SELECT DISTINCT r.student_id::text FROM education.homework_recipients r
            WHERE r.assignment_id=CAST(:assignment AS uuid) AND r.organization_id=CAST(:org AS uuid)' . $where, $params)->queryColumn();
        foreach ($this->audience($actor, $students) as $student => $guardians) {
            foreach ($guardians as $guardian => $account) {
                $kind = $event === 'recipient_added' ? 'published' : $event;
                $key = 'parent:homework:' . $kind . ':' . PostgresValue::text($assignment['id']) . ':' . $student . ':'
                    . (string) ($submission['version'] ?? $assignment['version']);
                $this->notify(
                    $actor,
                    $student,
                    $guardian,
                    'homework_' . $kind,
                    (string) $assignment['id'],
                    'homework_' . $kind,
                    $key,
                    'homework',
                    $account,
                );
            }
        }
    }

    /** @param list<string> $previousStudents Includes students removed by a group change. */
    public function schedule(Scope $actor, array $lesson, array $previousStudents = [], bool $created = false): void
    {
        /** @var list<array{id:string,personId:string}> $rows */
        $rows = $this->db->createCommand(
            'SELECT a.student_id::text AS id, s.person_id::text AS "personId"
            FROM education.attendance a
            JOIN education.students s ON s.id = a.student_id AND s.organization_id = a.organization_id
            WHERE a.lesson_id=CAST(:lesson AS uuid) AND a.organization_id=CAST(:org AS uuid)',
            [':lesson' => $lesson['id'], ':org' => $actor->organizationId],
        )->queryAll();
        $revision = substr(hash('sha256', json_encode(array_intersect_key(
            $lesson,
            array_flip(['title', 'groupId', 'startsAt', 'endsAt', 'location', 'status']),
        ), JSON_THROW_ON_ERROR)), 0, 32);
        $event = $created ? 'schedule_created' : 'schedule_changed';
        $recipients = array_values(array_diff(array_column($rows, 'personId'), [$actor->personId]));
        foreach (array_chunk($recipients, 250) as $batch) {
            $this->notifications->notifyBatch(
                organizationId: $actor->organizationId,
                personIds: $batch,
                request: new NotificationRequest(
                    category: 'schedule',
                    kind: $event,
                    title: (string) $lesson['title'],
                    resourceType: 'lesson',
                    resourceId: (string) $lesson['id'],
                    resourcePath: '/student/schedule',
                    eventKey: 'student:' . $event . ':' . (string) $lesson['id'] . ':' . $revision,
                    groupKey: 'schedule:' . (string) $lesson['id'],
                ),
            );
        }
        $students = array_values(array_unique([...array_column($rows, 'id'), ...$previousStudents]));
        foreach ($this->audience($actor, $students) as $student => $guardians) {
            foreach ($guardians as $guardian => $account) {
                $this->notify(
                    $actor,
                    $student,
                    $guardian,
                    $event,
                    (string) $lesson['id'],
                    $event,
                    'parent:' . $event . ':' . (string) $lesson['id'] . ':' . $student . ':' . $revision,
                    'diary',
                    $account,
                );
            }
        }
    }

    /**
     * @param list<string> $students
     * @return array<string,array<string,string>> Activated accounts by student and guardian.
     */
    private function audience(Scope $actor, array $students): array
    {
        if ($students === [] || !$this->notifications->enabled()) {
            return [];
        }
        $rows = $this->db->createCommand(
            "SELECT g.student_id::text, pa.account_id::text, pa.guardian_person_id::text
             FROM education.student_guardians g
             JOIN education.parent_accounts pa ON pa.organization_id=g.organization_id AND pa.guardian_person_id=g.guardian_person_id
             WHERE g.organization_id=CAST(:org AS uuid) AND g.student_id=ANY(CAST(:students AS uuid[]))
               AND pa.revoked_at IS NULL AND g.status='confirmed'",
            [':org' => $actor->organizationId, ':students' => '{' . implode(',', $students) . '}'],
        )->queryAll();
        $guardians = [];
        /** @var array{student_id:string,account_id:string,guardian_person_id:string} $row */
        foreach ($rows as $row) {
            $guardians[$row['student_id']][$row['guardian_person_id']] = $row['account_id'];
        }
        return $guardians;
    }

    private function notify(
        Scope $actor,
        string $student,
        string $guardian,
        string $event,
        string $resource,
        string $subject,
        string $key,
        string $section,
        string $account,
        ?string $historyCreatedAt = null,
    ): void {
        [$category, $resourceType] = match ($section) {
            'homework' => ['homework', 'homework'],
            'diary' => ['schedule', 'lesson'],
            'progress' => ['activity', $event === 'achievement_unlocked' ? 'achievement' : 'activity.attempt'],
            default => ['family', 'family'],
        };
        $this->notifications->notify(
            organizationId: $actor->organizationId,
            personId: $guardian,
            request: new NotificationRequest(
                accountId: $account,
                category: $category,
                kind: 'parent_' . $event,
                title: $subject,
                body: $event,
                resourceType: $resourceType,
                resourceId: $resource,
                resourcePath: '/parent/' . $section . '?child=' . rawurlencode($student) . '&organization=' . rawurlencode($actor->organizationId),
                parentStudentId: $student,
                eventKey: $key,
            ),
            historyCreatedAt: $historyCreatedAt,
        );
    }
}
