<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Core\Rbac\Application\PermissionService;
use App\Core\Time\Application\ClockInterface;
use DateTimeImmutable;

/**
 * Lessons, schedule, timeline, attendance, reports, results, journal and events.
 */
final readonly class EducationLessonService
{
    private const int MAX_SCHEDULE_DAYS = 93;

    public function __construct(
        private EducationStore $store,
        private EducationAccess $access,
        private ClockInterface $clock,
        private PermissionService $permissions,
        private ?CurriculumStore $curriculum = null,
        private ?HomeworkService $homework = null,
    ) {}

    /** @return array<string,mixed> */
    public function groupScheduledLessons(Scope $scope, string $groupId, int $offset): array
    {
        $this->group($scope, $groupId);
        return EducationPage::resourcePage($this->access, $scope, $this->store->groupScheduledLessons($scope, $groupId, $offset), $offset, 'lesson');
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function groupAttendance(Scope $scope, string $groupId, array $query, int $offset): array
    {
        $this->group($scope, $groupId);
        $from = Input::date($query['from'] ?? null);
        $to = Input::date($query['to'] ?? null);
        [$start, $end] = Input::range($from, $to, $scope->timezone);
        if ((new DateTimeImmutable($from))->diff(new DateTimeImmutable($to))->days > 6) {
            throw new EducationError(422, 'invalid_range');
        }
        $page = EducationPage::resourcePage(
            $this->access,
            $scope,
            $this->store->groupAttendanceLessons($scope, $groupId, $start, $end, $offset),
            $offset,
            'lesson',
        );
        $lessonIds = array_map(static fn(array $lesson): string => (string) $lesson['id'], $page['items']);
        $rows = $this->store->attendanceParticipants($scope, $lessonIds);
        $roster = [];
        $byLesson = [];
        foreach ($rows as $row) {
            $lessonId = (string) $row['lessonId'];
            unset($row['lessonId']);
            $byLesson[$lessonId][] = $row;
            if (count($byLesson[$lessonId]) > 500) {
                throw new EducationError(422, 'group_too_large');
            }
            $roster[(string) $row['id']] = ['id' => $row['id'], 'personId' => $row['personId']];
        }
        $names = array_column(EducationPage::namedPeople($this->access, $scope, array_values($roster)), 'name', 'id');
        $page['items'] = array_map(static function (array $lesson) use ($byLesson, $names): array {
            $people = [];
            foreach ($byLesson[(string) $lesson['id']] ?? [] as $row) {
                if (isset($names[(string) $row['id']])) {
                    $people[] = [...$row, 'name' => $names[(string) $row['id']]];
                }
            }
            return ['lesson' => $lesson, 'people' => $people];
        }, $page['items']);
        return [...$page, 'from' => $from, 'to' => $to];
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function schedule(Scope $scope, array $query): array
    {
        $from = Input::date($query['from'] ?? null);
        $to = Input::date($query['to'] ?? null);
        // A selected period of up to three calendar months includes both endpoints.
        [$start, $end] = Input::range($from, $to, $scope->timezone, self::MAX_SCHEDULE_DAYS - 1);
        $lessons = $this->store->lessons($scope, $start, $end);
        $events = $this->store->events($scope, $start, $end);
        if (count($lessons) > 500 || count($events) > 500) {
            throw new EducationError(422, 'range_too_large');
        }
        $lessons = array_values(array_filter($lessons, fn(array $row): bool => $this->access->resourceAllowed($scope->personId, 'lesson', (string) $row['id'])
            && $this->access->resourceAllowed($scope->personId, 'group', (string) $row['groupId'])));
        $events = array_values(array_filter($events, fn(array $row): bool => $this->access->resourceAllowed($scope->personId, 'event', (string) $row['id'])));
        return ['from' => $from, 'to' => $to, 'timezone' => $scope->timezone, 'lessons' => $lessons, 'events' => $events];
    }

    /** @return array<string,mixed> */
    public function timeline(Scope $scope, string $date): array
    {
        $schedule = $this->schedule($scope, ['from' => $date, 'to' => $date]);
        /** @var list<array<string,mixed>> $lessons */
        $lessons = $schedule['lessons'];
        /** @var list<array<string,mixed>> $events */
        $events = $schedule['events'];
        $items = [...array_map(static fn(array $lesson): array => [...$lesson, 'kind' => 'lesson'], $lessons), ...$events];
        usort($items, static fn(array $a, array $b): int => (new DateTimeImmutable((string) $a['startsAt'])) <=> (new DateTimeImmutable((string) $b['startsAt']))
            ?: strcmp((string) $a['id'], (string) $b['id']));
        return ['date' => $date, 'timezone' => $scope->timezone, 'items' => $items];
    }

    /** @return array<string,mixed> */
    public function lesson(Scope $scope, string $id): array
    {
        $this->access->assertResource($scope, 'lesson', $id);
        $lesson = $this->store->lesson($scope, $id) ?? throw new EducationError(404, 'not_found');
        $this->access->assertResource($scope, 'group', (string) $lesson['groupId']);
        return $lesson;
    }

    /** @return array<string,mixed> */
    public function group(Scope $scope, string $id): array
    {
        $this->access->assertResource($scope, 'group', $id);
        return $this->store->group($scope, $id) ?? throw new EducationError(404, 'not_found');
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function groupStudents(Scope $scope, string $id, int $offset, array $query): array
    {
        $this->group($scope, $id);
        return EducationPage::studentsPage(
            $this->access,
            $scope,
            $offset,
            $query,
            fn(int $cursor): array => $this->store->groupStudents($scope, $id, $cursor),
        );
    }

    /** @param array<string,mixed> $group */
    public function assertGroupMutable(array $group): void
    {
        if (($group['archivedAt'] ?? null) !== null) {
            throw new EducationError(409, 'group_archived');
        }
    }

    /** @return array<string,mixed>|null */
    public function nextLesson(Scope $scope, DateTimeImmutable $now, bool $current): ?array
    {
        $lesson = $this->store->nextLesson($scope, $now->format(DATE_ATOM), $current);
        return $lesson === null ? null : $this->lesson($scope, (string) $lesson['id']);
    }

    /** @return array<string,mixed> */
    public function participants(Scope $scope, string $id): array
    {
        $this->lesson($scope, $id);
        $items = $this->store->attendanceParticipants($scope, [$id]);
        if (count($items) > 500) {
            throw new EducationError(422, 'group_too_large');
        }
        return ['items' => EducationPage::namedPeople($this->access, $scope, array_map(static function (array $row): array {
            unset($row['lessonId']);
            return $row;
        }, $items))];
    }

    /** @return array<string,mixed> */
    public function lessonResults(Scope $scope, string $id): array
    {
        $this->lesson($scope, $id);
        $items = $this->store->lessonResults($scope, $id);
        if (count($items) > 500) {
            throw new EducationError(422, 'group_too_large');
        }
        return ['report' => $this->store->lessonReport($scope, $id), 'items' => EducationPage::namedPeople($this->access, $scope, $items)];
    }

    /**
     * @param array<array-key,mixed> $query
     * @return array<string,mixed>
     */
    public function journal(Scope $scope, string $id, array $query): array
    {
        $this->group($scope, $id);
        $offset = Input::page($query['offset'] ?? null);
        $studentId = isset($query['studentId']) && $query['studentId'] !== '' ? Input::uuid($query['studentId']) : null;
        if ($studentId !== null) {
            $this->access->assertResource($scope, 'student', $studentId);
            // A delegated teacher can read this group's historic snapshots after a student leaves the roster.
            if ($this->store->student($scope, $studentId) === null
                && $this->store->journal($scope, $id, '1970-01-01T00:00:00Z', '3000-01-01T00:00:00Z', $studentId, 0) === []) {
                throw new EducationError(404, 'not_found');
            }
        }
        $programId = isset($query['programId']) ? Input::uuid($query['programId']) : null;
        $resultStatus = $query['resultStatus'] ?? null;
        if (!in_array($resultStatus, [null, 'pending', 'mastered', 'developing', 'needs_support'], true)) {
            throw new EducationError(422, 'invalid_input');
        }
        $from = $query['from'] ?? null;
        $to = $query['to'] ?? null;
        if (($from === null) !== ($to === null)) {
            throw new EducationError(422, 'invalid_range');
        }
        [$start, $end] = $from === null
            ? ['1970-01-01T00:00:00+00:00', '3000-01-01T00:00:00+00:00']
            : Input::range(Input::date($from), Input::date($to), $scope->timezone, 370);
        $items = $this->store->journal($scope, $id, $start, $end, $studentId, $offset, $programId, $resultStatus);
        $page = EducationPage::page($items, $offset);
        $items = array_values(array_filter(array_slice($items, 0, 50), fn(array $row): bool =>
        $this->access->resourceAllowed($scope->personId, 'lesson', (string) $row['id'])));
        $page['items'] = $items;
        if ($items === []) {
            return $page;
        }
        $lessonIds = array_map(static fn(array $row): string => (string) $row['id'], $items);
        $reports = [];
        foreach ($this->store->journalReports($scope, $lessonIds) as $report) {
            $reports[(string) $report['lessonId']] = $report;
        }
        $results = [];
        foreach ($this->store->journalResults($scope, $lessonIds, $studentId) as $row) {
            $results[(string) $row['lessonId']][] = $row;
        }
        $homeworkResults = [];
        if ($this->homework !== null && $this->permissions->hasPermission($scope->actor(), 'education.homework.manage')) {
            foreach ($this->homework->journalReviews($scope, $lessonIds, $studentId) as $entry) {
                $personId = (string) $entry['personId'];
                if (!$this->access->resourceAllowed($scope->personId, 'homework', (string) $entry['assignmentId'])
                    || !$this->access->member($personId, $scope->organizationId)
                    || !$this->access->resourceAllowed($personId, 'student', (string) $entry['studentId'])
                    || !$this->access->resourceAllowed($personId, 'homework', (string) $entry['assignmentId'])) {
                    continue;
                }
                $name = $this->access->personName($personId);
                if ($name === null) {
                    continue;
                }
                $lessonId = (string) $entry['lessonId'];
                unset($entry['lessonId'], $entry['personId']);
                $homeworkResults[$lessonId][] = [...$entry, 'name' => $name];
            }
        }
        $page['items'] = array_map(function (array $row) use ($scope, $reports, $results, $homeworkResults): array {
            $id = (string) $row['id'];
            $entries = [];
            foreach ($results[$id] ?? [] as $entry) {
                $personId = (string) $entry['personId'];
                if (
                    !$this->access->member($personId, $scope->organizationId)
                    || !$this->access->resourceAllowed($personId, 'student', (string) $entry['studentId'])
                ) {
                    continue;
                }
                $name = $this->access->personName($personId);
                if ($name === null) {
                    continue;
                }
                $entries[] = [
                    'studentId' => (string) $entry['studentId'],
                    'name' => $name,
                    'status' => (string) $entry['status'],
                    'attendance' => (string) $entry['attendance'],
                    'comment' => $entry['comment'] ?? null,
                ];
            }
            return [...$row, 'report' => $reports[$id] ?? null, 'results' => $entries, 'homeworkResults' => $homeworkResults[$id] ?? []];
        }, $items);
        return $page;
    }

    /** @return array<string,mixed> */
    public function materials(Scope $scope, string $id, int $offset): array
    {
        $this->lesson($scope, $id);
        return EducationPage::resourcePage($this->access, $scope, $this->store->files($scope, $id, $offset), $offset, 'file');
    }

    /** @return array<string,mixed> */
    public function attention(Scope $scope, DateTimeImmutable $now): array
    {
        $date = $now->modify('yesterday')->format('Y-m-d');
        [$from, $to] = Input::range($date, $date, $scope->timezone);
        $items = $this->store->attention($scope, $from, $to);
        if (count($items) > 500) {
            throw new EducationError(422, 'range_too_large');
        }
        return ['date' => $date, 'items' => array_values(array_filter($items, fn(array $row): bool =>
        $this->access->resourceAllowed($scope->personId, 'lesson', (string) $row['id'])))];
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function createLesson(Scope $scope, array $input): array
    {
        Input::only($input, ['groupId', 'title', 'startsAt', 'endsAt', 'location', 'curriculumLessonId']);
        $values = self::eventValues($input);
        $values['groupId'] = Input::uuid($input['groupId'] ?? null);
        $this->assertGroupMutable($this->group($scope, $values['groupId']));
        $lesson = $this->store->createLesson($scope, $values);
        if (isset($input['curriculumLessonId'])) {
            ($this->curriculum ?? throw new EducationError(503, 'curriculum_unavailable'))
                ->bindLesson($scope, (string) $lesson['id'], Input::uuid($input['curriculumLessonId']));
            return $this->store->lesson($scope, (string) $lesson['id']) ?? throw new EducationError(409, 'write_not_confirmed');
        }
        return $lesson;
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function updateLesson(Scope $scope, string $id, array $input): array
    {
        Input::only($input, ['groupId', 'title', 'startsAt', 'endsAt', 'location', 'curriculumLessonId']);
        $values = self::eventValues($input);
        $values['groupId'] = Input::uuid($input['groupId'] ?? null);
        $before = $this->lesson($scope, $id);
        $this->access->assertResource($scope, 'group', $values['groupId']);
        $lesson = $this->store->updateLesson($scope, $id, $values);
        if (array_key_exists('curriculumLessonId', $input) || ($before['groupId'] !== $values['groupId'] && isset($before['curriculumLessonId']))) {
            ($this->curriculum ?? throw new EducationError(503, 'curriculum_unavailable'))
                ->bindLesson($scope, $id, isset($input['curriculumLessonId']) ? Input::uuid($input['curriculumLessonId']) : null);
            return $this->store->lesson($scope, $id) ?? throw new EducationError(409, 'write_not_confirmed');
        }
        return $lesson;
    }

    /** @return array<string,mixed> */
    public function completeLesson(Scope $scope, string $id): array
    {
        $this->lesson($scope, $id);
        return $this->store->completeLesson($scope, $id, $this->clock->now()->format(DATE_ATOM));
    }

    /** @return array<string,mixed> */
    public function cancelLesson(Scope $scope, string $id): array
    {
        $this->lesson($scope, $id);
        return $this->store->cancelLesson($scope, $id);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function saveLessonReport(Scope $scope, string $id, array $input): array
    {
        Input::only($input, ['topic', 'summary', 'teacherComment']);
        $this->lesson($scope, $id);
        return $this->store->saveLessonReport($scope, [
            'lessonId' => $id,
            'topic' => Input::text($input['topic'] ?? null, 240),
            'summary' => Input::text($input['summary'] ?? null, 4000),
            'teacherComment' => EducationPage::optionalText($input['teacherComment'] ?? null, 4000),
        ]);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function saveLessonResult(Scope $scope, string $id, string $studentId, array $input): array
    {
        Input::only($input, ['status', 'comment']);
        $lesson = $this->lesson($scope, $id);
        $status = Input::text($input['status'] ?? null, 20);
        if (!in_array($status, ['pending', 'mastered', 'developing', 'needs_support'], true)) {
            throw new EducationError(422, 'invalid_input');
        }
        if ($lesson['status'] !== 'completed') {
            throw new EducationError(409, $lesson['status'] === 'cancelled' ? 'lesson_cancelled' : 'lesson_not_completed');
        }
        $this->access->assertResource($scope, 'student', $studentId);
        if (EducationPage::namedPeople($this->access, $scope, $this->store->attendanceParticipants($scope, [$id], $studentId)) === []) {
            throw new EducationError(404, 'not_found');
        }
        return $this->store->saveLessonResult($scope, $id, $studentId, $status, EducationPage::optionalText($input['comment'] ?? null, 1000));
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function createEvent(Scope $scope, array $input): array
    {
        Input::only($input, ['title', 'kind', 'startsAt', 'endsAt', 'location', 'noteText']);
        $values = self::eventValues($input);
        $kind = Input::text($input['kind'] ?? null, 20);
        if (!in_array($kind, ['meeting', 'birthday', 'other', 'note'], true)
            || ($kind !== 'note' && array_key_exists('noteText', $input))) {
            throw new EducationError(422, 'invalid_input');
        }
        return $this->store->createEvent($scope, [
            ...$values, 'kind' => $kind, 'noteText' => Input::text($input['noteText'] ?? '', 4000, false),
        ]);
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function moveNote(Scope $scope, string $id, array $input): array
    {
        Input::only($input, ['previousStartsAt', 'startsAt']);
        if (!$this->access->resourceAllowed($scope->personId, 'event', $id)) {
            throw new EducationError(404, 'not_found');
        }
        return $this->store->moveNote(
            $scope,
            $id,
            Input::instant($input['previousStartsAt'] ?? null),
            Input::instant($input['startsAt'] ?? null),
        );
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,string>
     */
    private static function eventValues(array $input): array
    {
        $start = Input::instant($input['startsAt'] ?? null);
        $end = Input::instant($input['endsAt'] ?? null);
        $seconds = (new DateTimeImmutable($end))->getTimestamp() - (new DateTimeImmutable($start))->getTimestamp();
        if ($seconds <= 0 || $seconds > 86400) {
            throw new EducationError(422, 'invalid_time');
        }
        return [
            'title' => Input::text($input['title'] ?? null, 160),
            'startsAt' => $start,
            'endsAt' => $end,
            'location' => Input::text($input['location'] ?? '', 240, false),
        ];
    }

    /**
     * @param array<array-key,mixed> $input
     * @return array<string,mixed>
     */
    public function attendance(Scope $scope, string $id, string $studentId, array $input): array
    {
        Input::only($input, ['status']);
        $status = Input::text($input['status'] ?? null, 12);
        if (!in_array($status, ['present', 'absent', 'pending'], true)) {
            throw new EducationError(422, 'invalid_input');
        }
        $this->lesson($scope, $id);
        if (EducationPage::namedPeople($this->access, $scope, $this->store->attendanceParticipants($scope, [$id], $studentId)) === []) {
            throw new EducationError(404, 'not_found');
        }
        $this->store->markAttendance($scope, $id, $studentId, $status, $this->clock);
        return ['updated' => true];
    }
}
