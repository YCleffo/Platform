<?php

declare(strict_types=1);

namespace App\Education\Infrastructure;

use App\Chat\Application\ChatService;
use App\Core\Time\Application\ClockInterface;
use App\Education\Application\EducationError;
use App\Education\Application\EducationStore;
use App\Education\Application\Scope;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

final readonly class PostgresEducationStore implements EducationStore
{
    private const string LESSON = 'SELECT l.id::text, l.group_id::text AS "groupId", g.name AS "groupName", l.title,
        l.starts_at::text AS "startsAt", l.ends_at::text AS "endsAt", l.location, l.status,
        l.completed_at::text AS "completedAt", l.cancelled_at::text AS "cancelledAt",
        l.curriculum_lesson_id::text AS "curriculumLessonId",l.group_program_id::text AS "groupProgramId",
        l.curriculum_snapshot::text AS "curriculumSnapshot",
        (SELECT count(*) FROM education.attendance a WHERE a.lesson_id=l.id) AS "studentCount"
        FROM education.lessons l JOIN education.groups g ON g.id=l.group_id WHERE ';

    // Completed snapshots are history. Live lesson details still require current group membership.
    private const string STUDENT_LESSON = "SELECT l.id::text,l.group_id::text AS \"groupId\",g.name AS \"groupName\",l.title,
        l.starts_at::text AS \"startsAt\",l.ends_at::text AS \"endsAt\",l.status,
        CASE WHEN gs.student_id IS NULL THEN '' ELSE l.location END AS location,
        a.status AS attendance,COALESCE(r.status,'pending') AS \"resultStatus\",r.comment AS \"resultComment\"
        FROM education.attendance a JOIN education.lessons l ON l.id=a.lesson_id AND l.organization_id=a.organization_id
        JOIN education.groups g ON g.id=l.group_id
        LEFT JOIN education.group_students gs ON gs.group_id=l.group_id AND gs.student_id=a.student_id AND gs.organization_id=l.organization_id
        LEFT JOIN education.lesson_results r ON r.lesson_id=l.id AND r.student_id=a.student_id AND r.organization_id=l.organization_id
          AND l.status='completed'
        WHERE a.organization_id=CAST(:org AS uuid) AND a.student_id=CAST(:student AS uuid)
        AND (l.status='completed' OR gs.student_id IS NOT NULL)";

    public function __construct(
        private ConnectionInterface $db,
        private ChatService $chat,
        private ParentNotifications $parentNotifications,
    ) {}

    public function teacherOrganizations(string $accountId, string $personId): array
    {
        $rows = $this->all(
            'SELECT organization_id::text AS id FROM education.teachers
            WHERE account_id=CAST(:account AS uuid) AND person_id=CAST(:person AS uuid) ORDER BY organization_id',
            [':account' => $accountId, ':person' => $personId],
        );
        return array_map(static fn(array $row): string => (string) $row['id'], $rows);
    }

    public function teacherExists(Scope $scope): bool
    {
        return $this->one(
            'SELECT id::text FROM education.teachers WHERE organization_id=CAST(:org AS uuid)
            AND account_id=CAST(:actor AS uuid) AND person_id=CAST(:person AS uuid)',
            [...self::owner($scope), ':person' => $scope->personId],
        ) !== null;
    }

    public function grantTeacher(string $organizationId, string $accountId, string $personId): void
    {
        $this->db->createCommand(
            'INSERT INTO education.teachers(organization_id,account_id,person_id)
            VALUES(CAST(:org AS uuid),CAST(:account AS uuid),CAST(:person AS uuid))
            ON CONFLICT(organization_id,account_id) DO NOTHING',
            [':org' => $organizationId, ':account' => $accountId, ':person' => $personId],
        )->execute();
    }

    public function groups(Scope $scope, int $offset, array $filters = []): array
    {
        $where = self::where('g');
        $params = [...self::owner($scope), ':offset' => $offset];
        if ($filters['activeOnly'] ?? false) {
            $where .= ' AND g.archived_at IS NULL';
        }
        $search = $filters['q'] ?? null;
        if ($search !== null) {
            $where .= ' AND strpos(lower(g.name),lower(:search))>0';
            $params[':search'] = $search;
        }
        $selected = $filters['id'] ?? null;
        if ($selected !== null) {
            $where .= ' AND g.id=CAST(:selected AS uuid)';
            $params[':selected'] = $selected;
        }
        $excluded = $filters['excludeId'] ?? null;
        if ($excluded !== null) {
            $where .= ' AND g.id<>CAST(:excluded AS uuid)';
            $params[':excluded'] = $excluded;
        }
        $source = $filters['sameOwnerAs'] ?? null;
        if ($source !== null) {
            $where .= ' AND EXISTS (SELECT 1 FROM education.groups source WHERE source.id=CAST(:source AS uuid)
                AND source.organization_id=g.organization_id AND source.owner_account_id=g.owner_account_id)';
            $params[':source'] = $source;
        }
        $student = $filters['studentId'] ?? null;
        if ($student !== null) {
            $where .= ' AND EXISTS (SELECT 1 FROM education.students s WHERE s.id=CAST(:student AS uuid)
                AND s.organization_id=g.organization_id AND s.owner_account_id=g.owner_account_id)
                AND NOT EXISTS (SELECT 1 FROM education.group_students gs WHERE gs.group_id=g.id AND gs.student_id=CAST(:student AS uuid))';
            $params[':student'] = $student;
        }
        return $this->all('SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt",(SELECT count(*) FROM education.group_students gs
            WHERE gs.group_id=g.id) AS "studentCount" FROM education.groups g WHERE ' . $where . '
            ORDER BY (g.archived_at IS NOT NULL),g.created_at,g.id LIMIT 51 OFFSET :offset', $params);
    }

    public function group(Scope $scope, string $id, bool $lock = false): ?array
    {
        return $this->one('SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt",
            (SELECT count(*) FROM education.group_students gs WHERE gs.group_id=g.id) AS "studentCount"
            FROM education.groups g WHERE ' . self::where('g') . '
            AND g.id=CAST(:id AS uuid)' . ($lock ? ' FOR SHARE OF g' : ''), [...self::owner($scope), ':id' => $id]);
    }

    public function groupLinks(Scope $scope, string $id, int $offset): array
    {
        return $this->all('SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt" FROM (
            SELECT second_group_id AS neighbor FROM education.group_links WHERE organization_id=CAST(:org AS uuid) AND first_group_id=CAST(:id AS uuid)
            UNION ALL
            SELECT first_group_id AS neighbor FROM education.group_links WHERE organization_id=CAST(:org AS uuid) AND second_group_id=CAST(:id AS uuid)
            ) edges JOIN education.groups g ON g.id=edges.neighbor WHERE ' . self::where('g') . '
            ORDER BY g.id LIMIT 51 OFFSET :offset', [...self::owner($scope), ':id' => $id, ':offset' => $offset]);
    }

    public function setGroupLink(Scope $scope, string $first, string $second, bool $linked): void
    {
        $this->db->transaction(function () use ($scope, $first, $second, $linked): void {
            // Archive and teacher assignments take the same row locks on education.groups.
            $rows = $this->all(
                'SELECT g.archived_at::text AS "archivedAt" FROM education.groups g WHERE ' . self::where('g') . '
                AND g.id IN (CAST(:first AS uuid),CAST(:second AS uuid)) ORDER BY g.id FOR UPDATE OF g',
                [...self::owner($scope), ':first' => $first, ':second' => $second],
            );
            if (count($rows) !== 2) {
                throw new EducationError(404, 'not_found');
            }
            if ($linked && ($rows[0]['archivedAt'] !== null || $rows[1]['archivedAt'] !== null)) {
                throw new EducationError(409, 'group_archived');
            }
            $this->db->createCommand(
                $linked
                    ? 'INSERT INTO education.group_links(organization_id,first_group_id,second_group_id)
                        VALUES(CAST(:org AS uuid),CAST(:first AS uuid),CAST(:second AS uuid)) ON CONFLICT DO NOTHING'
                    : 'DELETE FROM education.group_links WHERE organization_id=CAST(:org AS uuid)
                        AND first_group_id=CAST(:first AS uuid) AND second_group_id=CAST(:second AS uuid)',
                [':org' => $scope->organizationId, ':first' => $first, ':second' => $second],
            )->execute();
        });
    }

    public function createGroup(Scope $scope, string $name, ?string $id = null): array
    {
        $row = $this->one(
            'INSERT INTO education.groups(id,organization_id,owner_account_id,owner_person_id,name)
            VALUES(COALESCE(CAST(:id AS uuid),uuidv7()),CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),:name)
            ON CONFLICT(id) DO NOTHING
            RETURNING id::text,name,archived_at::text AS "archivedAt"',
            [...self::owner($scope), ':person' => $scope->personId, ':name' => $name, ':id' => $id],
        );
        if ($row !== null) {
            return [...$row, 'studentCount' => 0];
        }
        $existing = $this->one(
            'SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt",
                (SELECT count(*) FROM education.group_students gs WHERE gs.group_id=g.id) AS "studentCount"
            FROM education.groups g WHERE g.id=CAST(:id AS uuid) AND g.organization_id=CAST(:org AS uuid)
                AND g.owner_account_id=CAST(:actor AS uuid) AND g.name=:name',
            [...self::owner($scope), ':id' => $id, ':name' => $name],
        );
        return $existing ?? throw new EducationError(409, 'group_create_conflict');
    }

    public function updateGroup(Scope $scope, string $id, string $name): array
    {
        return $this->db->transaction(function () use ($scope, $id, $name): array {
            $this->lockGroup($scope, $id);
            $current = $this->one('SELECT g.id::text,g.archived_at::text AS "archivedAt" FROM education.groups g
                WHERE ' . self::where('g') . ' AND g.id=CAST(:id AS uuid) FOR UPDATE', [...self::owner($scope), ':id' => $id]);
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['archivedAt'] !== null) {
                throw new EducationError(409, 'group_archived');
            }
            $this->required(
                'UPDATE education.groups g SET name=:name WHERE ' . self::where('g') . '
                AND g.id=CAST(:id AS uuid) RETURNING g.id::text',
                [...self::owner($scope), ':id' => $id, ':name' => $name],
            );
            return $this->group($scope, $id) ?? throw new EducationError(404, 'not_found');
        });
    }

    public function archiveGroup(Scope $scope, string $id): array
    {
        return $this->db->transaction(function () use ($scope, $id): array {
            $this->lockGroup($scope, $id);
            $current = $this->one('SELECT g.id::text,g.archived_at::text AS "archivedAt" FROM education.groups g
                WHERE ' . self::where('g') . ' AND g.id=CAST(:id AS uuid) FOR UPDATE', [...self::owner($scope), ':id' => $id]);
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['archivedAt'] !== null) {
                return $this->group($scope, $id) ?? throw new EducationError(404, 'not_found');
            }
            $scheduled = (int) $this->db->createCommand(
                "SELECT count(*) FROM education.lessons l WHERE " . self::where('l')
                . " AND l.group_id=CAST(:id AS uuid) AND l.status='scheduled'",
                [...self::owner($scope), ':id' => $id],
            )->queryScalar();
            if ($scheduled > 0) {
                throw new EducationError(409, 'group_has_scheduled_lessons');
            }
            $this->required(
                'UPDATE education.groups g SET archived_at=now() WHERE ' . self::where('g') . '
                AND g.id=CAST(:id AS uuid) RETURNING g.id::text',
                [...self::owner($scope), ':id' => $id],
            );
            return $this->group($scope, $id) ?? throw new EducationError(404, 'not_found');
        });
    }

    public function groupStudents(Scope $scope, string $groupId, int $offset): array
    {
        return $this->all(
            'SELECT s.id::text,s.person_id::text AS "personId",s.created_at::text AS "createdAt"
            FROM education.group_students gs JOIN education.students s ON s.id=gs.student_id
            WHERE gs.organization_id=CAST(:org AS uuid) AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id)
            AND gs.group_id=CAST(:group AS uuid) ORDER BY s.created_at,s.id LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':group' => $groupId, ':offset' => $offset],
        );
    }

    public function students(Scope $scope, int $offset): array
    {
        return $this->all(
            'SELECT s.id::text,s.person_id::text AS "personId",s.created_at::text AS "createdAt"
            FROM education.students s WHERE ' . self::where('s') . ' ORDER BY s.created_at,s.id LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':offset' => $offset],
        );
    }

    public function enrollStudent(Scope $scope, string $personId, string $groupId, ClockInterface $clock, ?string $expectedStudentId = null): array
    {
        return $this->db->transaction(function () use ($scope, $personId, $groupId, $clock, $expectedStudentId): array {
            $this->lockGroup($scope, $groupId);
            $group = $this->group($scope, $groupId);
            if ($group === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($group['archivedAt'] !== null) {
                throw new EducationError(409, 'group_archived');
            }
            $student = $this->required(
                'INSERT INTO education.students(organization_id,owner_account_id,person_id)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid))
                ON CONFLICT(organization_id,owner_account_id,person_id) DO UPDATE SET person_id=EXCLUDED.person_id
                RETURNING id::text,person_id::text AS "personId"',
                [...self::owner($scope), ':person' => $personId],
            );
            if ($expectedStudentId !== null && $student['id'] !== $expectedStudentId) {
                throw new EducationError(409, 'group_owner_mismatch');
            }
            $params = [...self::owner($scope), ':student' => (string) $student['id'], ':group' => $groupId];
            $this->db->createCommand('INSERT INTO education.group_students(group_id,student_id,organization_id,owner_account_id)
                VALUES(CAST(:group AS uuid),CAST(:student AS uuid),CAST(:org AS uuid),CAST(:actor AS uuid)) ON CONFLICT DO NOTHING', $params)->execute();
            $this->addFutureAttendance($scope, (string) $student['id'], $groupId, self::attendanceInstant($clock));
            return $student;
        });
    }

    public function removeGroupStudent(Scope $scope, string $groupId, string $studentId, ClockInterface $clock): void
    {
        $this->db->transaction(function () use ($scope, $groupId, $studentId, $clock): void {
            $this->lockGroup($scope, $groupId);
            $group = $this->group($scope, $groupId);
            if ($group === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($group['archivedAt'] !== null) {
                throw new EducationError(409, 'group_archived');
            }
            $student = $this->required(
                'SELECT s.person_id::text AS "personId" FROM education.students s WHERE ' . self::where('s') . ' AND s.id=CAST(:student AS uuid)',
                [...self::owner($scope), ':student' => $studentId],
            );
            $removed = $this->db->createCommand(
                'DELETE FROM education.group_students gs WHERE gs.organization_id=CAST(:org AS uuid)
                AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id) AND gs.group_id=CAST(:group AS uuid)
                AND gs.student_id=CAST(:student AS uuid)',
                [...self::owner($scope), ':group' => $groupId, ':student' => $studentId],
            )->execute();
            if ($removed === 0) {
                return;
            }
            $this->deleteFutureAttendance($scope, $studentId, $groupId, self::attendanceInstant($clock));
            $this->chat->revokeContextAccess(
                $scope->organizationId,
                'group',
                $groupId,
                (string) $student['personId'],
                $scope->actor(),
                $scope->personId,
            );
        });
    }

    public function transferStudent(Scope $scope, string $sourceGroupId, string $targetGroupId, string $studentId, ClockInterface $clock): void
    {
        $this->db->transaction(function () use ($scope, $sourceGroupId, $targetGroupId, $studentId, $clock): void {
            if ($sourceGroupId === $targetGroupId) {
                throw new EducationError(422, 'same_group');
            }
            $this->lockGroups($scope, [$sourceGroupId, $targetGroupId]);
            $now = self::attendanceInstant($clock);
            $source = $this->group($scope, $sourceGroupId);
            $target = $this->group($scope, $targetGroupId);
            if ($source === null || $target === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($source['archivedAt'] !== null || $target['archivedAt'] !== null) {
                throw new EducationError(409, 'group_archived');
            }
            $student = $this->required(
                'SELECT s.person_id::text AS "personId" FROM education.students s WHERE ' . self::where('s') . ' AND s.id=CAST(:student AS uuid)',
                [...self::owner($scope), ':student' => $studentId],
            );
            $this->required(
                'SELECT gs.student_id::text FROM education.group_students gs WHERE gs.organization_id=CAST(:org AS uuid)
                AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id) AND gs.group_id=CAST(:group AS uuid)
                AND gs.student_id=CAST(:student AS uuid)',
                [...self::owner($scope), ':group' => $sourceGroupId, ':student' => $studentId],
            );
            $this->db->createCommand(
                'INSERT INTO education.group_students(group_id,student_id,organization_id,owner_account_id)
                VALUES(CAST(:target AS uuid),CAST(:student AS uuid),CAST(:org AS uuid),CAST(:actor AS uuid)) ON CONFLICT DO NOTHING',
                [...self::owner($scope), ':target' => $targetGroupId, ':student' => $studentId],
            )->execute();
            $this->db->createCommand(
                'DELETE FROM education.group_students gs WHERE gs.organization_id=CAST(:org AS uuid)
                AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id) AND gs.group_id=CAST(:source AS uuid)
                AND gs.student_id=CAST(:student AS uuid)',
                [...self::owner($scope), ':source' => $sourceGroupId, ':student' => $studentId],
            )->execute();
            $this->deleteFutureAttendance($scope, $studentId, $sourceGroupId, $now);
            $this->chat->revokeContextAccess(
                $scope->organizationId,
                'group',
                $sourceGroupId,
                (string) $student['personId'],
                $scope->actor(),
                $scope->personId,
            );
            $this->addFutureAttendance($scope, $studentId, $targetGroupId, $now);
        });
    }

    public function groupScheduledLessons(Scope $scope, string $groupId, int $offset): array
    {
        return $this->all(
            self::LESSON . self::where('l') . " AND l.group_id=CAST(:group AS uuid) AND l.status='scheduled'
                ORDER BY l.starts_at,l.id LIMIT 51 OFFSET :offset",
            [...self::owner($scope), ':group' => $groupId, ':offset' => $offset],
        );
    }

    public function groupAttendanceLessons(Scope $scope, string $groupId, string $start, string $end, int $offset): array
    {
        return $this->all(
            self::LESSON . self::where('l') . ' AND l.group_id=CAST(:group AS uuid)
                AND l.starts_at>=CAST(:start AS timestamptz) AND l.starts_at<CAST(:end AS timestamptz)
                ORDER BY l.starts_at,l.id LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':group' => $groupId, ':start' => $start, ':end' => $end, ':offset' => $offset],
        );
    }

    public function lessons(Scope $scope, string $from, string $to): array
    {
        return $this->all(
            self::LESSON . self::where('l') . ' AND l.starts_at>=CAST(:from AS timestamptz)
            AND l.starts_at<CAST(:to AS timestamptz) ORDER BY l.starts_at,l.id LIMIT 501',
            [...self::owner($scope), ':from' => $from, ':to' => $to],
        );
    }

    public function lesson(Scope $scope, string $id): ?array
    {
        return $this->one(self::LESSON . self::where('l') . ' AND l.id=CAST(:id AS uuid)', [...self::owner($scope), ':id' => $id]);
    }

    public function nextLesson(Scope $scope, string $now, bool $currentOnly): ?array
    {
        return $this->one(
            self::LESSON . self::where('l') . " AND l.status='scheduled' AND l.ends_at>CAST(:now AS timestamptz)"
            . ($currentOnly ? ' AND l.starts_at<=CAST(:now AS timestamptz)' : '') . ' ORDER BY l.starts_at,l.id LIMIT 1',
            [...self::owner($scope), ':now' => $now],
        );
    }

    public function createLesson(Scope $scope, array $values): array
    {
        return $this->db->transaction(function () use ($scope, $values): array {
            $this->lockSchedule($scope);
            $this->lockGroup($scope, $values['groupId']);
            $group = $this->group($scope, $values['groupId']);
            if ($group === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($group['archivedAt'] !== null) {
                throw new EducationError(409, 'group_archived');
            }
            $this->assertNoOverlap($scope, $values['startsAt'], $values['endsAt'], null);
            $row = $this->required('INSERT INTO education.lessons(organization_id,owner_account_id,owner_person_id,group_id,title,starts_at,ends_at,location)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),CAST(:group AS uuid),:title,CAST(:start AS timestamptz),CAST(:end AS timestamptz),:location)
                RETURNING id::text', [...self::owner($scope), ':person' => $scope->personId, ':group' => $values['groupId'],
                ':title' => $values['title'], ':start' => $values['startsAt'], ':end' => $values['endsAt'], ':location' => $values['location']]);
            $id = (string) $row['id'];
            $this->db->createCommand(
                'INSERT INTO education.attendance(lesson_id,student_id,organization_id,owner_account_id)
                SELECT CAST(:id AS uuid),student_id,organization_id,owner_account_id FROM education.group_students
                WHERE group_id=CAST(:group AS uuid) AND organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid)',
                [...self::owner($scope), ':id' => $id, ':group' => $values['groupId']],
            )->execute();
            $lesson = $this->lesson($scope, $id) ?? throw new EducationError(409, 'write_not_confirmed');
            $this->parentNotifications->schedule($scope, $lesson, [], true);
            return $lesson;
        });
    }

    public function updateLesson(Scope $scope, string $id, array $values): array
    {
        return $this->db->transaction(function () use ($scope, $id, $values): array {
            $this->lockSchedule($scope);
            $current = $this->one(
                self::LESSON . self::where('l') . ' AND l.id=CAST(:id AS uuid) FOR UPDATE OF l',
                [...self::owner($scope), ':id' => $id],
            );
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['status'] !== 'scheduled') {
                if (self::sameLessonValues($current, $values)) {
                    return $current;
                }
                throw new EducationError(409, 'lesson_locked');
            }
            $previousStudents = $this->db->createCommand(
                'SELECT student_id::text FROM education.attendance
                WHERE lesson_id=CAST(:id AS uuid) AND organization_id=CAST(:org AS uuid)',
                [':id' => $id, ':org' => $scope->organizationId],
            )->queryColumn();
            $groupChanged = $current['groupId'] !== $values['groupId'];
            if ($groupChanged) {
                $this->lockGroup($scope, $values['groupId']);
                $group = $this->group($scope, $values['groupId']);
                if ($group === null) {
                    throw new EducationError(404, 'not_found');
                }
                if ($group['archivedAt'] !== null) {
                    throw new EducationError(409, 'group_archived');
                }
                $recorded = (int) $this->db->createCommand(
                    "SELECT count(*) FROM education.attendance a WHERE " . self::where('a')
                    . " AND a.lesson_id=CAST(:id AS uuid) AND a.status<>'pending'",
                    [...self::owner($scope), ':id' => $id],
                )->queryScalar();
                if ($recorded > 0) {
                    throw new EducationError(409, 'attendance_recorded');
                }
            }
            $this->assertNoOverlap($scope, $values['startsAt'], $values['endsAt'], $id);
            $this->required(
                'UPDATE education.lessons l SET group_id=CAST(:group AS uuid),title=:title,
                starts_at=CAST(:start AS timestamptz),ends_at=CAST(:end AS timestamptz),location=:location
                WHERE ' . self::where('l') . ' AND l.id=CAST(:id AS uuid) RETURNING l.id::text',
                [...self::owner($scope), ':id' => $id, ':group' => $values['groupId'], ':title' => $values['title'],
                    ':start' => $values['startsAt'], ':end' => $values['endsAt'], ':location' => $values['location']],
            );
            if ($groupChanged) {
                $this->db->createCommand(
                    'DELETE FROM education.attendance a WHERE ' . self::where('a') . ' AND a.lesson_id=CAST(:id AS uuid)
                    AND a.student_id NOT IN (SELECT gs.student_id FROM education.group_students gs
                        WHERE gs.organization_id=CAST(:org AS uuid) AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id)
                        AND gs.group_id=CAST(:group AS uuid))',
                    [...self::owner($scope), ':id' => $id, ':group' => $values['groupId']],
                )->execute();
                $this->db->createCommand(
                    'INSERT INTO education.attendance(lesson_id,student_id,organization_id,owner_account_id)
                    SELECT CAST(:id AS uuid),gs.student_id,gs.organization_id,gs.owner_account_id
                    FROM education.group_students gs WHERE gs.organization_id=CAST(:org AS uuid)
                    AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id) AND gs.group_id=CAST(:group AS uuid)
                    ON CONFLICT DO NOTHING',
                    [...self::owner($scope), ':id' => $id, ':group' => $values['groupId']],
                )->execute();
            }
            $lesson = $this->lesson($scope, $id) ?? throw new EducationError(409, 'write_not_confirmed');
            if (!self::sameLessonValues($current, $values)) {
                $this->parentNotifications->schedule($scope, $lesson, $previousStudents);
            }
            return $lesson;
        });
    }

    public function completeLesson(Scope $scope, string $id, string $now): array
    {
        return $this->db->transaction(function () use ($scope, $id, $now): array {
            $updated = $this->one(
                "UPDATE education.lessons l SET status='completed',completed_at=now(),cancelled_at=NULL
                WHERE " . self::where('l') . " AND l.id=CAST(:id AS uuid) AND l.status='scheduled'
                AND l.starts_at<=CAST(:now AS timestamptz) RETURNING l.id::text",
                [...self::owner($scope), ':id' => $id, ':now' => $now],
            );
            if ($updated !== null) {
                return $this->lesson($scope, $id) ?? throw new EducationError(409, 'write_not_confirmed');
            }
            $current = $this->lesson($scope, $id);
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['status'] === 'completed') {
                return $current;
            }
            if ($current['status'] === 'cancelled') {
                throw new EducationError(409, 'invalid_status_transition');
            }
            throw new EducationError(409, 'lesson_not_started');
        });
    }

    public function cancelLesson(Scope $scope, string $id): array
    {
        return $this->db->transaction(function () use ($scope, $id): array {
            $updated = $this->one(
                "UPDATE education.lessons l SET status='cancelled',cancelled_at=now(),completed_at=NULL
                WHERE " . self::where('l') . " AND l.id=CAST(:id AS uuid) AND l.status='scheduled'
                RETURNING l.id::text",
                [...self::owner($scope), ':id' => $id],
            );
            if ($updated !== null) {
                $lesson = $this->lesson($scope, $id) ?? throw new EducationError(409, 'write_not_confirmed');
                $this->parentNotifications->schedule($scope, $lesson);
                return $lesson;
            }
            $current = $this->lesson($scope, $id);
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['status'] === 'cancelled') {
                return $current;
            }
            throw new EducationError(409, 'invalid_status_transition');
        });
    }

    public function attendanceParticipants(Scope $scope, array $lessonIds, ?string $studentId = null): array
    {
        if ($lessonIds === []) {
            return [];
        }
        return $this->all(
            'SELECT l.id::text AS "lessonId",p.id,p."personId",p.status
            FROM education.lessons l CROSS JOIN LATERAL (
                SELECT s.id::text,s.person_id::text AS "personId",a.status,s.created_at
                FROM education.attendance a JOIN education.students s ON s.id=a.student_id
                WHERE a.lesson_id=l.id AND a.organization_id=l.organization_id'
            . ($studentId === null ? '' : ' AND a.student_id=CAST(:student AS uuid)') . '
                ORDER BY s.created_at,s.id LIMIT 501
            ) p WHERE ' . self::where('l') . ' AND l.id IN (' . self::in(':lesson', $lessonIds) . ')
            ORDER BY l.id,p.created_at,p.id',
            [...self::owner($scope), ...self::inParams(':lesson', $lessonIds), ...($studentId === null ? [] : [':student' => $studentId])],
        );
    }

    public function markAttendance(Scope $scope, string $lessonId, string $studentId, string $status, ClockInterface $clock): void
    {
        $this->db->transaction(function () use ($scope, $lessonId, $studentId, $status, $clock): void {
            $this->lockSchedule($scope);
            $before = $this->lesson($scope, $lessonId) ?? throw new EducationError(404, 'not_found');
            $this->lockGroup($scope, (string) $before['groupId']);
            $lesson = $this->required(
                'SELECT l.status,l.starts_at::text AS "startsAt" FROM education.lessons l WHERE ' . self::where('l') . '
                    AND l.id=CAST(:lesson AS uuid) FOR UPDATE OF l',
                [...self::owner($scope), ':lesson' => $lessonId],
            );
            $now = self::attendanceInstant($clock);
            if ($lesson['status'] === 'cancelled') {
                throw new EducationError(409, 'lesson_cancelled');
            }
            if (new DateTimeImmutable((string) $lesson['startsAt']) > new DateTimeImmutable($now)) {
                throw new EducationError(409, 'lesson_not_started');
            }
            $this->required(
                'UPDATE education.attendance a SET status=:status,updated_at=CAST(:now AS timestamptz) WHERE ' . self::where('a') . '
                AND lesson_id=CAST(:lesson AS uuid) AND student_id=CAST(:student AS uuid) RETURNING student_id::text AS id',
                [...self::owner($scope), ':lesson' => $lessonId, ':student' => $studentId, ':status' => $status, ':now' => $now],
            );
        });
    }

    public function events(Scope $scope, string $from, string $to): array
    {
        return $this->all(
            'SELECT e.id::text,e.title,e.kind,e.location,e.starts_at::text AS "startsAt",e.ends_at::text AS "endsAt"
            FROM education.events e WHERE ' . self::where('e') . ' AND starts_at>=CAST(:from AS timestamptz)
            AND starts_at<CAST(:to AS timestamptz) ORDER BY starts_at,id LIMIT 501',
            [...self::owner($scope), ':from' => $from, ':to' => $to],
        );
    }

    public function createEvent(Scope $scope, array $values): array
    {
        return $this->required(
            'INSERT INTO education.events(organization_id,owner_account_id,owner_person_id,title,kind,location,starts_at,ends_at)
            VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),:title,:kind,:location,CAST(:start AS timestamptz),CAST(:end AS timestamptz))
            RETURNING id::text,title,kind,location,starts_at::text AS "startsAt",ends_at::text AS "endsAt"',
            [...self::owner($scope), ':person' => $scope->personId, ':title' => $values['title'], ':kind' => $values['kind'],
                ':location' => $values['location'], ':start' => $values['startsAt'], ':end' => $values['endsAt']],
        );
    }

    public function files(Scope $scope, ?string $lessonId, int $offset): array
    {
        return $this->all('SELECT f.id::text,f.lesson_id::text AS "lessonId",f.name,f.mime,f.size_bytes AS "sizeBytes",f.created_at::text AS "createdAt",
            (SELECT l.status FROM education.lessons l WHERE l.id=f.lesson_id) AS "lessonStatus"
            FROM education.files f WHERE ' . self::where('f') . " AND f.purpose='material'" . ($lessonId === null ? '' : ' AND lesson_id=CAST(:lesson AS uuid)') . '
            ORDER BY f.created_at,f.id LIMIT 51 OFFSET :offset', [...self::owner($scope), ':offset' => $offset,
            ...($lessonId === null ? [] : [':lesson' => $lessonId])]);
    }

    public function file(Scope $scope, string $id): ?array
    {
        if ($scope->studentId !== null) {
            return $this->one(
                'SELECT f.id::text,f.lesson_id::text AS "lessonId",f.name,f.mime,f.purpose,f.size_bytes AS "sizeBytes",
                f.sha256,f.storage_key::text AS "storageKey"
                FROM education.files f JOIN education.lessons l ON l.id=f.lesson_id AND l.organization_id=f.organization_id
                JOIN education.group_students gs ON gs.group_id=l.group_id AND gs.organization_id=l.organization_id
                WHERE f.organization_id=CAST(:org AS uuid) AND f.purpose=\'material\' AND f.id=CAST(:id AS uuid)
                AND gs.student_id=CAST(:student AS uuid)',
                [':org' => $scope->organizationId, ':id' => $id, ':student' => $scope->studentId],
            );
        }
        return $this->one('SELECT f.id::text,f.lesson_id::text AS "lessonId",f.name,f.mime,f.purpose,f.size_bytes AS "sizeBytes",f.sha256,f.storage_key::text AS "storageKey"
            FROM education.files f WHERE ((f.owner_account_id=CAST(:actor AS uuid) AND (f.organization_id=CAST(:org AS uuid) OR f.purpose=\'avatar\')) OR (f.organization_id=CAST(:org AS uuid) AND f.purpose=\'material\' AND EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=f.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))) AND f.id=CAST(:id AS uuid)', [...self::owner($scope), ':id' => $id]);
    }

    public function createFile(Scope $scope, array $values): array
    {
        return $this->required('INSERT INTO education.files(organization_id,owner_account_id,owner_person_id,lesson_id,name,mime,purpose,size_bytes,sha256,storage_key)
            VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),CAST(:lesson AS uuid),:name,:mime,:purpose,:size,:hash,CAST(:key AS uuid))
            RETURNING id::text,name,mime,size_bytes AS "sizeBytes"', [...self::owner($scope), ':person' => $scope->personId,
            ':lesson' => $values['lessonId'], ':name' => $values['name'], ':mime' => $values['mime'], ':purpose' => $values['purpose'],
            ':size' => $values['sizeBytes'], ':hash' => $values['sha256'], ':key' => $values['storageKey']]);
    }

    public function deleteFile(Scope $scope, string $id): array
    {
        return $this->db->transaction(function () use ($scope, $id): array {
            $file = $this->one(
                'SELECT f.id::text,f.lesson_id::text AS "lessonId",f.storage_key::text AS "storageKey"
                FROM education.files f WHERE f.owner_account_id=CAST(:actor AS uuid)
                AND f.organization_id=CAST(:org AS uuid) AND f.purpose=\'material\' AND f.id=CAST(:id AS uuid) FOR UPDATE',
                [...self::owner($scope), ':id' => $id],
            );
            if ($file === null) {
                throw new EducationError(404, 'not_found');
            }
            $lessonId = $file['lessonId'] ?? null;
            if (is_string($lessonId)) {
                $status = $this->db->createCommand(
                    'SELECT l.status FROM education.lessons l WHERE ' . self::where('l') . ' AND l.id=CAST(:id AS uuid) FOR UPDATE',
                    [...self::owner($scope), ':id' => $lessonId],
                )->queryScalar();
                if (!is_string($status)) {
                    throw new EducationError(404, 'not_found');
                }
                if ($status === 'completed') {
                    throw new EducationError(409, 'lesson_locked');
                }
            }
            $this->required(
                'DELETE FROM education.files f WHERE f.owner_account_id=CAST(:actor AS uuid)
                AND f.organization_id=CAST(:org AS uuid) AND f.purpose=\'material\' AND f.id=CAST(:id AS uuid)
                RETURNING f.id::text',
                [...self::owner($scope), ':id' => $id],
            );
            return $file;
        });
    }

    public function profile(Scope $scope): ?array
    {
        return $this->one(
            'SELECT id::text,display_name AS "displayName",avatar_file_id::text AS "avatarFileId"
            FROM education.profiles WHERE account_id=CAST(:actor AS uuid) AND person_id=CAST(:person AS uuid)',
            [':actor' => $scope->accountId, ':person' => $scope->personId],
        );
    }

    public function saveProfile(Scope $scope, ?string $displayName, ?string $avatarFileId): void
    {
        $this->db->createCommand(
            'INSERT INTO education.profiles(account_id,person_id,display_name,avatar_file_id)
            VALUES(CAST(:actor AS uuid),CAST(:person AS uuid),:name,CAST(:file AS uuid))
            ON CONFLICT(account_id) DO UPDATE SET display_name=EXCLUDED.display_name,avatar_file_id=EXCLUDED.avatar_file_id',
            [':actor' => $scope->accountId, ':person' => $scope->personId, ':name' => $displayName, ':file' => $avatarFileId],
        )->execute();
    }

    public function attention(Scope $scope, string $from, string $to): array
    {
        return $this->all(
            'SELECT l.id::text,l.title,count(*) AS "absentCount" FROM education.lessons l
            JOIN education.attendance a ON a.lesson_id=l.id WHERE ' . self::where('l') . " AND a.status='absent'
            AND l.status<>'cancelled' AND l.starts_at>=CAST(:from AS timestamptz) AND l.starts_at<CAST(:to AS timestamptz)
            GROUP BY l.id,l.title,l.starts_at ORDER BY l.starts_at,l.id LIMIT 501",
            [...self::owner($scope), ':from' => $from, ':to' => $to],
        );
    }

    public function lessonReport(Scope $scope, string $lessonId): ?array
    {
        return $this->one(
            'SELECT r.id::text,r.lesson_id::text AS "lessonId",r.topic,r.summary,r.teacher_comment AS "teacherComment",
            r.updated_at::text AS "updatedAt" FROM education.lesson_reports r
            WHERE ' . self::where('r') . ' AND r.lesson_id=CAST(:lesson AS uuid)',
            [...self::owner($scope), ':lesson' => $lessonId],
        );
    }

    public function saveLessonReport(Scope $scope, array $values): array
    {
        return $this->db->transaction(function () use ($scope, $values): array {
            $this->lockLesson($scope, $values['lessonId']);
            $current = $this->one(
                self::LESSON . self::where('l') . ' AND l.id=CAST(:id AS uuid) FOR UPDATE OF l',
                [...self::owner($scope), ':id' => $values['lessonId']],
            );
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['status'] === 'cancelled') {
                throw new EducationError(409, 'lesson_cancelled');
            }
            if ($current['status'] !== 'completed') {
                throw new EducationError(409, 'lesson_not_completed');
            }
            $this->required(
                'INSERT INTO education.lesson_reports(organization_id,owner_account_id,owner_person_id,lesson_id,topic,summary,teacher_comment)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:person AS uuid),CAST(:lesson AS uuid),:topic,:summary,:comment)
                ON CONFLICT(lesson_id,organization_id,owner_account_id) DO UPDATE SET
                topic=EXCLUDED.topic,summary=EXCLUDED.summary,teacher_comment=EXCLUDED.teacher_comment,updated_at=now()
                RETURNING id::text,lesson_id::text AS "lessonId",topic,summary,teacher_comment AS "teacherComment",updated_at::text AS "updatedAt"',
                [...self::owner($scope), ':person' => $scope->personId, ':lesson' => $values['lessonId'],
                    ':topic' => $values['topic'], ':summary' => $values['summary'], ':comment' => $values['teacherComment']],
            );
            return $this->lessonReport($scope, $values['lessonId']) ?? throw new EducationError(409, 'write_not_confirmed');
        });
    }

    public function lessonResults(Scope $scope, string $lessonId): array
    {
        return $this->all(
            'SELECT s.id::text,s.person_id::text AS "personId",
            COALESCE(r.status,\'pending\') AS status,r.comment,r.updated_at::text AS "updatedAt"
            FROM education.attendance a JOIN education.students s ON s.id=a.student_id
            LEFT JOIN education.lesson_results r ON r.lesson_id=a.lesson_id AND r.student_id=a.student_id
            WHERE ' . self::where('a') . ' AND a.lesson_id=CAST(:lesson AS uuid)
            ORDER BY s.created_at,s.id LIMIT 501',
            [...self::owner($scope), ':lesson' => $lessonId],
        );
    }

    public function saveLessonResult(Scope $scope, string $lessonId, string $studentId, string $status, ?string $comment): array
    {
        return $this->db->transaction(function () use ($scope, $lessonId, $studentId, $status, $comment): array {
            $this->lockLesson($scope, $lessonId);
            $current = $this->one(
                self::LESSON . self::where('l') . ' AND l.id=CAST(:id AS uuid) FOR UPDATE OF l',
                [...self::owner($scope), ':id' => $lessonId],
            );
            if ($current === null) {
                throw new EducationError(404, 'not_found');
            }
            if ($current['status'] === 'cancelled') {
                throw new EducationError(409, 'lesson_cancelled');
            }
            if ($current['status'] !== 'completed') {
                throw new EducationError(409, 'lesson_not_completed');
            }
            $this->required(
                'SELECT s.id::text FROM education.students s WHERE ' . self::where('s') . ' AND s.id=CAST(:student AS uuid)',
                [...self::owner($scope), ':student' => $studentId],
            );
            $participant = $this->one(
                'SELECT a.student_id::text AS "studentId" FROM education.attendance a WHERE ' . self::where('a')
                . ' AND a.lesson_id=CAST(:lesson AS uuid) AND a.student_id=CAST(:student AS uuid) FOR UPDATE',
                [...self::owner($scope), ':lesson' => $lessonId, ':student' => $studentId],
            );
            if ($participant === null) {
                throw new EducationError(404, 'not_found');
            }
            $same = $this->one(
                'SELECT r.id::text,r.lesson_id::text AS "lessonId",r.student_id::text AS "studentId",r.status,r.comment,
                    r.updated_at::text AS "updatedAt" FROM education.lesson_results r
                 JOIN LATERAL (SELECT v.revised_by_account_id,v.source_activity_attempt_id
                    FROM education.result_revisions v WHERE v.result_id=r.id AND v.organization_id=r.organization_id
                    ORDER BY v.revised_at DESC,v.id DESC LIMIT 1) latest ON true
                 WHERE r.organization_id=CAST(:org AS uuid) AND r.lesson_id=CAST(:lesson AS uuid) AND r.student_id=CAST(:student AS uuid)
                    AND r.status=:status AND r.comment IS NOT DISTINCT FROM :comment
                    AND latest.revised_by_account_id=CAST(:reviser AS uuid) AND latest.source_activity_attempt_id IS NULL',
                [':org' => $scope->organizationId, ':lesson' => $lessonId, ':student' => $studentId,
                    ':status' => $status, ':comment' => $comment, ':reviser' => $scope->actor()],
            );
            if ($same !== null) {
                return $same;
            }
            $row = $this->required(
                'INSERT INTO education.lesson_results(organization_id,owner_account_id,lesson_id,student_id,status,comment)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:lesson AS uuid),CAST(:student AS uuid),:status,:comment)
                ON CONFLICT(lesson_id,student_id) DO UPDATE SET status=EXCLUDED.status,comment=EXCLUDED.comment,updated_at=now()
                RETURNING id::text,lesson_id::text AS "lessonId",student_id::text AS "studentId",status,comment,updated_at::text AS "updatedAt"',
                [...self::owner($scope), ':lesson' => $lessonId, ':student' => $studentId,
                    ':status' => $status, ':comment' => $comment],
            );
            $this->db->createCommand(
                'INSERT INTO education.result_revisions(organization_id,owner_account_id,result_id,status,comment,revised_by_account_id)
                VALUES(CAST(:org AS uuid),CAST(:actor AS uuid),CAST(:result AS uuid),:status,:comment,CAST(:reviser AS uuid))',
                [...self::owner($scope), ':result' => (string) $row['id'], ':status' => $status, ':comment' => $comment,
                    ':reviser' => $scope->actor()],
            )->execute();
            return $row;
        });
    }

    public function lessonResultRevisions(Scope $scope, string $lessonId, string $studentId): array
    {
        return $this->all(
            'SELECT v.id::text,v.result_id::text AS "resultId",v.status,v.comment,v.revised_at::text AS "revisedAt",
            v.revised_by_account_id::text AS "revisedByAccountId" FROM education.result_revisions v
            JOIN education.lesson_results r ON r.id=v.result_id
            WHERE v.organization_id=CAST(:org AS uuid) AND (v.owner_account_id=CAST(:actor AS uuid)
                OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=r.lesson_id
                    AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND r.lesson_id=CAST(:lesson AS uuid) AND r.student_id=CAST(:student AS uuid)
            ORDER BY v.revised_at,v.id LIMIT 501',
            [...self::owner($scope), ':lesson' => $lessonId, ':student' => $studentId],
        );
    }

    public function journal(
        Scope $scope,
        string $groupId,
        string $from,
        string $to,
        ?string $studentId,
        int $offset,
        ?string $programId = null,
        ?string $resultStatus = null,
    ): array {
        $filters = ' AND l.status=\'completed\' AND l.starts_at>=CAST(:from AS timestamptz) AND l.starts_at<CAST(:to AS timestamptz)';
        $params = [...self::owner($scope), ':group' => $groupId, ':from' => $from, ':to' => $to, ':offset' => $offset];
        if ($programId !== null) {
            $filters .= ' AND EXISTS(SELECT 1 FROM education.group_programs gp WHERE gp.id=l.group_program_id
                AND gp.organization_id=l.organization_id AND gp.program_id=CAST(:program AS uuid))';
            $params[':program'] = $programId;
        }
        if ($studentId !== null || $resultStatus !== null) {
            $filters .= " AND EXISTS(SELECT 1 FROM education.attendance a2
                LEFT JOIN education.lesson_results r2 ON r2.lesson_id=a2.lesson_id AND r2.student_id=a2.student_id
                WHERE a2.lesson_id=l.id AND a2.organization_id=l.organization_id"
                . ($studentId === null ? '' : ' AND a2.student_id=CAST(:student AS uuid)')
                . ($resultStatus === null ? '' : " AND COALESCE(r2.status,'pending')=:resultStatus") . ')';
        }
        if ($studentId !== null) {
            $params[':student'] = $studentId;
        }
        if ($resultStatus !== null) {
            $params[':resultStatus'] = $resultStatus;
        }
        return $this->all(
            self::LESSON . self::where('l') . ' AND l.group_id=CAST(:group AS uuid)' . $filters
            . ' ORDER BY l.starts_at DESC,l.id DESC LIMIT 51 OFFSET :offset',
            $params,
        );
    }

    public function student(Scope $scope, string $id): ?array
    {
        return $this->one(
            'SELECT s.id::text,s.person_id::text AS "personId",s.created_at::text AS "createdAt"
            FROM education.students s WHERE ' . self::where('s') . ' AND s.id=CAST(:id AS uuid)',
            [...self::owner($scope), ':id' => $id],
        );
    }

    public function studentGroups(Scope $scope, string $studentId): array
    {
        return $this->all(
            'SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt" FROM education.groups g
            JOIN education.group_students gs ON gs.group_id=g.id
            WHERE gs.organization_id=CAST(:org AS uuid) AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id)
            AND gs.student_id=CAST(:student AS uuid) ORDER BY g.created_at,g.id',
            [...self::owner($scope), ':student' => $studentId],
        );
    }

    public function studentAttendance(Scope $scope, string $studentId, string $from, string $to, int $offset): array
    {
        return $this->all(
            'SELECT a.lesson_id::text AS "lessonId",l.group_id::text AS "groupId",g.name AS "groupName",
            l.title,l.starts_at::text AS "startsAt",l.status,a.status AS "attendance"
            FROM education.attendance a JOIN education.lessons l ON l.id=a.lesson_id JOIN education.groups g ON g.id=l.group_id
            WHERE a.organization_id=CAST(:org AS uuid) AND (a.owner_account_id=CAST(:actor AS uuid) OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=a.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND a.student_id=CAST(:student AS uuid)
            AND l.starts_at>=CAST(:from AS timestamptz) AND l.starts_at<CAST(:to AS timestamptz)
            ORDER BY l.starts_at DESC,l.id DESC LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':student' => $studentId, ':from' => $from, ':to' => $to, ':offset' => $offset],
        );
    }

    public function studentResults(Scope $scope, string $studentId, int $offset): array
    {
        return $this->all(
            'SELECT r.id::text,r.lesson_id::text AS "lessonId",l.group_id::text AS "groupId",g.name AS "groupName",
            l.title AS "lessonTitle",l.starts_at::text AS "startsAt",
            r.status,r.comment,r.updated_at::text AS "updatedAt"
            FROM education.lesson_results r JOIN education.lessons l ON l.id=r.lesson_id JOIN education.groups g ON g.id=l.group_id
            WHERE r.organization_id=CAST(:org AS uuid) AND (r.owner_account_id=CAST(:actor AS uuid) OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=r.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND r.student_id=CAST(:student AS uuid) AND l.status=\'completed\'
            ORDER BY l.starts_at DESC,l.id DESC LIMIT 51 OFFSET :offset',
            [...self::owner($scope), ':student' => $studentId, ':offset' => $offset],
        );
    }

    public function studentProgress(Scope $scope, string $studentId, string $from, string $to): array
    {
        $results = $this->all(
            'SELECT r.status,count(*) AS "count" FROM education.lesson_results r JOIN education.lessons l ON l.id=r.lesson_id
            WHERE r.organization_id=CAST(:org AS uuid) AND (r.owner_account_id=CAST(:actor AS uuid) OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=r.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND r.student_id=CAST(:student AS uuid) AND l.status=\'completed\' AND r.status<>\'pending\'
            AND l.starts_at>=CAST(:from AS timestamptz) AND l.starts_at<CAST(:to AS timestamptz)
            GROUP BY r.status',
            [...self::owner($scope), ':student' => $studentId, ':from' => $from, ':to' => $to],
        );
        $results = array_column($results, 'count', 'status');
        $attendance = $this->all(
            'SELECT a.status,count(*) AS "count" FROM education.attendance a JOIN education.lessons l ON l.id=a.lesson_id
            WHERE a.organization_id=CAST(:org AS uuid) AND (a.owner_account_id=CAST(:actor AS uuid) OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=a.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND a.student_id=CAST(:student AS uuid) AND l.status<>\'cancelled\' AND a.status<>\'pending\'
            AND l.starts_at>=CAST(:from AS timestamptz) AND l.starts_at<CAST(:to AS timestamptz)
            GROUP BY a.status',
            [...self::owner($scope), ':student' => $studentId, ':from' => $from, ':to' => $to],
        );
        $attendance = array_column($attendance, 'count', 'status');
        return [
            'attendance' => ['present' => (int) ($attendance['present'] ?? 0), 'absent' => (int) ($attendance['absent'] ?? 0)],
            'results' => ['mastered' => (int) ($results['mastered'] ?? 0), 'developing' => (int) ($results['developing'] ?? 0),
                'needs_support' => (int) ($results['needs_support'] ?? 0)],
        ];
    }

    public function journalReports(Scope $scope, array $lessonIds): array
    {
        if ($lessonIds === []) {
            return [];
        }
        return $this->all(
            'SELECT r.id::text,r.lesson_id::text AS "lessonId",r.topic,r.summary,r.teacher_comment AS "teacherComment",
            r.updated_at::text AS "updatedAt" FROM education.lesson_reports r
            WHERE ' . self::where('r') . ' AND r.lesson_id IN (' . self::in(':lesson', $lessonIds) . ')',
            [...self::owner($scope), ...self::inParams(':lesson', $lessonIds)],
        );
    }

    public function journalResults(Scope $scope, array $lessonIds, ?string $studentId): array
    {
        if ($lessonIds === []) {
            return [];
        }
        $params = [...self::owner($scope), ...self::inParams(':lesson', $lessonIds)];
        $studentFilter = '';
        if ($studentId !== null) {
            $studentFilter = ' AND s.id=CAST(:student AS uuid)';
            $params[':student'] = $studentId;
        }
        return $this->all(
            'SELECT a.lesson_id::text AS "lessonId",s.id::text AS "studentId",s.person_id::text AS "personId",
            a.status AS attendance,COALESCE(r.status,\'pending\') AS status,r.comment,r.updated_at::text AS "updatedAt"
            FROM education.attendance a JOIN education.students s ON s.id=a.student_id
            LEFT JOIN education.lesson_results r ON r.lesson_id=a.lesson_id AND r.student_id=a.student_id
            WHERE ' . self::where('a') . ' AND a.lesson_id IN (' . self::in(':lesson', $lessonIds) . ')'
            . $studentFilter . ' ORDER BY s.created_at,s.id',
            $params,
        );
    }

    /** @return list<string> */
    public function studentOrganizations(string $accountId): array
    {
        $rows = $this->all(
            'SELECT organization_id::text AS org FROM education.student_accounts
            WHERE account_id=CAST(:account AS uuid) AND revoked_at IS NULL',
            [':account' => $accountId],
        );
        $result = [];
        /** @var array<string, mixed> $r */
        foreach ($rows as $r) {
            if (isset($r['org']) && is_scalar($r['org'])) {
                $result[] = (string) $r['org'];
            }
        }
        return $result;
    }

    public function studentGroupList(Scope $scope): array
    {
        return $this->all(
            'SELECT g.id::text,g.name,g.archived_at::text AS "archivedAt" FROM education.groups g
            JOIN education.group_students gs ON gs.group_id=g.id
            WHERE gs.student_id=CAST(:student AS uuid) AND gs.organization_id=CAST(:org AS uuid)
            ORDER BY g.created_at,g.id',
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId],
        );
    }

    public function studentMaterials(Scope $scope, string $lessonId): array
    {
        return $this->all(
            'SELECT f.id::text,f.name,f.mime,f.size_bytes AS "sizeBytes",f.created_at::text AS "createdAt"
            FROM education.files f WHERE f.lesson_id=CAST(:lesson AS uuid) AND f.organization_id=CAST(:org AS uuid)
            AND f.purpose=\'material\' ORDER BY f.created_at,f.id',
            [':org' => $scope->organizationId, ':lesson' => $lessonId],
        );
    }

    public function studentByAccount(string $accountId, string $organizationId, string $personId): ?array
    {
        $row = $this->one(
            'SELECT s.id::text,s.person_id::text AS "personId" FROM education.student_accounts sa
            JOIN education.students s ON s.id=sa.student_id AND s.organization_id=sa.organization_id AND s.person_id=sa.person_id
            WHERE sa.account_id=CAST(:account AS uuid) AND sa.organization_id=CAST(:org AS uuid)
            AND s.person_id=CAST(:person AS uuid) AND sa.revoked_at IS NULL',
            [':account' => $accountId, ':org' => $organizationId, ':person' => $personId],
        );
        $id = $row['id'] ?? null;
        $studentPerson = $row['personId'] ?? null;
        return is_string($id) && is_string($studentPerson) ? ['id' => $id, 'personId' => $studentPerson] : null;
    }

    public function studentAccount(Scope $scope, string $studentId): ?array
    {
        return $this->one(
            'SELECT sa.account_id::text AS "accountId",sa.activated_at::text AS "activatedAt",sa.revoked_at::text AS "revokedAt"
            FROM education.student_accounts sa
            WHERE sa.student_id=CAST(:student AS uuid) AND sa.organization_id=CAST(:org AS uuid)
            AND sa.student_id IN (SELECT id FROM education.students WHERE id=CAST(:student AS uuid)
                AND organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid))',
            [...self::owner($scope), ':student' => $studentId],
        );
    }

    public function createStudentInvite(Scope $scope, string $studentId, string $codeHash, string $expiresAt): array
    {
        return $this->required(
            'INSERT INTO education.student_invites(organization_id,owner_account_id,student_id,code_hash,expires_at)
            SELECT s.organization_id,s.owner_account_id,s.id,:code,:expires FROM education.students s
            WHERE ' . self::where('s') . ' AND s.id=CAST(:student AS uuid)
            RETURNING id::text,organization_id::text AS "organizationId",student_id::text AS "studentId",expires_at::text AS "expiresAt"',
            [...self::owner($scope), ':student' => $studentId, ':code' => $codeHash, ':expires' => $expiresAt],
        );
    }

    public function findStudentInvite(string $codeHash): ?array
    {
        return $this->one(
            'SELECT i.id::text,i.organization_id::text AS "organizationId",i.owner_account_id::text AS "ownerAccountId",
            i.student_id::text AS "studentId",i.expires_at::text AS "expiresAt",i.used_at::text AS "usedAt",i.used_account_id::text AS "usedAccountId",
            s.person_id::text AS "personId" FROM education.student_invites i
            JOIN education.students s ON s.id=i.student_id
            WHERE i.code_hash=:hash',
            [':hash' => $codeHash],
        );
    }

    public function activateStudentAccount(string $inviteId, string $studentId, string $organizationId, string $accountId, string $personId): array
    {
        return $this->db->transaction(function () use ($inviteId, $studentId, $organizationId, $accountId, $personId): array {
            $invite = $this->one(
                'SELECT id::text,student_id::text AS "studentId",organization_id::text AS "organizationId",
                expires_at::text AS "expiresAt",used_at::text AS "usedAt" FROM education.student_invites
                WHERE id=CAST(:id AS uuid) FOR UPDATE',
                [':id' => $inviteId],
            );
            if ($invite === null || $invite['studentId'] !== $studentId || $invite['organizationId'] !== $organizationId) {
                throw new EducationError(404, 'not_found');
            }
            if ($invite['usedAt'] !== null || new DateTimeImmutable((string) $invite['expiresAt']) <= new DateTimeImmutable('now')) {
                throw new EducationError(409, 'invite_invalid');
            }
            $linked = $this->one(
                'SELECT student_id::text AS "studentId" FROM education.student_accounts
                WHERE organization_id=CAST(:org AS uuid) AND account_id=CAST(:account AS uuid)',
                [':org' => $organizationId, ':account' => $accountId],
            );
            if ($linked !== null) {
                throw new EducationError(409, 'account_already_linked');
            }
            $this->db->createCommand(
                'UPDATE education.student_invites SET used_at=now(),used_account_id=CAST(:account AS uuid) WHERE id=CAST(:id AS uuid)',
                [':account' => $accountId, ':id' => $inviteId],
            )->execute();
            $this->required(
                'INSERT INTO education.student_accounts(student_id,organization_id,account_id,person_id,activated_at,revoked_at)
                VALUES(CAST(:student AS uuid),CAST(:org AS uuid),CAST(:account AS uuid),CAST(:person AS uuid),now(),NULL)
                ON CONFLICT(student_id,organization_id) DO UPDATE SET
                account_id=EXCLUDED.account_id,person_id=EXCLUDED.person_id,activated_at=now(),revoked_at=NULL
                RETURNING student_id::text AS "studentId",organization_id::text AS "organizationId",account_id::text AS "accountId",
                activated_at::text AS "activatedAt"',
                [':student' => $studentId, ':org' => $organizationId, ':account' => $accountId, ':person' => $personId],
            );
            return ['studentId' => $studentId, 'organizationId' => $organizationId, 'accountId' => $accountId];
        });
    }

    public function revokeStudentAccount(Scope $scope, string $studentId): void
    {
        $this->db->createCommand(
            'UPDATE education.student_accounts sa SET revoked_at=now()
            WHERE sa.student_id=CAST(:student AS uuid) AND sa.organization_id=CAST(:org AS uuid)
            AND sa.student_id IN (SELECT id FROM education.students WHERE id=CAST(:student AS uuid)
                AND organization_id=CAST(:org AS uuid) AND owner_account_id=CAST(:actor AS uuid))',
            [...self::owner($scope), ':student' => $studentId],
        )->execute();
    }

    public function studentSchedule(Scope $scope, string $from, string $to, bool $upcomingOnly = false): array
    {
        $conditions = $upcomingOnly
            ? 'g.archived_at IS NULL AND l.status=\'scheduled\' AND l.ends_at>=CAST(:from AS timestamptz)'
            : 'l.starts_at>=CAST(:from AS timestamptz)';
        return $this->all(
            self::STUDENT_LESSON . ' AND ' . $conditions . ' AND l.starts_at<CAST(:to AS timestamptz)
            ORDER BY l.starts_at,l.id LIMIT 101',
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':from' => $from, ':to' => $to],
        );
    }

    public function studentLessons(Scope $scope, int $offset, bool $withResultsOnly = false): array
    {
        return $this->all(
            self::STUDENT_LESSON . ($withResultsOnly ? ' AND r.status<>\'pending\'' : '') . '
            ORDER BY l.starts_at DESC,l.id DESC LIMIT 51 OFFSET :offset',
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':offset' => $offset],
        );
    }

    public function studentLesson(Scope $scope, string $lessonId): ?array
    {
        return $this->one(
            self::STUDENT_LESSON . ' AND l.id=CAST(:lesson AS uuid)',
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':lesson' => $lessonId],
        );
    }

    public function activityCatalog(): array
    {
        return $this->all(
            'SELECT id::text,code,name,kind,contract_version AS "contractVersion",enabled,config,metrics,required_permission AS "requiredPermission"
            FROM education.activity_definitions WHERE enabled ORDER BY CASE WHEN code=\'platform-typing\' THEN 0 ELSE 1 END,name,code',
            [],
        );
    }

    public function activityDefinition(string $code): ?array
    {
        return $this->one(
            'SELECT id::text,code,name,kind,contract_version AS "contractVersion",enabled,config,metrics,required_permission AS "requiredPermission"
            FROM education.activity_definitions WHERE code=:code',
            [':code' => $code],
        );
    }

    public function studentAssignments(Scope $scope): array
    {
        return $this->all(
            "SELECT * FROM (
                SELECT a.id::text, a.activity_id::text AS \"activityId\", i.plugin_code AS \"activityCode\",
                       i.title AS \"activityName\",
                       CASE WHEN a.target_type = 'group' THEN a.target_id::text ELSE NULL END AS \"groupId\",
                       g.name AS \"groupName\",
                       CASE WHEN a.target_type IN ('student', 'homework') THEN a.target_id::text ELSE :student END AS \"studentId\",
                       a.config_override AS config,
                       a.opens_at::text AS \"opensAt\", a.due_at::text AS \"dueAt\",
                       NULL::jsonb AS completion, a.created_at::text AS \"createdAt\",
                       CASE WHEN EXISTS(SELECT 1 FROM education.homework_recipients r WHERE r.activity_assignment_id = a.id)
                            THEN 'homework' ELSE 'learning' END AS origin
                FROM activity.assignments a
                JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id AND i.deleted_at IS NULL
                LEFT JOIN education.groups g ON a.target_type = 'group' AND g.id = a.target_id AND g.organization_id = a.organization_id
                WHERE a.organization_id = CAST(:org AS uuid)
                  AND a.status = 'ACTIVE'
                  AND a.revoked_at IS NULL
                  AND (
                      (a.target_type IN ('student', 'homework') AND a.target_id = CAST(:student AS uuid))
                      OR (a.target_type = 'person' AND a.target_id = CAST(:person AS uuid))
                      OR (a.target_type = 'group' AND g.archived_at IS NULL AND a.target_id IN (
                          SELECT gs.group_id FROM education.group_students gs
                          WHERE gs.student_id = CAST(:student AS uuid) AND gs.organization_id = CAST(:org AS uuid)
                      ))
                      OR (a.target_type = 'lesson' AND EXISTS (
                          SELECT 1 FROM education.lessons l
                          JOIN education.group_students gs ON gs.group_id = l.group_id AND gs.organization_id = l.organization_id
                          JOIN education.groups lg ON lg.id = l.group_id AND lg.organization_id = l.organization_id
                          WHERE l.id = a.target_id AND l.organization_id = a.organization_id
                            AND gs.student_id = CAST(:student AS uuid) AND lg.archived_at IS NULL AND l.status <> 'cancelled'
                      ))
                      OR a.id IN (
                          SELECT hr.activity_assignment_id FROM education.homework_recipients hr
                          WHERE hr.student_id = CAST(:student AS uuid) AND hr.organization_id = CAST(:org AS uuid)
                            AND hr.activity_assignment_id IS NOT NULL
                      )
                  )
                UNION ALL
                SELECT a.id::text, a.activity_id::text AS \"activityId\", d.code AS \"activityCode\", d.name AS \"activityName\",
                       a.group_id::text AS \"groupId\", g.name AS \"groupName\", a.student_id::text AS \"studentId\",
                       a.config, a.opens_at::text AS \"opensAt\", a.due_at::text AS \"dueAt\", a.completion, a.created_at::text AS \"createdAt\",
                       CASE WHEN EXISTS(SELECT 1 FROM education.homework_recipients r WHERE r.activity_assignment_id=a.id)
                            THEN 'homework' ELSE 'learning' END AS origin
                FROM education.activity_assignments a
                JOIN education.activity_definitions d ON d.id=a.activity_id
                LEFT JOIN education.groups g ON g.id=a.group_id AND g.organization_id=a.organization_id
                WHERE a.organization_id=CAST(:org AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM activity.assignments aa WHERE aa.id = a.id)
                  AND (
                      a.student_id=CAST(:student AS uuid)
                      OR a.group_id IN (SELECT group_id FROM education.group_students
                          WHERE student_id=CAST(:student AS uuid) AND organization_id=CAST(:org AS uuid))
                  )
             ) u ORDER BY \"createdAt\", id",
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':person' => $scope->personId],
        );
    }

    public function studentAttempts(Scope $scope, int $offset, bool $runningOnly = false, bool $publishedOnly = false): array
    {
        $activityScope = $runningOnly
            ? " AND a.state IN ('CREATED', 'IN_PROGRESS') AND (a.expires_at IS NULL OR a.expires_at >= now())
                AND i.deleted_at IS NULL AND i.status <> 'ARCHIVED'
                AND (aa.id IS NULL OR (aa.status = 'ACTIVE' AND aa.revoked_at IS NULL
                    AND (aa.due_at IS NULL OR aa.due_at >= now())))"
            : ($publishedOnly ? " AND a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL" : '');
        $historyScope = $runningOnly ? ' AND FALSE' : ($publishedOnly ? " AND a.status = 'finished' AND a.revoked_at IS NULL" : '');
        return $this->all(
            "SELECT * FROM (
                SELECT a.id::text, a.activity_id::text AS \"activityId\", i.plugin_code AS \"activityCode\",
                       i.title AS \"activityName\",
                       CASE
                           WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN 'revoked'
                           WHEN a.state IN ('EVALUATED', 'COMPLETED') THEN 'finished'
                           WHEN a.state = 'EXPIRED' THEN 'expired'
                           WHEN a.state = 'PENDING_REVIEW' THEN 'pending_review'
                           ELSE 'running'
                       END AS status,
                       'browser' AS source,
                       a.assignment_id::text AS \"assignmentId\",
                       a.started_at::text AS \"startedAt\",
                       COALESCE(a.evaluated_at, a.submitted_at)::text AS \"finishedAt\",
                       COALESCE(
                           NULLIF(result.metrics->>'durationSeconds', '')::int,
                           ROUND(NULLIF(result.metrics->>'elapsedSeconds', '')::numeric)::int
                       ) AS \"durationSeconds\",
                       COALESCE(result.metrics->>'language', a.runtime_config->>'language') AS language,
                       NULLIF(result.metrics->>'wpm', '')::float AS wpm,
                       COALESCE(NULLIF(result.metrics->>'accuracy', '')::numeric, result.percentage)::float AS accuracy,
                       COALESCE(
                           NULLIF(result.metrics->>'errorCount', '')::int,
                           NULLIF(result.metrics->>'errors', '')::int
                       ) AS errors,
                       COALESCE(
                           NULLIF(result.metrics->>'correctAnswers', '')::int,
                           NULLIF(result.metrics->>'correct', '')::int
                       ) AS \"correctAnswers\",
                       COALESCE(
                           NULLIF(result.metrics->>'totalRounds', '')::int,
                           NULLIF(result.metrics->>'total', '')::int
                       ) AS \"totalRounds\",
                       COALESCE(
                           ROUND(result.raw_score)::int,
                           NULLIF(result.metrics->>'score', '')::int
                       ) AS score,
                       result.passed,
                       result.raw_score::float AS \"rawScore\", result.max_score::float AS \"maxScore\",
                       CASE WHEN result.raw_score IS NOT NULL THEN js.educational_grade END AS \"educationalGrade\",
                       CASE WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN a.updated_at::text ELSE NULL END AS \"revokedAt\"
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                LEFT JOIN activity.assignments aa ON aa.id = a.assignment_id AND aa.organization_id = a.organization_id
                LEFT JOIN education.activity_journal_sync js ON js.attempt_id = a.id AND js.organization_id = a.organization_id
                LEFT JOIN LATERAL (
                    SELECT a.evaluation->'metrics' AS metrics, a.percentage, a.raw_score, a.max_score, a.passed
                    WHERE a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL
                ) result ON TRUE
                JOIN education.students s ON s.person_id = a.participant_person_id AND s.organization_id = a.organization_id
                WHERE a.organization_id = CAST(:org AS uuid) AND s.id = CAST(:student AS uuid) {$activityScope}
                UNION ALL
                SELECT a.id::text, a.activity_id::text AS \"activityId\", d.code AS \"activityCode\", d.name AS \"activityName\",
                       a.status, a.source, a.assignment_id::text AS \"assignmentId\",
                       a.started_at::text AS \"startedAt\", a.finished_at::text AS \"finishedAt\",
                       t.duration_seconds AS \"durationSeconds\", COALESCE(t.language, r.metrics->>'language') AS language, t.wpm::float,
                       COALESCE(t.accuracy, (r.metrics->>'accuracy')::numeric)::float AS accuracy, t.errors,
                       (r.metrics->>'correctAnswers')::int AS \"correctAnswers\", (r.metrics->>'totalRounds')::int AS \"totalRounds\",
                       (r.metrics->>'score')::int AS score, r.passed,
                       NULL::float AS \"rawScore\", NULL::float AS \"maxScore\", NULL::varchar AS \"educationalGrade\",
                       a.revoked_at::text AS \"revokedAt\"
                FROM education.activity_attempts a
                JOIN education.activity_definitions d ON d.id = a.activity_id
                LEFT JOIN education.typing_results t ON t.attempt_id = a.id
                LEFT JOIN education.activity_results r ON r.attempt_id = a.id
                WHERE a.organization_id = CAST(:org AS uuid) AND a.student_id = CAST(:student AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM activity.attempts aa WHERE aa.id = a.id AND aa.organization_id = a.organization_id) {$historyScope}
             ) u ORDER BY " . ($publishedOnly ? '"finishedAt" DESC NULLS LAST' : '"startedAt" DESC') . ", id DESC LIMIT 51 OFFSET :offset",
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':offset' => $offset],
        );
    }

    public function studentTypingResults(Scope $scope, int $offset): array
    {
        return $this->all(
            "SELECT * FROM (
                SELECT a.id::text AS \"attemptId\",
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'durationSeconds', '')::int,
                           ROUND(NULLIF(a.evaluation->'metrics'->>'elapsedSeconds', '')::numeric)::int,
                           NULLIF(a.runtime_config->>'timeLimitSeconds', '')::int,
                           0
                       ) AS \"durationSeconds\",
                       COALESCE(a.evaluation->'metrics'->>'language', a.runtime_config->>'language', 'en') AS language,
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'totalTypedChars', '')::int,
                           NULLIF(a.evaluation->'metrics'->>'typedCharacters', '')::int,
                           0
                       ) AS keystrokes,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'correctChars', '')::int, 0) AS \"correctChars\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'errorCount', '')::int, NULLIF(a.evaluation->'metrics'->>'errors', '')::int, 0) AS errors,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'wpm', '')::float, a.raw_score::float, 0) AS wpm,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'accuracy', '')::float, a.percentage::float, 0) AS accuracy,
                       COALESCE(a.evaluated_at, a.submitted_at, a.created_at)::text AS \"createdAt\"
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id
                JOIN education.students s ON s.person_id = a.participant_person_id AND s.organization_id = a.organization_id
                WHERE i.plugin_code = 'platform-typing'
                  AND a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL
                  AND a.organization_id = CAST(:org AS uuid)
                  AND s.id = CAST(:student AS uuid)
                UNION ALL
                SELECT t.attempt_id::text AS \"attemptId\", t.duration_seconds AS \"durationSeconds\", t.language,
                       t.keystrokes, t.correct_chars AS \"correctChars\", t.errors, t.wpm::float, t.accuracy::float, t.created_at::text AS \"createdAt\"
                FROM education.typing_results t
                JOIN education.activity_attempts a ON a.id = t.attempt_id
                WHERE a.status = 'finished' AND a.revoked_at IS NULL
                  AND t.organization_id = CAST(:org AS uuid) AND t.student_id = CAST(:student AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM activity.attempts aa WHERE aa.id = t.attempt_id)
             ) u ORDER BY \"createdAt\" DESC, \"attemptId\" DESC LIMIT 51 OFFSET :offset",
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId, ':offset' => $offset],
        );
    }

    public function bestTyping(Scope $scope): ?array
    {
        return $this->one(
            "SELECT * FROM (
                SELECT a.id::text AS \"attemptId\",
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'durationSeconds', '')::int,
                           ROUND(NULLIF(a.evaluation->'metrics'->>'elapsedSeconds', '')::numeric)::int,
                           NULLIF(a.runtime_config->>'timeLimitSeconds', '')::int,
                           0
                       ) AS \"durationSeconds\",
                       COALESCE(a.evaluation->'metrics'->>'language', a.runtime_config->>'language', 'en') AS language,
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'totalTypedChars', '')::int,
                           NULLIF(a.evaluation->'metrics'->>'typedCharacters', '')::int,
                           0
                       ) AS keystrokes,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'correctChars', '')::int, 0) AS \"correctChars\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'errorCount', '')::int, NULLIF(a.evaluation->'metrics'->>'errors', '')::int, 0) AS errors,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'wpm', '')::float, a.raw_score::float, 0) AS wpm,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'accuracy', '')::float, a.percentage::float, 0) AS accuracy,
                       COALESCE(a.evaluated_at, a.submitted_at, a.created_at)::text AS \"createdAt\"
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id
                JOIN education.students s ON s.person_id = a.participant_person_id AND s.organization_id = a.organization_id
                WHERE i.plugin_code = 'platform-typing'
                  AND a.state IN ('EVALUATED', 'COMPLETED') AND a.results_published_at IS NOT NULL
                  AND a.organization_id = CAST(:org AS uuid)
                  AND s.id = CAST(:student AS uuid)
                UNION ALL
                SELECT t.attempt_id::text AS \"attemptId\", t.duration_seconds AS \"durationSeconds\", t.language,
                       t.keystrokes, t.correct_chars AS \"correctChars\", t.errors, t.wpm::float, t.accuracy::float, t.created_at::text AS \"createdAt\"
                FROM education.typing_results t
                JOIN education.activity_attempts a ON a.id = t.attempt_id
                WHERE a.status = 'finished' AND a.revoked_at IS NULL
                  AND t.organization_id = CAST(:org AS uuid) AND t.student_id = CAST(:student AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM activity.attempts aa WHERE aa.id = t.attempt_id)
             ) u ORDER BY wpm DESC, \"createdAt\" LIMIT 1",
            [':org' => $scope->organizationId, ':student' => (string) $scope->studentId],
        );
    }

    public function assignments(Scope $scope, int $offset): array
    {
        return $this->all(
            "SELECT * FROM (
                SELECT a.id::text, a.activity_id::text AS \"activityId\", i.plugin_code AS \"activityCode\",
                       i.title AS \"activityName\",
                       CASE WHEN a.target_type = 'group' THEN a.target_id::text ELSE NULL END AS \"groupId\",
                       g.name AS \"groupName\",
                       CASE WHEN a.target_type IN ('student', 'homework') THEN a.target_id::text ELSE s.id::text END AS \"studentId\",
                       COALESCE(s.person_id::text, CASE WHEN a.target_type = 'person' THEN a.target_id::text ELSE NULL END) AS \"studentPersonId\",
                       a.config_override AS config,
                       a.opens_at::text AS \"opensAt\", a.due_at::text AS \"dueAt\",
                       NULL::jsonb AS completion, a.created_at::text AS \"createdAt\"
                FROM activity.assignments a
                JOIN activity.items i ON i.id = a.activity_id
                LEFT JOIN education.groups g ON a.target_type = 'group' AND g.id = a.target_id AND g.organization_id = a.organization_id
                LEFT JOIN education.students s ON (
                    (a.target_type IN ('student', 'homework') AND s.id = a.target_id AND s.organization_id = a.organization_id)
                    OR (a.target_type = 'person' AND s.person_id = a.target_id AND s.organization_id = a.organization_id)
                )
                WHERE a.organization_id = CAST(:org AS uuid)
                  AND a.status = 'ACTIVE'
                  AND a.revoked_at IS NULL
                  AND (
                      a.assigned_by_person_id = CAST(:person AS uuid)
                      OR (a.target_type = 'group' AND education.can_teach_group(a.organization_id, CAST(:actor AS uuid), a.target_id))
                      OR (s.id IS NOT NULL AND EXISTS (
                          SELECT 1 FROM education.group_students scope_gs
                          WHERE scope_gs.student_id = s.id AND education.can_teach_group(scope_gs.organization_id, CAST(:actor AS uuid), scope_gs.group_id)
                      ))
                  )
                UNION ALL
                SELECT a.id::text, a.activity_id::text AS \"activityId\", d.code AS \"activityCode\", d.name AS \"activityName\",
                       a.group_id::text AS \"groupId\", g.name AS \"groupName\", a.student_id::text AS \"studentId\", s.person_id::text AS \"studentPersonId\",
                       a.config, a.opens_at::text AS \"opensAt\", a.due_at::text AS \"dueAt\", a.completion, a.created_at::text AS \"createdAt\"
                FROM education.activity_assignments a
                JOIN education.activity_definitions d ON d.id = a.activity_id
                LEFT JOIN education.groups g ON g.id = a.group_id
                LEFT JOIN education.students s ON s.id = a.student_id
                WHERE a.organization_id = CAST(:org AS uuid)
                  AND NOT EXISTS (SELECT 1 FROM activity.assignments aa WHERE aa.id = a.id)
                  AND (a.owner_account_id = CAST(:actor AS uuid)
                      OR education.can_teach_group(a.organization_id, CAST(:actor AS uuid), a.group_id)
                      OR (a.group_id IS NULL AND EXISTS(SELECT 1 FROM education.group_students scope_gs
                          WHERE scope_gs.student_id = a.student_id AND education.can_teach_group(scope_gs.organization_id, CAST(:actor AS uuid), scope_gs.group_id))))
             ) u ORDER BY \"createdAt\" DESC, id DESC LIMIT 51 OFFSET :offset",
            [...self::owner($scope), ':person' => $scope->personId, ':offset' => $offset],
        );
    }

    public function groupActivityResults(Scope $scope, string $groupId, string $activityCode, int $offset, ?string $from = null, ?string $to = null): array
    {
        $engineRange = '';
        $legacyRange = '';
        $params = [...self::owner($scope), ':group' => $groupId, ':code' => $activityCode, ':offset' => $offset];
        if ($from !== null) {
            $engineRange .= ' AND a.started_at >= CAST(:from AS timestamptz)';
            $legacyRange .= ' AND a.started_at >= CAST(:from AS timestamptz)';
            $params[':from'] = $from;
        }
        if ($to !== null) {
            $engineRange .= ' AND a.started_at < CAST(:to AS timestamptz)';
            $legacyRange .= ' AND a.started_at < CAST(:to AS timestamptz)';
            $params[':to'] = $to;
        }

        return $this->all(
            "SELECT * FROM (
                SELECT a.id::text, s.id::text AS \"studentId\", s.person_id::text AS \"personId\",
                       CASE
                           WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN 'revoked'
                           WHEN a.state IN ('EVALUATED', 'COMPLETED', 'EXPIRED') THEN 'finished'
                           ELSE 'running'
                       END AS status,
                       'browser' AS source,
                       a.started_at::text AS \"startedAt\",
                       COALESCE(a.evaluated_at, a.submitted_at)::text AS \"finishedAt\",
                       CASE WHEN a.state IN ('CANCELLED', 'INVALIDATED') THEN a.updated_at::text ELSE NULL END AS \"revokedAt\",
                       COALESCE(
                           NULLIF(a.evaluation->'metrics'->>'durationSeconds', '')::int,
                           ROUND(NULLIF(a.evaluation->'metrics'->>'elapsedSeconds', '')::numeric)::int
                       ) AS \"durationSeconds\",
                       COALESCE(a.evaluation->'metrics'->>'language', a.runtime_config->>'language') AS language,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'totalTypedChars', '')::int, NULLIF(a.evaluation->'metrics'->>'typedCharacters', '')::int) AS keystrokes,
                       NULLIF(a.evaluation->'metrics'->>'correctChars', '')::int AS \"correctChars\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'errorCount', '')::int, NULLIF(a.evaluation->'metrics'->>'errors', '')::int) AS errors,
                       NULLIF(a.evaluation->'metrics'->>'wpm', '')::float AS wpm,
                       COALESCE(a.percentage, NULLIF(a.evaluation->'metrics'->>'accuracy', '')::numeric)::float AS accuracy,
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'correctAnswers', '')::int, NULLIF(a.evaluation->'metrics'->>'correct', '')::int) AS \"correctAnswers\",
                       COALESCE(NULLIF(a.evaluation->'metrics'->>'totalRounds', '')::int, NULLIF(a.evaluation->'metrics'->>'total', '')::int) AS \"totalRounds\",
                       COALESCE(ROUND(a.raw_score)::int, NULLIF(a.evaluation->'metrics'->>'score', '')::int) AS score,
                       a.passed
                FROM activity.attempts a
                JOIN activity.items i ON i.id = a.activity_id
                JOIN education.students s ON s.person_id = a.participant_person_id AND s.organization_id = a.organization_id
                JOIN education.group_students gs ON gs.student_id = s.id AND gs.group_id = CAST(:group AS uuid)
                WHERE a.organization_id = CAST(:org AS uuid)
                  AND i.plugin_code = :code
                  AND gs.organization_id = CAST(:org AS uuid)
                  AND education.can_teach_group(gs.organization_id, CAST(:actor AS uuid), gs.group_id){$engineRange}
                UNION ALL
                SELECT a.id::text, a.student_id::text AS \"studentId\", s.person_id::text AS \"personId\", a.status, a.source,
                       a.started_at::text AS \"startedAt\", a.finished_at::text AS \"finishedAt\", a.revoked_at::text AS \"revokedAt\",
                       t.duration_seconds AS \"durationSeconds\", COALESCE(t.language, r.metrics->>'language') AS language, t.keystrokes, t.correct_chars AS \"correctChars\",
                       COALESCE(t.errors, (r.metrics->>'errors')::int) AS errors, t.wpm::float, COALESCE(t.accuracy, (r.metrics->>'accuracy')::numeric)::float AS accuracy,
                       (r.metrics->>'correctAnswers')::int AS \"correctAnswers\", (r.metrics->>'totalRounds')::int AS \"totalRounds\", (r.metrics->>'score')::int AS score, r.passed
                FROM education.activity_attempts a
                JOIN education.activity_definitions d ON d.id = a.activity_id
                JOIN education.students s ON s.id = a.student_id AND s.organization_id = a.organization_id
                JOIN education.group_students gs ON gs.student_id = a.student_id AND gs.group_id = CAST(:group AS uuid)
                LEFT JOIN education.typing_results t ON t.attempt_id = a.id
                LEFT JOIN education.activity_results r ON r.attempt_id = a.id
                WHERE a.organization_id = CAST(:org AS uuid) AND d.code = :code
                  AND gs.organization_id = CAST(:org AS uuid)
                  AND education.can_teach_group(gs.organization_id, CAST(:actor AS uuid), gs.group_id)
                  AND NOT EXISTS (SELECT 1 FROM activity.attempts aa WHERE aa.id = a.id){$legacyRange}
             ) u ORDER BY \"startedAt\" DESC, id DESC LIMIT 51 OFFSET :offset",
            $params,
        );
    }

    private function lockLesson(Scope $scope, string $lessonId): void
    {
        $this->db->createCommand(
            'SELECT pg_advisory_xact_lock(hashtext(:key))',
            [':key' => 'education.lesson.' . $scope->organizationId . '.' . $scope->accountId . '.' . $lessonId],
        )->queryScalar();
    }

    private function lockSchedule(Scope $scope): void
    {
        $this->db->createCommand(
            'SELECT pg_advisory_xact_lock(hashtext(:key))',
            [':key' => 'education.schedule.' . $scope->organizationId . '.' . $scope->accountId],
        )->queryScalar();
    }

    private function lockGroup(Scope $scope, string $groupId): void
    {
        $this->db->createCommand(
            'SELECT pg_advisory_xact_lock(hashtext(:key))',
            [':key' => 'education.group.' . $scope->organizationId . '.' . $scope->accountId . '.' . $groupId],
        )->queryScalar();
    }

    /** @param list<string> $groupIds */
    private function lockGroups(Scope $scope, array $groupIds): void
    {
        $groupIds = array_values(array_unique($groupIds));
        sort($groupIds, SORT_STRING);
        foreach ($groupIds as $groupId) {
            $this->lockGroup($scope, $groupId);
        }
    }

    private function assertNoOverlap(Scope $scope, string $start, string $end, ?string $excludeId): void
    {
        $sql = "SELECT 1 FROM education.lessons l WHERE " . self::where('l')
            . " AND l.status='scheduled' AND l.starts_at<CAST(:end AS timestamptz)"
            . ' AND l.ends_at>CAST(:start AS timestamptz)';
        $params = [...self::owner($scope), ':start' => $start, ':end' => $end];
        if ($excludeId !== null) {
            $sql .= ' AND l.id<>CAST(:exclude AS uuid)';
            $params[':exclude'] = $excludeId;
        }
        if ($this->db->createCommand($sql . ' LIMIT 1', $params)->queryScalar() !== false) {
            throw new EducationError(409, 'schedule_conflict');
        }
    }

    private function addFutureAttendance(Scope $scope, string $studentId, string $groupId, string $now): void
    {
        $this->db->createCommand(
            'INSERT INTO education.attendance(lesson_id,student_id,organization_id,owner_account_id)
            SELECT l.id,CAST(:student AS uuid),l.organization_id,l.owner_account_id FROM education.lessons l
            WHERE ' . self::where('l') . " AND l.group_id=CAST(:group AS uuid) AND l.starts_at>CAST(:now AS timestamptz)
            AND l.status='scheduled' ON CONFLICT DO NOTHING",
            [...self::owner($scope), ':student' => $studentId, ':group' => $groupId, ':now' => $now],
        )->execute();
    }

    private static function attendanceInstant(ClockInterface $clock): string
    {
        return $clock->now()->format('Y-m-d\TH:i:s.uP');
    }

    private function deleteFutureAttendance(Scope $scope, string $studentId, string $groupId, string $now): void
    {
        $this->db->createCommand(
            'DELETE FROM education.attendance a USING education.lessons l
            WHERE a.lesson_id=l.id AND a.organization_id=CAST(:org AS uuid) AND (a.owner_account_id=CAST(:actor AS uuid) OR EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=a.lesson_id AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id)))
            AND a.student_id=CAST(:student AS uuid) AND l.group_id=CAST(:group AS uuid)
            AND l.status=\'scheduled\' AND l.starts_at>CAST(:now AS timestamptz)',
            [...self::owner($scope), ':student' => $studentId, ':group' => $groupId, ':now' => $now],
        )->execute();
    }

    /**
     * @param array<string,mixed> $current
     * @param array<string,string> $values
     */
    private static function sameLessonValues(array $current, array $values): bool
    {
        return $current['groupId'] === $values['groupId']
            && $current['title'] === $values['title']
            && $current['location'] === $values['location']
            && self::instantKey((string) $current['startsAt']) === self::instantKey($values['startsAt'])
            && self::instantKey((string) $current['endsAt']) === self::instantKey($values['endsAt']);
    }

    private static function instantKey(string $value): string
    {
        try {
            return (new DateTimeImmutable($value))->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u');
        } catch (\Exception) {
            return $value;
        }
    }

    private static function where(string $alias): string
    {
        $own = "$alias.owner_account_id=CAST(:actor AS uuid)";
        $assigned = match ($alias) {
            'g' => "education.can_teach_group($alias.organization_id,CAST(:actor AS uuid),$alias.id)",
            'l' => "education.can_teach_group($alias.organization_id,CAST(:actor AS uuid),$alias.group_id)",
            's' => "EXISTS(SELECT 1 FROM education.group_students scope_gs WHERE scope_gs.student_id=$alias.id
                AND education.can_teach_group(scope_gs.organization_id,CAST(:actor AS uuid),scope_gs.group_id))",
            'a', 'r', 'f' => "EXISTS(SELECT 1 FROM education.lessons scope_l WHERE scope_l.id=$alias.lesson_id
                AND education.can_teach_group(scope_l.organization_id,CAST(:actor AS uuid),scope_l.group_id))",
            default => 'FALSE',
        };
        return "$alias.organization_id=CAST(:org AS uuid) AND ($own OR $assigned)";
    }

    /**
     * @param list<string> $ids
     */
    private static function in(string $prefix, array $ids): string
    {
        return implode(',', array_map(static fn(int $index): string => $prefix . $index, array_keys($ids)));
    }

    /**
     * @param list<string> $ids
     * @return array<non-empty-string,string>
     */
    private static function inParams(string $prefix, array $ids): array
    {
        $params = [];
        foreach ($ids as $index => $id) {
            $params[$prefix . $index] = $id;
        }
        return $params;
    }

    /** @return array{':org':string,':actor':string} */
    private static function owner(Scope $scope): array
    {
        return [':org' => $scope->organizationId, ':actor' => $scope->accountId];
    }
    /**
     * @param array<non-empty-string,string|int|null> $params
     * @return list<array<string,mixed>>
     */
    private function all(string $sql, array $params): array
    {
        $rows = $this->db->createCommand($sql, $params)->queryAll();
        /** @var list<array<string,mixed>> $rows */
        return array_map(self::normalize(...), $rows);
    }

    /**
     * @param array<non-empty-string,string|int|null> $params
     * @return array<string,mixed>|null
     */
    private function one(string $sql, array $params): ?array
    {
        $row = $this->db->createCommand($sql, $params)->queryOne();
        /** @var array<string,mixed>|false $row */
        return is_array($row) ? self::normalize($row) : null;
    }

    /**
     * @param array<non-empty-string,string|int|null> $params
     * @return array<string,mixed>
     */
    private function required(string $sql, array $params): array
    {
        return $this->one($sql, $params) ?? throw new EducationError(404, 'not_found');
    }


    /**
     * @param array<string,mixed> $row
     * @return array<string,mixed>
     */
    private static function normalize(array $row): array
    {
        foreach ($row as $key => $value) {
            if ($key === 'curriculumSnapshot' && is_string($value)) {
                $row[$key] = json_decode($value, true, flags: JSON_THROW_ON_ERROR);
            }
            if (str_ends_with($key, 'At') && is_string($value)) {
                $row[$key] = (new DateTimeImmutable($value))->format('Y-m-d\TH:i:s.uP');
            }
            if (str_ends_with($key, 'Count') || $key === 'sizeBytes') {
                $row[$key] = (int) $value;
            }
            if (($key === 'wpm' || $key === 'accuracy') && is_string($value)) {
                $row[$key] = (float) $value;
            }
        }
        return $row;
    }
}
