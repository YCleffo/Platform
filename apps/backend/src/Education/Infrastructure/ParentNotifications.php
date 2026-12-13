<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Education\Application\Scope;
use App\Notifications\Application\NotificationsService;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Resolves the Education family audience for platform notifications. */
final readonly class ParentNotifications
{
    public function __construct(private ConnectionInterface $db, private NotificationsService $notifications) {}

    public function activity(Scope $actor, string $student, string $attempt): void
    {
        foreach ($this->audience($actor, $student) as $guardian) {
            $this->notify(
                $actor,
                $student,
                $guardian,
                'activity_finished',
                $attempt,
                'activity_finished',
                'parent:activity:' . $attempt,
                'progress',
            );
        }
    }

    public function achievement(Scope $actor, string $student, string $unlock): void
    {
        foreach ($this->audience($actor, $student) as $guardian) {
            $this->notify(
                $actor,
                $student,
                $guardian,
                'achievement_unlocked',
                $unlock,
                'achievement_unlocked',
                'parent:achievement:' . $unlock,
                'progress',
            );
        }
    }

    public function family(Scope $actor, string $student, string $guardian, string $event, string $historyId): void
    {
        if (!in_array($event, ['added', 'updated', 'confirmed', 'revoked', 'invited', 'invitation_revoked', 'relationship_changed'], true)) {
            throw new \InvalidArgumentException('Unsupported family notification event.');
        }
        // Invitation codes, names, contact details and actor comments never enter the center.
        $this->notify(
            $actor,
            $student,
            $guardian,
            'family_' . $event,
            $student,
            'family_' . $event,
            'family:' . $event . ':' . $historyId,
            'notifications',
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
        $rows = $this->db->createCommand('SELECT DISTINCT r.student_id::text FROM education.homework_recipients r
            WHERE r.assignment_id=CAST(:assignment AS uuid) AND r.organization_id=CAST(:org AS uuid)' . $where, $params)->queryAll();
        foreach ($rows as $row) {
            $student = (string) $row['student_id'];
            foreach ($this->audience($actor, $student) as $guardian) {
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
                );
            }
        }
    }

    /** @param list<string> $previousStudents Includes students removed by a group change. */
    public function schedule(Scope $actor, array $lesson, array $previousStudents = [], bool $created = false): void
    {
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
        foreach ($rows as $row) {
            $personId = (string) $row['personId'];
            if ($personId === $actor->personId) {
                continue;
            }
            $this->notifications->notify(
                organizationId: $actor->organizationId,
                personId: $personId,
                category: 'schedule',
                kind: $event,
                title: (string) $lesson['title'],
                resourceType: 'lesson',
                resourceId: (string) $lesson['id'],
                resourcePath: '/student/schedule',
                eventKey: 'student:' . $event . ':' . (string) $lesson['id'] . ':' . $revision,
                groupKey: 'schedule:' . (string) $lesson['id'],
            );
        }
        foreach (array_unique([...array_column($rows, 'id'), ...$previousStudents]) as $student) {
            $student = PostgresValue::text($student);
            foreach ($this->audience($actor, $student) as $guardian) {
                $this->notify(
                    $actor,
                    $student,
                    $guardian,
                    $event,
                    (string) $lesson['id'],
                    $event,
                    'parent:' . $event . ':' . (string) $lesson['id'] . ':' . $student . ':' . $revision,
                    'diary',
                );
            }
        }
    }

    /** @return list<string> */
    private function audience(Scope $actor, string $student): array
    {
        $rows = $this->db->createCommand(
            "SELECT DISTINCT g.guardian_person_id::text
            FROM education.student_guardians g
            JOIN education.parent_accounts pa ON pa.organization_id=g.organization_id
                AND pa.guardian_person_id=g.guardian_person_id AND pa.revoked_at IS NULL
            JOIN core.accounts a ON a.id=pa.account_id AND a.person_id=g.guardian_person_id
                AND a.status='active' AND a.disabled_at IS NULL AND a.archived_at IS NULL
            JOIN core.persons p ON p.id=g.guardian_person_id AND p.status='active'
            JOIN education.students s ON s.id=g.student_id AND s.organization_id=g.organization_id
            JOIN core.persons child ON child.id=s.person_id AND child.status='active'
            WHERE g.organization_id=CAST(:org AS uuid) AND g.student_id=CAST(:student AS uuid) AND g.status='confirmed'
            AND EXISTS(SELECT 1 FROM core.organization_memberships m WHERE m.organization_id=g.organization_id
                AND m.person_id=g.guardian_person_id AND m.status='active')
            AND EXISTS(SELECT 1 FROM core.organization_memberships m WHERE m.organization_id=g.organization_id
                AND m.person_id=s.person_id AND m.status='active')",
            [':org' => $actor->organizationId, ':student' => $student],
        )->queryColumn();
        $guardians = [];
        foreach ($rows as $personId) {
            if (is_string($personId)) {
                $guardians[] = $personId;
            }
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
            category: $category,
            kind: 'parent_' . $event,
            title: $subject,
            body: $event,
            resourceType: $resourceType,
            resourceId: $resource,
            resourcePath: '/parent/' . $section . '?child=' . rawurlencode($student) . '&organization=' . rawurlencode($actor->organizationId),
            parentStudentId: $student,
            eventKey: $key,
        );
    }
}
