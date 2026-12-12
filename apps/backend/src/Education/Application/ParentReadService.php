<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Notifications\Application\NotificationsService;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;
use DateTimeZone;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Read-only projections with an explicit family audience. No documents, answers, peers or service comments. */
final readonly class ParentReadService
{
    public function __construct(
        private ConnectionInterface $db,
        private EducationAccess $access,
        private PermissionService $permissions,
        private CurriculumStore $curriculum,
        private EducationStore $education,
        private ClockInterface $clock,
        private AchievementService $achievements,
        private NotificationsService $notifications,
        private ?FileStore $files = null,
    ) {}

    public function context(AuthenticatedIdentity $identity): array
    {
        $person = $this->access->assertAvailable($identity);
        $active = $this->db->createCommand("SELECT id FROM core.accounts WHERE id=CAST(:account AS uuid) AND person_id=CAST(:person AS uuid)
            AND status='active' AND disabled_at IS NULL AND archived_at IS NULL", [':account' => $identity->accountId,':person' => $person])->queryOne();
        if (!is_array($active)) {
            throw new EducationError(403, 'access_denied');
        }
        if (!$this->permissions->hasPermission($identity->accountId, 'education.parent.use')) {
            throw new EducationError(403, 'access_denied');
        }
        $rows = $this->all("SELECT sg.student_id::text AS id,sg.organization_id::text AS \"organizationId\"
            FROM education.student_guardians sg JOIN education.parent_accounts pa ON pa.organization_id=sg.organization_id
            AND pa.guardian_person_id=sg.guardian_person_id WHERE sg.guardian_person_id=CAST(:person AS uuid)
            AND pa.account_id=CAST(:account AS uuid) AND pa.revoked_at IS NULL AND sg.status='confirmed'
            ORDER BY sg.organization_id,sg.created_at,sg.student_id", [':person' => $person,':account' => $identity->accountId]);
        $children = [];
        foreach ($rows as $row) {
            try {
                $scope = $this->access->parentScope($identity, $row['organizationId'], $row['id']);
                $children[] = $this->child($scope);
            } catch (EducationError $error) {
                if (!in_array($error->status, [403,404], true)) {
                    throw $error;
                }
            }
        }
        // Lifecycle notices remain useful after revoke; no child identifiers, names or data are exposed here.
        $notices = $this->all("SELECT id::text,kind,created_at::text AS \"createdAt\",read_at::text AS \"readAt\"
            FROM notifications.items WHERE person_id=CAST(:person AS uuid) AND parent_student_id IS NOT NULL
            AND archived_at IS NULL AND kind IN
            ('parent_family_revoked','parent_family_invitation_revoked','parent_family_confirmed','parent_family_invited')
            ORDER BY created_at DESC,id DESC LIMIT 20", [':person' => $person]);
        return ['personId' => $person,'displayName' => $this->access->personName($person),'locale' => $identity->locale ?? 'ru-RU',
            'timezone' => $identity->timezone ?? 'UTC','children' => $children,'notices' => $notices];
    }

    public function read(string $operation, ParentScope $scope, array $query = []): array
    {
        // Recheck persisted relationships and live RBAC even if an application caller retained an old scope.
        $scope = $this->access->parentScope(new AuthenticatedIdentity(
            $scope->accountId,
            $scope->personId,
            '',
            [],
            [],
            $scope->locale,
            $scope->timezone,
        ), $scope->organizationId, $scope->studentId);
        $offset = Input::page($query['offset'] ?? null);
        return match ($operation) {
            'child' => $this->child($scope),'home' => $this->home($scope),
            'schedule' => $this->schedule($scope, $query),'diary' => $this->diary($scope, $query, $offset),
            'homework' => $this->homework($scope, $offset),'progress' => $this->progress($scope, $query),
            default => throw new EducationError(404, 'not_found'),
        };
    }

    /** @return array{stream: resource, name: string, mime: string, size: int} */
    public function homeworkMaterialDownload(ParentScope $scope, string $fileId): array
    {
        $this->read('child', $scope);
        Input::uuid($fileId);
        if ($this->files === null) {
            throw new EducationError(503, 'file_store_unavailable');
        }
        $file = $this->db->createCommand(
            "SELECT f.id::text, f.assignment_id::text AS \"assignmentId\", f.name, f.mime, f.sha256, f.size_bytes AS \"sizeBytes\", f.storage_key::text AS \"storageKey\"
             FROM education.homework_files f
             JOIN education.homework_assignments h ON h.id = f.assignment_id AND h.organization_id = f.organization_id
             JOIN education.homework_recipients r ON r.assignment_id = h.id AND r.organization_id = h.organization_id
             WHERE f.id = CAST(:id AS uuid)
               AND f.organization_id = CAST(:org AS uuid)
               AND f.purpose = 'material'
               AND r.student_id = CAST(:student AS uuid)
               AND r.person_id = CAST(:child AS uuid)
               AND h.status IN ('PUBLISHED', 'CLOSED', 'ARCHIVED')
             LIMIT 1",
            [':id' => $fileId, ':org' => $scope->organizationId, ':student' => $scope->studentId, ':child' => $scope->studentPersonId],
        )->queryOne();
        if (!is_array($file) || !$this->allowed($scope, 'homework', (string) $file['assignmentId'])) {
            throw new EducationError(404, 'file_not_found');
        }
        $stream = $this->files->open((string) $file['storageKey'], (int) $file['sizeBytes'], (string) $file['sha256']);
        if (!is_resource($stream)) {
            throw new EducationError(503, 'file_store_unavailable');
        }
        return [
            'stream' => $stream,
            'name' => (string) $file['name'],
            'mime' => (string) $file['mime'],
            'size' => (int) $file['sizeBytes'],
        ];
    }

    private function child(ParentScope $scope): array
    {
        $organization = $this->db->createCommand('SELECT name FROM core.organizations WHERE id=CAST(:id AS uuid)', [':id' => $scope->organizationId])->queryScalar();
        $groups = $this->all('SELECT g.id::text,g.name FROM education.groups g JOIN education.group_students gs ON gs.group_id=g.id
            WHERE gs.organization_id=CAST(:org AS uuid) AND g.organization_id=CAST(:org AS uuid) AND gs.student_id=CAST(:student AS uuid)
            ORDER BY g.created_at,g.id', self::params($scope));
        $groups = array_values(array_filter($groups, fn(array $g): bool => $this->allowed($scope, 'group', $g['id'])));
        return ['id' => $scope->studentId,'personId' => $scope->studentPersonId,'name' => $this->access->personName($scope->studentPersonId),
            'organizationId' => $scope->organizationId,'organizationName' => $organization,'groups' => $groups];
    }

    private function schedule(ParentScope $scope, array $query): array
    {
        [$from,$to,$start,$end] = $this->range($scope, $query);
        $rows = $this->lessons($scope, $start, $end, 0, 101, false, overlapping: true);
        return ['from' => $from,'to' => $to,'timezone' => $scope->timezone,
            'items' => $this->visibleLessons($scope, array_slice($rows, 0, 100)),'truncated' => count($rows) > 100];
    }

    private function diary(ParentScope $scope, array $query, int $offset): array
    {
        [,,$start,$end] = $this->range($scope, $query);
        $page = self::page($this->lessons($scope, $start, $end, $offset, 51, true), $offset);
        $page['items'] = $this->visibleLessons($scope, $page['items']);
        return $page;
    }

    /** @return list<array<string, mixed>> */
    private function lessons(ParentScope $scope, string $start, string $end, int $offset, int $limit, bool $descending, bool $completedOnly = false, bool $overlapping = false): array
    {
        $direction = $descending ? 'DESC' : 'ASC';
        $statusFilter = $completedOnly ? " AND l.status='completed'" : '';
        $startFilter = $overlapping ? 'l.ends_at>CAST(:start AS timestamptz)' : 'l.starts_at>=CAST(:start AS timestamptz)';
        $rows = $this->all(
            "SELECT l.id::text,l.group_id::text AS \"groupId\",g.name AS \"groupName\",l.title,
            l.starts_at::text AS \"startsAt\",l.ends_at::text AS \"endsAt\",l.status,
            CASE WHEN gs.student_id IS NULL THEN '' ELSE l.location END AS location,
            a.status AS attendance,CASE WHEN l.status='completed' THEN COALESCE(r.status,'pending') ELSE 'pending' END AS \"resultStatus\",
            CASE WHEN l.status='completed' THEN r.comment ELSE NULL END AS \"resultComment\",
            CASE WHEN l.status='completed' THEN report.topic ELSE NULL END AS topic,
            CASE WHEN l.status='completed' THEN report.summary ELSE NULL END AS summary
            FROM education.lessons l JOIN education.groups g ON g.id=l.group_id
            JOIN education.attendance a ON a.lesson_id=l.id AND a.student_id=CAST(:student AS uuid) AND a.organization_id=l.organization_id
            LEFT JOIN education.group_students gs ON gs.group_id=l.group_id AND gs.student_id=a.student_id AND gs.organization_id=l.organization_id
            LEFT JOIN education.lesson_results r ON r.lesson_id=l.id AND r.student_id=CAST(:student AS uuid) AND r.organization_id=l.organization_id
            LEFT JOIN education.lesson_reports report ON report.lesson_id=l.id AND report.organization_id=l.organization_id
            WHERE l.organization_id=CAST(:org AS uuid) AND $startFilter AND l.starts_at<CAST(:end AS timestamptz)
            AND (l.status='completed' OR gs.student_id IS NOT NULL)
            $statusFilter ORDER BY l.starts_at $direction,l.id $direction LIMIT :limit OFFSET :offset",
            [...self::params($scope),':start' => $start,':end' => $end,':offset' => $offset,':limit' => $limit],
        );
        return $rows;
    }

    private function visibleLessons(ParentScope $scope, array $rows): array
    {
        return array_values(array_filter($rows, fn(array $row): bool => $this->allowed($scope, 'lesson', $row['id']) && $this->allowed($scope, 'group', $row['groupId'])));
    }

    /** @return array{items:list<array<string, mixed>>,limit:int,offset:int,nextOffset:?int} */
    private function homework(ParentScope $scope, int $offset): array
    {
        $rows = $this->all(
            "SELECT h.id::text,h.title,h.description,h.instructions,h.type,h.due_at::text AS \"dueAt\",h.status,
            COALESCE(s.state,'IN_PROGRESS') AS \"submissionState\",v.submitted_at::text AS \"submittedAt\",
            review.decision AS \"reviewDecision\",review.result_status AS \"reviewResultStatus\",review.comment AS \"reviewComment\",
            review.created_at::text AS \"reviewCreatedAt\"
            FROM education.homework_recipients recipient
            JOIN education.homework_assignments h ON h.id=recipient.assignment_id AND h.organization_id=recipient.organization_id
            LEFT JOIN education.homework_submissions s ON s.recipient_id=recipient.id AND s.organization_id=recipient.organization_id
            LEFT JOIN LATERAL(SELECT sv.id,sv.submitted_at FROM education.homework_submission_versions sv
                WHERE sv.submission_id=s.id AND sv.organization_id=s.organization_id ORDER BY sv.sequence DESC LIMIT 1) v ON true
            LEFT JOIN education.homework_reviews review ON review.submission_version_id=v.id AND review.organization_id=h.organization_id
            WHERE recipient.organization_id=CAST(:org AS uuid) AND recipient.student_id=CAST(:student AS uuid)
            AND recipient.person_id=CAST(:child AS uuid) AND h.status IN ('PUBLISHED','CLOSED','ARCHIVED')
            ORDER BY CASE WHEN h.status='ARCHIVED' THEN 2 WHEN s.state='REVIEWED' THEN 1 ELSE 0 END,
                h.due_at ASC NULLS LAST,h.created_at DESC,h.id LIMIT 51 OFFSET :offset",
            [...self::params($scope),':child' => $scope->studentPersonId,':offset' => $offset],
        );
        $page = self::page($rows, $offset);
        $items = [];
        foreach ($page['items'] as $row) {
            if (!$this->allowed($scope, 'homework', $row['id'])) {
                continue;
            }
            $row['review'] = $row['reviewDecision'] === null ? null : ['decision' => $row['reviewDecision'],'resultStatus' => $row['reviewResultStatus'],
                'comment' => $row['reviewComment'],'createdAt' => $row['reviewCreatedAt']];
            unset($row['reviewDecision'],$row['reviewResultStatus'],$row['reviewComment'],$row['reviewCreatedAt']);
            $row['materials'] = $this->all(
                "SELECT f.id::text, f.name, f.mime, f.size_bytes AS \"sizeBytes\", f.created_at::text AS \"createdAt\"
                 FROM education.homework_files f
                 WHERE f.organization_id = CAST(:org AS uuid)
                   AND f.assignment_id = CAST(:assignment AS uuid)
                   AND f.purpose = 'material'
                 ORDER BY f.created_at ASC, f.id ASC",
                [':org' => $scope->organizationId, ':assignment' => $row['id']],
            );
            $items[] = $row;
        }
        $page['items'] = $items;
        return $page;
    }

    private function attendance(ParentScope $scope, array $query): array
    {
        [,,$start,$end] = $this->range($scope, $query);
        $rows = $this->all("SELECT a.status,l.id::text,l.group_id::text AS \"groupId\" FROM education.attendance a
            JOIN education.lessons l ON l.id=a.lesson_id AND l.organization_id=a.organization_id
            WHERE a.organization_id=CAST(:org AS uuid) AND a.student_id=CAST(:student AS uuid)
            AND l.status='completed' AND l.starts_at>=CAST(:start AS timestamptz) AND l.starts_at<CAST(:end AS timestamptz)
            ", [...self::params($scope),':start' => $start,':end' => $end]);
        $counts = ['present' => 0,'absent' => 0,'pending' => 0,'total' => 0];
        foreach ($rows as $row) {
            if (!$this->allowed($scope, 'lesson', $row['id']) || !$this->allowed($scope, 'group', $row['groupId'])) {
                continue;
            }$counts[$row['status']]++;
            $counts['total']++;
        }
        return $counts;
    }

    private function progress(ParentScope $scope, array $query): array
    {
        // Reuse Curriculum's existing immutable assignment snapshots and actual completed lesson results.
        // This projection scope carries the PARENT actor, never an account belonging to the child.
        $projection = new Scope($scope->organizationId, $scope->accountId, $scope->personId, $scope->locale, $scope->timezone, $scope->studentId);
        $programs = $this->curriculum->progress($projection, null, $scope->studentId)['programs'];
        $programs = array_values(array_filter($programs, fn(array $p): bool => $this->allowed($scope, 'group', $p['groupId'])
            && $this->allowed($scope, 'program', $p['programId'])));
        $counts = ['total' => 0,'submitted' => 0,'reviewed' => 0,'returned' => 0];
        $facts = $this->all("SELECT h.id::text,COALESCE(s.state,'IN_PROGRESS') AS state FROM education.homework_recipients r
            JOIN education.homework_assignments h ON h.id=r.assignment_id AND h.organization_id=r.organization_id
            LEFT JOIN education.homework_submissions s ON s.recipient_id=r.id
            WHERE r.organization_id=CAST(:org AS uuid) AND r.student_id=CAST(:student AS uuid)
            AND h.status IN ('PUBLISHED','CLOSED','ARCHIVED')", self::params($scope));
        foreach ($facts as $fact) {
            if (!$this->allowed($scope, 'homework', $fact['id'])) {
                continue;
            }$counts['total']++;
            if (in_array($fact['state'], ['SUBMITTED','RESUBMITTED','REVIEWED','RETURNED'], true)) {
                $counts['submitted']++;
            }
            if ($fact['state'] === 'REVIEWED') {
                $counts['reviewed']++;
            }if ($fact['state'] === 'RETURNED') {
                $counts['returned']++;
            }
        }
        $activities = array_values(array_filter(
            $this->education->studentAttempts($projection, 0, publishedOnly: true),
            function (array $attempt) use ($scope): bool {
                $id = $attempt['id'] ?? null;
                return is_string($id) && $this->allowed($scope, 'attempt', $id);
            },
        ));
        [$from,$to,$start,$end] = $this->range($scope, $query);
        $games = $this->achievements->progressForStudent(
            $scope->organizationId,
            $scope->studentId,
            $start,
            $end,
            null,
            fn(string $type, string $id): bool => $this->allowed($scope, $type, $id),
        );
        return ['programs' => $programs,'attendance' => $this->attendance($scope, $query),'homework' => $counts,
            'typing' => array_map(static fn(array $row): array => array_intersect_key($row, array_flip(['attemptId','wpm','accuracy','createdAt','language','durationSeconds','keystrokes','correctChars','errors'])), array_slice($games['typing']['history'], 0, 50)),'activities' => array_slice($activities, 0, 50),
            'achievements' => $games['achievements'],'activityProgress' => $games];
    }

    private function home(ParentScope $scope): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone));
        $range = ['from' => $now->format('Y-m-d'),'to' => $now->modify('+30 days')->format('Y-m-d')];
        $schedule = $this->schedule($scope, $range)['items'];
        $next = null;
        foreach ($schedule as $lesson) {
            if ($lesson['status'] === 'scheduled' && new DateTimeImmutable($lesson['endsAt']) > $now) {
                $next = $lesson;
                break;
            }
        }
        $month = ['from' => $now->modify('first day of this month')->format('Y-m-d'),'to' => $now->modify('last day of this month')->format('Y-m-d')];
        $diary = $this->visibleLessons($scope, $this->lessons($scope, '1970-01-01T00:00:00Z', $now->modify('+1 day')->format(DATE_ATOM), 0, 51, true, true));
        $results = array_values(array_filter($diary, static fn(array $l): bool => $l['status'] === 'completed' && $l['resultStatus'] !== 'pending'));
        $identity = new AuthenticatedIdentity($scope->accountId, $scope->personId, '', [], [], $scope->locale, $scope->timezone);
        $unread = $this->notifications->inboxUnreadCount($identity, $scope->organizationId, $scope->studentId);
        $upcomingAssessments = $this->all(
            "SELECT DISTINCT aa.id::text, i.id::text AS \"activityId\", i.title, i.plugin_code AS \"pluginCode\",
                    aa.due_at::text AS \"dueAt\", aa.opens_at::text AS \"opensAt\", aa.status
             FROM activity.assignments aa
             JOIN activity.items i ON i.id = aa.activity_id AND i.deleted_at IS NULL
             WHERE aa.organization_id = CAST(:org AS uuid)
               AND aa.status = 'ACTIVE'
               AND (aa.due_at IS NULL OR aa.due_at >= now())
               AND (
                   (aa.target_type = 'student' AND aa.target_id = CAST(:student AS uuid))
                   OR (aa.target_type = 'person' AND aa.target_id = CAST(:studentPerson AS uuid))
                   OR (aa.target_type = 'group' AND EXISTS (
                       SELECT 1 FROM education.group_students gs
                       JOIN education.groups g ON g.id = gs.group_id AND g.organization_id = gs.organization_id
                       WHERE gs.organization_id = CAST(:org AS uuid)
                         AND gs.student_id = CAST(:student AS uuid)
                         AND gs.group_id = aa.target_id
                         AND g.archived_at IS NULL
                   ))
               )
             ORDER BY \"dueAt\" ASC NULLS LAST
             LIMIT 5",
            [':org' => $scope->organizationId, ':student' => $scope->studentId, ':studentPerson' => $scope->studentPersonId],
        );
        $activityResults = array_values(array_filter(
            $this->all(
                "SELECT a.id::text, a.activity_id::text AS \"activityId\", i.plugin_code AS \"activityCode\",
                        i.title AS \"activityName\", 'finished' AS status, a.assignment_id::text AS \"assignmentId\",
                        a.started_at::text AS \"startedAt\", COALESCE(a.evaluated_at, a.submitted_at)::text AS \"finishedAt\",
                        a.raw_score::float AS \"rawScore\", a.max_score::float AS \"maxScore\",
                        a.percentage::float AS accuracy, a.passed,
                        js.educational_grade AS \"educationalGrade\"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.deleted_at IS NULL
                 LEFT JOIN education.activity_journal_sync js ON js.attempt_id = a.id AND js.organization_id = a.organization_id
                 WHERE a.organization_id = CAST(:org AS uuid)
                   AND a.participant_person_id = CAST(:studentPerson AS uuid)
                   AND a.state IN ('EVALUATED', 'COMPLETED')
                   AND a.results_published_at IS NOT NULL
                 ORDER BY \"finishedAt\" DESC NULLS LAST, a.id DESC
                 LIMIT 5",
                [':org' => $scope->organizationId, ':studentPerson' => $scope->studentPersonId],
            ),
            fn(array $a): bool => $this->allowed($scope, 'attempt', (string) $a['id']),
        ));
        return ['child' => $this->child($scope),'nextLesson' => $next,'results' => array_slice($results, 0, 5),
            'homework' => array_slice($this->homework($scope, 0)['items'], 0, 5),'attendance' => $this->attendance($scope, $month),
            'upcomingAssessments' => $upcomingAssessments, 'activityResults' => $activityResults,
            'unreadCount' => $unread];
    }

    /** @return array{string, string, string, string} */
    private function range(ParentScope $scope, array $query): array
    {
        $now = $this->clock->now()->setTimezone(new DateTimeZone($scope->timezone));
        $from = Input::date($query['from'] ?? $now->modify('first day of this month')->format('Y-m-d'));
        $to = Input::date($query['to'] ?? $now->modify('last day of this month')->format('Y-m-d'));
        [$start,$end] = Input::range($from, $to, $scope->timezone);
        return[$from,$to,$start,$end];
    }
    private function allowed(ParentScope $scope, string $type, string $id): bool
    {
        return $this->access->resourceAllowed($scope->personId, $type, $id) && $this->access->resourceAllowed($scope->studentPersonId, $type, $id);
    }
    private static function params(ParentScope $scope): array
    {
        return[':org' => $scope->organizationId,':student' => $scope->studentId];
    }
    /**
     * @template T
     * @param list<T> $items
     * @return array{items:list<T>,limit:int,offset:int,nextOffset:?int}
     */
    private static function page(array $items, int $offset): array
    {
        return['items' => array_slice($items, 0, 50),'limit' => 50,'offset' => $offset,'nextOffset' => count($items) > 50 ? $offset + 50 : null];
    }

    /** @return list<array<string, mixed>> */
    private function all(string $sql, array $params): array
    {
        $items = [];
        foreach ($this->db->createCommand($sql, $params)->queryAll() as $row) {
            $item = [];
            foreach ($row as $key => $value) {
                if (is_string($key)) {
                    $item[$key] = str_ends_with($key, 'At') && is_string($value)
                        ? ParentFamily::instant($value)
                        : $value;
                }
            }
            $items[] = $item;
        }
        return $items;
    }
}
