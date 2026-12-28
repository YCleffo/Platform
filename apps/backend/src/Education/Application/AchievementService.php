<?php

declare(strict_types=1);

namespace App\Education\Application;

use App\Activity\Application\ActivityOverview;
use App\Activity\Application\ActivityPayload;
use App\Activity\Application\ActivityPluginAvailability;
use App\Activity\Application\ActivityReadProjection;
use Yiisoft\Db\Connection\ConnectionInterface;

/** Confirmed source records are the only inputs. No client score or award command exists. */
final readonly class AchievementService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityResultView $results,
        private ActivityPluginAvailability $activityPlugins,
        private ActivityOverview $overview,
    ) {}

    public function recordAttempt(Scope $scope, string $attemptId): void
    {
        $this->db->transaction(function () use ($scope, $attemptId): void {
            $id = Input::uuid($attemptId);
            $attempts = ActivityReadProjection::achievementInputs($scope->organizationId);
            $row = $this->db->createCommand(
                'SELECT a.id::text, s.id::text AS "studentId", a.state,
                        a.finished_at AS "finishedAt", a.plugin_code AS code, a.runtime_config AS config
                 FROM (' . $attempts->sql . ') a
                 JOIN education.students s ON s.person_id = a.participant_person_id AND s.organization_id = a.organization_id
                 WHERE a.id = CAST(:id AS uuid)
                   AND a.organization_id = CAST(:org AS uuid)
                   AND s.id = CAST(:student AS uuid)',
                [...$attempts->params, ':id' => $id, ':org' => $scope->organizationId, ':student' => $scope->studentId],
            )->queryOne();

            if (!is_array($row)) {
                throw new EducationError(404, 'not_found');
            }
            $this->lock($scope->organizationId, (string) $row['studentId']);
            if (in_array((string) $row['state'], ['CANCELLED', 'INVALIDATED'], true)) {
                $this->reconcile($scope->organizationId, (string) $row['studentId']);
                return;
            }
            if (!in_array((string) $row['state'], ['EVALUATED', 'COMPLETED', 'EXPIRED'], true)) {
                throw new EducationError(409, 'attempt_not_finished');
            }
            $result = $this->results->forAttempt($scope->organizationId, $id, publishedOnly: true);
            if ($result !== null) {
                $this->event(
                    $scope->organizationId,
                    (string) $row['studentId'],
                    'attempt',
                    $id,
                    (string) $row['finishedAt'],
                    ['activityCode' => (string) $row['code'], 'config' => Input::json($row['config']), 'result' => $result],
                );
            }
            $this->reconcile($scope->organizationId, (string) $row['studentId']);
        });
    }

    /** Called after persisted teacher review/return, inside the same Education mutation. */
    public function recordHomework(Scope $scope, string $submissionId): void
    {
        $this->db->transaction(function () use ($scope, $submissionId): void {
            $row = $this->db->createCommand(
                'SELECT s.id::text,s.state,h.id::text AS "homeworkId",r.student_id::text AS "studentId",h.author_account_id::text AS author,
                latest.decision,latest.created_at::text AS "reviewedAt" FROM education.homework_submissions s
                JOIN education.homework_recipients r ON r.id=s.recipient_id AND r.organization_id=s.organization_id
                JOIN education.homework_assignments h ON h.id=r.assignment_id AND h.organization_id=r.organization_id
                LEFT JOIN LATERAL(SELECT v.id,rv.decision,rv.created_at FROM education.homework_submission_versions v
                    LEFT JOIN education.homework_reviews rv ON rv.submission_version_id=v.id
                    WHERE v.submission_id=s.id ORDER BY v.sequence DESC LIMIT 1) latest ON true
                WHERE s.id=CAST(:id AS uuid) AND s.organization_id=CAST(:org AS uuid)
                AND (h.author_account_id=CAST(:actor AS uuid) OR education.can_teach_group(h.organization_id,CAST(:actor AS uuid),h.group_id)
                    OR (h.group_id IS NULL AND EXISTS(SELECT 1 FROM education.group_students gs WHERE gs.student_id=r.student_id
                        AND gs.organization_id=r.organization_id AND education.can_teach_group(gs.organization_id,CAST(:actor AS uuid),gs.group_id))))',
                [':id' => Input::uuid($submissionId), ':org' => $scope->organizationId, ':actor' => $scope->actor()],
            )->queryOne();
            if (!is_array($row)) {
                throw new EducationError(404, 'not_found');
            }
            $this->lock($scope->organizationId, (string) $row['studentId']);
            if ($row['state'] === 'REVIEWED' && $row['decision'] === 'accepted') {
                $this->event($scope->organizationId, (string) $row['studentId'], 'homework', $submissionId, (string) $row['reviewedAt'], ['accepted' => true, 'homeworkId' => $row['homeworkId']]);
            }
            $this->reconcile($scope->organizationId, (string) $row['studentId']);
        });
    }

    /** Trusted module caller only, after its teacher revoke authorization has succeeded. */
    public function reconcileForStudent(string $organizationId, string $studentId): void
    {
        $this->db->transaction(function () use ($organizationId, $studentId): void {
            $this->lock($organizationId, $studentId);
            $this->reconcile($organizationId, $studentId);
        });
    }

    public function studentForAttemptHistory(string $organizationId, string $attemptId): ?string
    {
        $students = $this->db->createCommand(
            "SELECT DISTINCT student_id::text FROM education.achievement_events
             WHERE organization_id=CAST(:org AS uuid) AND source_type='attempt' AND source_id=CAST(:attempt AS uuid)
             ORDER BY 1",
            [':org' => $organizationId, ':attempt' => $attemptId],
        )->queryColumn();
        return ActivityPayload::stringList($students)[0] ?? null;
    }

    private function event(string $org, string $student, string $type, string $source, string $at, array $payload): void
    {
        $this->db->createCommand(
            'INSERT INTO education.achievement_events(organization_id,student_id,source_type,source_id,occurred_at,payload)
            VALUES(CAST(:org AS uuid),CAST(:student AS uuid),:type,CAST(:source AS uuid),CAST(:at AS timestamptz),CAST(:payload AS jsonb))
            ON CONFLICT(organization_id,student_id,source_type,source_id) DO UPDATE SET payload=EXCLUDED.payload
            WHERE education.achievement_events.source_type=\'attempt\'
              AND education.achievement_events.payload IS DISTINCT FROM EXCLUDED.payload',
            [':org' => $org, ':student' => $student, ':type' => $type, ':source' => $source, ':at' => $at, ':payload' => json_encode($payload, JSON_THROW_ON_ERROR)],
        )->execute();
    }

    private function lock(string $org, string $student): void
    {
        $this->db->createCommand('SELECT pg_advisory_xact_lock(hashtextextended(:key,0))', [':key' => 'education.achievements.' . $org . '.' . $student])->queryScalar();
    }

    /** Events are not deleted on correction. Current confirmed source validity controls all proofs. */
    private function reconcile(string $org, string $student): void
    {
        $timeline = ActivityReadProjection::attemptTimeline($org);
        $params = [':org' => $org, ':student' => $student];
        $this->db->createCommand(
            'UPDATE education.achievement_events e SET revoked_at=CASE WHEN (
            (e.source_type=\'attempt\' AND (
                EXISTS(SELECT 1 FROM (' . $timeline->sql . ') a
                    JOIN education.students s ON s.person_id=a.participant_person_id AND s.organization_id=a.organization_id
                    WHERE a.id=e.source_id AND a.organization_id=e.organization_id AND s.id=e.student_id
                      AND a.eligible_for_achievement)
            )) OR
            (e.source_type=\'homework\' AND EXISTS(SELECT 1 FROM education.homework_submissions s
                JOIN education.homework_recipients r ON r.id=s.recipient_id WHERE s.id=e.source_id
                AND s.organization_id=e.organization_id AND r.student_id=e.student_id AND s.state=\'REVIEWED\'
                AND (SELECT rv.decision FROM education.homework_submission_versions v LEFT JOIN education.homework_reviews rv ON rv.submission_version_id=v.id
                    WHERE v.submission_id=s.id ORDER BY v.sequence DESC LIMIT 1)=\'accepted\'))
            ) THEN NULL ELSE COALESCE(e.revoked_at,now()) END WHERE e.organization_id=CAST(:org AS uuid) AND e.student_id=CAST(:student AS uuid)',
            [...$timeline->params, ...$params],
        )->execute();
        $events = $this->events($org, $student);
        $defs = $this->definitions();
        foreach ($defs as $definition) {
            $proof = $this->proof($definition, $events);
            $definitionId = $definition['id'];
            if ($proof['event'] === null) {
                $this->db->createCommand(
                    'UPDATE education.achievement_unlocks SET revoked_at=COALESCE(revoked_at,now())
                    WHERE organization_id=CAST(:org AS uuid) AND student_id=CAST(:student AS uuid) AND definition_id=CAST(:definition AS uuid)',
                    [...$params, ':definition' => $definitionId],
                )->execute();
                continue;
            }
            $this->db->createCommand(
                'INSERT INTO education.achievement_unlocks(organization_id,student_id,definition_id,source_event_id)
                VALUES(CAST(:org AS uuid),CAST(:student AS uuid),CAST(:definition AS uuid),CAST(:event AS uuid))
                ON CONFLICT(organization_id,student_id,definition_id) DO UPDATE SET source_event_id=EXCLUDED.source_event_id,revoked_at=NULL',
                [...$params, ':definition' => $definitionId, ':event' => $proof['event']],
            )->execute();
        }
    }

    /** @return array<array-key,array> */
    private function events(string $org, string $student): array
    {
        $rows = $this->db->createCommand(
            'SELECT id::text,source_type AS "sourceType",source_id::text AS "sourceId",occurred_at::text AS "occurredAt",payload
            FROM education.achievement_events WHERE organization_id=CAST(:org AS uuid) AND student_id=CAST(:student AS uuid) AND revoked_at IS NULL
            ORDER BY occurred_at,id',
            [':org' => $org, ':student' => $student],
        )->queryAll();

        return array_map(static fn(array $r): array => [...$r, 'payload' => Input::json($r['payload'])], $rows);
    }

    /**
     * The student feed and both notification paths use the same live source visibility.
     * @param list<string>|null $ids
     * @return list<array{id:string,personId:string,definitionId:string,code:string,ruleVersion:int,name:string,unlockedAt:string,sourceType:string,sourceId:string,eventId:string}>
     */
    public function availableUnlocks(string $organizationId, string $studentId, ?array $ids = null, ?int $limit = null): array
    {
        $timeline = ActivityReadProjection::attemptTimeline($organizationId);
        /** @var list<array{id:string,personId:string,definitionId:string,code:string,ruleVersion:int,name:string,unlockedAt:string,sourceType:string,sourceId:string,eventId:string}> $rows */
        $rows = $this->db->createCommand(
            "SELECT u.id::text, s.person_id::text AS \"personId\", d.id::text AS \"definitionId\", d.name, d.code, d.rule_version AS \"ruleVersion\",
                    u.unlocked_at::text AS \"unlockedAt\", e.id::text AS \"eventId\",
                    e.source_type AS \"sourceType\", e.source_id::text AS \"sourceId\"
             FROM education.achievement_unlocks u
             JOIN education.students s ON s.id = u.student_id AND s.organization_id = u.organization_id
             JOIN education.achievement_definitions d ON d.id = u.definition_id AND d.enabled
             JOIN education.achievement_events e ON e.id = u.source_event_id AND e.organization_id = u.organization_id
                 AND e.student_id = u.student_id AND e.revoked_at IS NULL
             WHERE u.organization_id = CAST(:org AS uuid) AND u.student_id = CAST(:student AS uuid)
               AND u.revoked_at IS NULL
               AND (CAST(:ids AS jsonb) IS NULL OR u.id IN (SELECT jsonb_array_elements_text(CAST(:ids AS jsonb))::uuid))
               AND (e.source_type <> 'attempt' OR e.payload->>'activityCode' IN (
                   SELECT jsonb_array_elements_text(CAST(:plugins AS jsonb))
               ))
               AND NOT EXISTS (
                   SELECT 1 FROM ({$timeline->sql}) a
                   WHERE e.source_type = 'attempt' AND a.id = e.source_id AND a.organization_id = e.organization_id
                     AND NOT a.eligible_for_achievement
               )
             ORDER BY u.unlocked_at DESC, u.definition_id DESC
             LIMIT CAST(:limit AS integer)",
            [
                ...$timeline->params, ':org' => $organizationId, ':student' => $studentId,
                ':ids' => $ids === null ? null : json_encode($ids, JSON_THROW_ON_ERROR),
                ':limit' => $limit,
                ':plugins' => json_encode($this->activityPlugins->enabledCodes($organizationId), JSON_THROW_ON_ERROR),
            ],
        )->queryAll();
        return $rows;
    }

    /** @return list<array<string, mixed>> */
    public function recentForStudent(Scope $scope, callable $allowed): array
    {
        $rows = $this->availableUnlocks($scope->organizationId, (string) $scope->studentId, limit: 5);
        $recent = [];
        foreach ($rows as $row) {
            $type = $row['sourceType'] === 'homework' ? 'homework' : 'attempt';
            if ($allowed($type, $row['sourceId'])) {
                $recent[] = [
                    'id' => $row['definitionId'],
                    'code' => $row['code'],
                    'ruleVersion' => $row['ruleVersion'],
                    'name' => $row['name'],
                    'unlockedAt' => (new \DateTimeImmutable($row['unlockedAt']))->format(DATE_ATOM),
                ];
            }
        }
        return $recent;
    }

    /** @return array<array-key,array> */
    private function definitions(): array
    {
        return $this->db->createCommand('SELECT id::text,code,rule_version AS "ruleVersion",name,description,rule FROM education.achievement_definitions WHERE enabled ORDER BY code,rule_version')->queryAll();
    }

    /**
     * A bounded state fold over confirmed events; no stored counters can drift on retry.
     *
     * @param array<array-key,array> $events
     */
    private function proof(array $definition, array $events): array
    {
        $rule = Input::json($definition['rule']);
        $type = $rule['type'] ?? '';
        $target = (float) ($rule['target'] ?? 1);
        $current = 0.0;
        $best = [];
        $streak = 0;
        $proof = null;
        foreach ($events as $event) {
            $payload = ActivityPayload::assoc($event['payload']);
            $result = ActivityPayload::assoc($payload['result'] ?? null);
            $typing = ($payload['activityCode'] ?? '') === 'platform-typing';
            $qualifies = false;
            switch ($type) {
                case 'first-training':
                    if ($typing && ($result['typedCharacters'] ?? $result['totalTypedChars'] ?? $result['keystrokes'] ?? 0) > 0) {
                        $current++;
                        $qualifies = $current >= $target;
                    }
                    break;
                case 'first-logic':
                    if (($payload['activityCode'] ?? '') === 'platform-logic') {
                        $current++;
                        $qualifies = $current >= $target;
                    }
                    break;
                case 'first-homework':
                    if ($event['sourceType'] === 'homework' && ($payload['accepted'] ?? false)) {
                        $current++;
                        $qualifies = $current >= $target;
                    }
                    break;
                case 'typing-accuracy':
                    if ($typing && ($result['correctChars'] ?? 0) >= (int) ($rule['minCorrectChars'] ?? 20)) {
                        $current = max($current, (float) ($result['accuracy'] ?? 0));
                        $qualifies = (float) ($result['accuracy'] ?? 0) >= $target;
                    }
                    break;
                case 'personal-best':
                    if ($typing && ($result['speedMeasured'] ?? true) === true) {
                        $c = ActivityPayload::assoc($payload['config'] ?? null);
                        $dur = $c['timeLimitSeconds'] ?? 30;
                        $key = implode(':', [(string) ($c['language'] ?? 'en'), (string) ($c['mode'] ?? 'words'), (int) ($c['difficulty'] ?? 1), (int) $dur]);
                        $wpm = (float) ($result['wpm'] ?? 0);
                        if (isset($best[$key]) && $wpm > $best[$key]) {
                            $current++;
                            $qualifies = $current >= $target;
                        }
                        $best[$key] = max($best[$key] ?? 0, $wpm);
                    }
                    break;
                case 'successful-streak':
                    if ($event['sourceType'] === 'attempt') {
                        $streak = ($result['passed'] ?? false) ? $streak + 1 : 0;
                        $current = max($current, $streak);
                        $qualifies = $streak >= $target;
                    }
                    break;
            }
            if ($qualifies && $proof === null) {
                $proof = $event['id'];
            }
        }

        return ['event' => $proof, 'current' => min($target, $current), 'target' => $target];
    }

    /**
     * Caller authorizes the student. Callback applies existing subject/actor resource privacy.
     * @param (callable(string, string): bool)|null $allowed
     */
    public function readForStudent(string $organizationId, string $studentId, ?callable $allowed = null): array
    {
        $events = $this->events($organizationId, $studentId);
        $codes = $this->activityPlugins->enabledCodes($organizationId);
        $events = array_values(array_filter(
            $events,
            static fn(array $event): bool =>
            $event['sourceType'] !== 'attempt' || in_array($event['payload']['activityCode'] ?? null, $codes, true),
        ));
        if ($allowed !== null) {
            $events = array_values(array_filter(
                $events,
                static fn(array $e): bool => $allowed($e['sourceType'] === 'homework' ? 'homework' : 'attempt', (string) $e['sourceId']),
            ));
        }
        $visibleEvents = array_column($events, null, 'id');
        $unlocks = array_column($this->availableUnlocks($organizationId, $studentId), null, 'definitionId');
        $out = [];
        foreach ($this->definitions() as $definition) {
            $progress = $this->proof($definition, $events);
            $unlock = $unlocks[(string) $definition['id']] ?? null;
            if ($unlock !== null && $progress['event'] === null) {
                $unlock = null;
            }
            $eventId = $unlock['eventId'] ?? null;
            $source = ActivityPayload::assoc(is_string($eventId) ? ($visibleEvents[$eventId] ?? null) : null);
            $out[] = [
                'id' => (string) $definition['id'],
                'code' => $definition['code'], 'ruleVersion' => (int) $definition['ruleVersion'],
                'name' => $definition['name'], 'description' => $definition['description'],
                'unlocked' => $unlock !== null,
                'unlockedAt' => $unlock === null ? null : (new \DateTimeImmutable($unlock['unlockedAt']))->format(DATE_ATOM),
                'sourceType' => $source['sourceType'] ?? null,
                'sourceId' => $source['sourceId'] ?? null,
                'progress' => ['current' => $progress['current'], 'target' => $progress['target']],
            ];
        }

        return $out;
    }

    /**
     * Full filtered aggregates with a bounded history. Raw states and answer keys never leave this method.
     * @param (callable(string, string): bool)|null $allowed
     * @return array{
     *     typing:array{attempts:int,bestWpm:?float,averageAccuracy:?float,history:list<array>},
     *     logic:array{attempts:int,bestScore:?int,history:list<array>},
     *     achievements:array,completedAssignments:int,historyLimit:int,historyTruncated:bool,logicHistoryIncomplete:bool
     * }
     */
    public function progressForStudent(string $organizationId, string $studentId, ?string $from = null, ?string $to = null, ?string $activity = null, ?callable $allowed = null): array
    {
        $person = $this->db->createCommand(
            'SELECT person_id::text FROM education.students WHERE id=CAST(:student AS uuid) AND organization_id=CAST(:org AS uuid)',
            [':student' => $studentId, ':org' => $organizationId],
        )->queryScalar();
        $rows = is_string($person) ? $this->overview->publishedMetrics($organizationId, $person, $from, $to, $activity) : [];

        $typing = [];
        $logic = [];
        $assignments = [];
        $typingCount = 0;
        $logicCount = 0;
        $logicHistoryIncomplete = false;
        $bestWpm = null;
        $bestScore = null;
        $accuracySum = 0.0;
        $total = 0;

        foreach ($rows as $row) {
            if ($allowed !== null && !$allowed('attempt', (string) $row['attemptId'])) {
                continue;
            }
            $metrics = Input::json($row['metrics']);
            if ($row['code'] === 'platform-typing' && $metrics !== []) {
                $metrics['typedCharacters'] = (int) ($metrics['typedCharacters'] ?? $metrics['totalTypedChars'] ?? 0);
                $metrics['durationSeconds'] = (int) ($metrics['durationSeconds'] ?? round((float) ($metrics['elapsedSeconds'] ?? 0)));
                $metrics['errors'] = (int) ($metrics['errors'] ?? $metrics['errorCount'] ?? 0);
                $metrics['passed'] = (bool) ($row['passed'] ?? $metrics['passed'] ?? false);
            } elseif ($row['code'] === 'platform-logic' && ($metrics !== [] || $row['rawScore'] !== null)) {
                $metrics['score'] = (int) ($metrics['score'] ?? round((float) ($row['rawScore'] ?? 0)));
                $metrics['passed'] = (bool) ($row['passed'] ?? $metrics['passed'] ?? false);
            }
            if ($metrics === []) {
                continue;
            }
            if ($row['code'] === 'platform-typing') {
                $typingCount++;
                if (($metrics['speedMeasured'] ?? true) === true) {
                    $bestWpm = max($bestWpm ?? 0.0, (float) ($metrics['wpm'] ?? 0));
                }
                $accuracySum += (float) ($metrics['accuracy'] ?? 0);
            } elseif ($row['code'] === 'platform-logic') {
                $logicCount++;
                $bestScore = max($bestScore ?? 0, (int) ($metrics['score'] ?? 0));
            }
            if (is_string($row['assignmentId']) && ($metrics['passed'] ?? false)) {
                $assignments[$row['assignmentId']] = true;
            }
            if (!in_array($row['code'], ['platform-typing', 'platform-logic'], true) || ++$total > 500) {
                continue;
            }
            $config = Input::json($row['config']);
            if ($row['code'] === 'platform-logic') {
                $detail = self::logicHistory($metrics, $config);
                if ($detail === null) {
                    $logicHistoryIncomplete = true;
                    continue;
                }
                $metrics = $detail;
            }
            unset($metrics['rounds']);
            $item = [
                'attemptId' => $row['attemptId'],
                'createdAt' => (new \DateTimeImmutable((string) $row['createdAt']))->format(DATE_ATOM),
                'mode' => $config['mode'] ?? 'words',
                'difficulty' => (int) ($config['difficulty'] ?? 1),
                ...$metrics,
            ];
            if ($row['code'] === 'platform-typing') {
                // The Education history contract requires a numeric value, including estimates.
                if (($item['speedMeasured'] ?? null) === false) {
                    $item['wpm'] = (float) ($metrics['estimatedWpm'] ?? 0);
                }
                $typing[] = $item;
            } else {
                $logic[] = $item;
            }
        }

        return [
            'typing' => ['attempts' => $typingCount, 'bestWpm' => $bestWpm, 'averageAccuracy' => $typingCount === 0 ? null : round($accuracySum / $typingCount, 2), 'history' => $typing],
            'logic' => ['attempts' => $logicCount, 'bestScore' => $bestScore, 'history' => $logic],
            'achievements' => $this->readForStudent($organizationId, $studentId, $allowed),
            'completedAssignments' => count($assignments),
            'historyLimit' => 500,
            'historyTruncated' => $total > 500,
            'logicHistoryIncomplete' => $logicHistoryIncomplete,
        ];
    }

    /**
     * @param array<array-key,mixed> $metrics
     * @param array<array-key,mixed> $config
     * @return array<string,mixed>|null
     */
    private static function logicHistory(array $metrics, array $config): ?array
    {
        $language = $metrics['language'] ?? $config['language'] ?? null;
        $rounds = $metrics['totalRounds'] ?? $metrics['total'] ?? null;
        $correct = $metrics['correctAnswers'] ?? $metrics['correct'] ?? null;
        if (!is_int($rounds) || $rounds < 1 || !is_int($correct) || $correct < 0 || $correct > $rounds
            || !in_array($language, ['en', 'ru'], true)) {
            return null;
        }
        return [
            'language' => $language,
            'totalRounds' => $rounds,
            'correctAnswers' => $correct,
            'errors' => $rounds - $correct,
            'accuracy' => (float) ($metrics['accuracy'] ?? round($correct * 100 / $rounds, 2)),
            'score' => $metrics['score'],
            'passed' => $metrics['passed'],
        ];
    }
}
