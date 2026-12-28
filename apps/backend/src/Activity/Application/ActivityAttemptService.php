<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Activity\Infrastructure\Plugins\QuizActivityPlugin;
use App\Api\Shared\Uuid;
use App\Core\Auth\Application\AuthenticatedIdentity;
use App\Notifications\Application\NotificationsService;
use App\Realtime\Application\RealtimeService;
use App\Shared\Application\HttpError;
use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Attempt lifecycle and read responsibilities of the Universal Activity Engine:
 * starting attempts, CAS drafts, retrieval, listing and participant deadline expiry.
 */
final readonly class ActivityAttemptService
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityAccess $access,
        private ActivityPluginRegistry $plugins,
        private RealtimeService $realtime,
        private NotificationsService $notifications,
        private ActivityAttemptRows $rows,
    ) {}

    /**
     * @param array<string, mixed> $input
     * @return array<string, mixed>
     */
    public function startAttempt(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $input = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');

        $activity = $this->loadStartableActivity($identity, $orgId, $aid);

        $rawAssignmentId = $input['assignmentId'] ?? null;
        $assignmentId = is_string($rawAssignmentId) && $rawAssignmentId !== ''
            ? Uuid::assertAny($rawAssignmentId, 'assignmentId') : null;

        $rawIdempotency = $input['idempotencyKey'] ?? null;
        $idempotencyKey = is_string($rawIdempotency) && trim($rawIdempotency) !== ''
            ? mb_substr(trim($rawIdempotency), 0, 128) : null;
        if ($idempotencyKey !== null) {
            $existingId = $this->db->createCommand(
                'SELECT id::text FROM activity.attempts
                 WHERE organization_id = CAST(:org AS uuid) AND participant_person_id = CAST(:person AS uuid)
                   AND activity_id = CAST(:aid AS uuid) AND idempotency_key = :ik LIMIT 1',
                [':org' => $orgId, ':person' => $personId, ':aid' => $aid, ':ik' => $idempotencyKey],
            )->queryScalar();
            if (is_string($existingId)) {
                return $this->getAttempt($identity, $orgId, $existingId);
            }
        }

        // Persist any overdue IN_PROGRESS attempts as EXPIRED in a committed transaction BEFORE starting/checking limits.
        $this->rows->expireOverdueAttemptsForParticipant($orgId, $personId, $aid, $identity->accountId);

        $resumeActive = ($input['resumeActive'] ?? false) === true || ($input['resume'] ?? false) === true;
        $rawPlugin = $activity['pluginCode'] ?? null;
        $pluginCode = is_string($rawPlugin) ? $rawPlugin : 'platform-assessment';
        $rawRepeatAttemptId = $input['repeatAttemptId'] ?? null;
        if ($rawRepeatAttemptId !== null && !is_string($rawRepeatAttemptId)) {
            throw new HttpError(422, 'invalid_input');
        }
        $repeatAttemptId = $rawRepeatAttemptId !== null
            ? Uuid::assertAny($rawRepeatAttemptId, 'repeatAttemptId') : null;
        if ($repeatAttemptId !== null && (!in_array($pluginCode, ['platform-typing', 'platform-cps'], true)
            || $assignmentId !== null || $resumeActive || isset($input['config']))) {
            throw new HttpError(422, 'invalid_input');
        }
        $plugin = $this->plugins->get($pluginCode);
        $policy = $this->access->policy();

        /** @var array{id: string, isNew: bool} $txResult */
        $txResult = $this->db->transaction(function () use (
            $identity,
            $orgId,
            $aid,
            $personId,
            $assignmentId,
            $idempotencyKey,
            $resumeActive,
            $plugin,
            $pluginCode,
            $repeatAttemptId,
            $policy,
            $input,
        ): array {
            // Serialize concurrent starts for the same (org, participant, activity)
            $this->db->createCommand(
                "SELECT pg_advisory_xact_lock(('x' || substr(md5(:lk), 1, 16))::bit(64)::bigint)",
                [':lk' => $orgId . ':' . $personId . ':' . $aid],
            )->execute();

            $this->access->lockLiveActivity($orgId, $aid, exclusive: false);
            $activity = $this->loadStartableActivity($identity, $orgId, $aid);

            if ($idempotencyKey !== null) {
                $existingId = $this->db->createCommand(
                    'SELECT id::text FROM activity.attempts
                     WHERE organization_id = CAST(:org AS uuid) AND participant_person_id = CAST(:person AS uuid)
                       AND activity_id = CAST(:aid AS uuid) AND idempotency_key = :ik LIMIT 1',
                    [':org' => $orgId, ':person' => $personId, ':aid' => $aid, ':ik' => $idempotencyKey],
                )->queryScalar();
                if (is_string($existingId)) {
                    return ['id' => $existingId, 'isNew' => false];
                }
            }

            $assignOverrideCfg = [];
            if ($assignmentId !== null) {
                $assign = $this->db->createCommand(
                    'SELECT id::text, organization_id::text AS "organizationId", activity_id::text AS "activityId",
                            version_id::text AS "versionId", assigned_by_person_id::text AS "assignedByPersonId",
                            target_type AS "targetType", target_id::text AS "targetId",
                            opens_at::text AS "opensAt", due_at::text AS "dueAt", allow_late AS "allowLate",
                            config_override::text AS "configOverrideJson", status, revoked_at::text AS "revokedAt"
                     FROM activity.assignments
                     WHERE id = CAST(:id AS uuid)
                     FOR UPDATE',
                    [':id' => $assignmentId],
                )->queryOne();

                if (!is_array($assign) || (string) $assign['organizationId'] !== $orgId || (string) $assign['activityId'] !== $aid) {
                    throw new HttpError(404, 'assignment_not_found');
                }
                if ((string) $assign['status'] !== 'ACTIVE' || $assign['revokedAt'] !== null) {
                    throw new HttpError(409, 'assignment_unavailable');
                }
                if (!$policy->isAssignmentRecipient($identity, $orgId, $assign)) {
                    throw new HttpError(403, 'assignment_forbidden');
                }
                if ($assign['opensAt'] !== null && strtotime((string) $assign['opensAt']) > time()) {
                    throw new HttpError(409, 'assignment_not_open_yet');
                }
                if ($assign['dueAt'] !== null && empty($assign['allowLate']) && strtotime((string) $assign['dueAt']) < time()) {
                    throw new HttpError(409, 'assignment_deadline_passed');
                }
                // Controlled assignment MUST use its pinned version_id, NEVER activeVersionId
                $versionId = (string) $assign['versionId'];
                $assignOverrideCfg = ActivityPayload::decodeObject((string) ($assign['configOverrideJson'] ?? '{}'));
            } else {
                if (!$policy->canStartOpenPractice($identity, $orgId, $activity)) {
                    throw new HttpError(403, 'assignment_required');
                }
                $versionId = (string) ($activity['activeVersionId'] ?? '');
                if ($versionId === '') {
                    throw new HttpError(409, 'activity_has_no_version');
                }
            }

            $versionRow = $this->db->createCommand(
                'SELECT id::text, config::text AS "configJson", content::text AS "contentJson",
                        time_limit_seconds AS "timeLimitSeconds", max_attempts AS "maxAttempts",
                        passing_score_percent AS "passingScorePercent"
                 FROM activity.versions
                 WHERE id = CAST(:vid AS uuid) AND activity_id = CAST(:aid AS uuid)',
                [':vid' => $versionId, ':aid' => $aid],
            )->queryOne();

            if (!is_array($versionRow)) {
                throw new HttpError(409, 'activity_has_no_version');
            }

            if ($resumeActive) {
                $activeSql = "SELECT id::text FROM activity.attempts
                    WHERE organization_id = CAST(:org AS uuid)
                      AND participant_person_id = CAST(:person AS uuid)
                      AND activity_id = CAST(:aid AS uuid)
                      AND state = 'IN_PROGRESS'
                      AND (expires_at IS NULL OR expires_at >= now())";
                $activeParams = [':org' => $orgId, ':person' => $personId, ':aid' => $aid];
                if ($assignmentId !== null) {
                    $activeSql .= ' AND assignment_id = CAST(:asgn AS uuid)';
                    $activeParams[':asgn'] = $assignmentId;
                } else {
                    $activeSql .= ' AND assignment_id IS NULL';
                }
                $activeSql .= ' ORDER BY created_at DESC LIMIT 1';
                $runningId = $this->db->createCommand($activeSql, $activeParams)->queryScalar();
                if (is_string($runningId)) {
                    return ['id' => $runningId, 'isNew' => false];
                }
            }

            // Enforce attempt limit atomically inside lock
            $maxAttempts = (int) ($versionRow['maxAttempts'] ?? 0);
            if ($assignmentId !== null) {
                $assignmentLimit = $policy->assignmentAttemptLimit($orgId, $assignmentId);
                if ($assignmentLimit !== null) {
                    $maxAttempts = $maxAttempts === 0 ? $assignmentLimit : min($assignmentLimit, $maxAttempts);
                }
            }
            if ($maxAttempts > 0) {
                $attemptScope = " WHERE organization_id = CAST(:org AS uuid)
                      AND participant_person_id = CAST(:person AS uuid)
                      AND activity_id = CAST(:aid AS uuid)
                      AND state NOT IN ('CANCELLED', 'INVALIDATED')";
                $cntParams = [':org' => $orgId, ':person' => $personId, ':aid' => $aid];
                if ($assignmentId !== null) {
                    $attemptScope .= ' AND assignment_id = CAST(:asgn AS uuid)';
                    $cntParams[':asgn'] = $assignmentId;
                } else {
                    $attemptScope .= ' AND assignment_id IS NULL';
                }
                $cnt = (int) $this->db->createCommand('SELECT count(*) FROM activity.attempts' . $attemptScope, $cntParams)->queryScalar();
                if ($cnt >= $maxAttempts) {
                    if ($resumeActive && ($input['resumeLatestOnLimit'] ?? false) === true) {
                        $latest = $this->db->createCommand(
                            'SELECT id::text FROM activity.attempts' . $attemptScope
                            . " AND state NOT IN ('CREATED', 'IN_PROGRESS') ORDER BY created_at DESC, id DESC LIMIT 1",
                            $cntParams,
                        )->queryScalar();
                        if (is_string($latest)) {
                            return ['id' => $latest, 'isNew' => false];
                        }
                    }
                    throw new HttpError(409, 'max_attempts_reached');
                }
            }

            $cfg = ActivityPayload::decodeObject((string) ($versionRow['configJson'] ?? '{}'));
            $cnt = ActivityPayload::decodeObject((string) ($versionRow['contentJson'] ?? '{}'));

            if ($assignmentId !== null) {
                // Controlled exam: apply ONLY server-stored config_override filtered to safe assignment-overridable keys
                $safeOverride = ActivityPayload::filterAssignmentOverrideConfig($plugin, $assignOverrideCfg);
                $mergedCfg = array_merge($cfg, $safeOverride);
            } else {
                // Free practice: allow ONLY whitelisted safe participant preference keys declared by plugin
                $clientCfg = ActivityPayload::assoc($input['config'] ?? null);
                $safeClientCfg = ActivityPayload::filterParticipantConfig($plugin, $clientCfg);
                // A CPS goal must never be silently coerced to another duration or click count.
                if ($pluginCode === 'platform-cps' && ($input['config'] ?? []) !== $safeClientCfg) {
                    throw new HttpError(422, 'invalid_input');
                }
                $mergedCfg = array_merge($cfg, $safeClientCfg);
            }

            $mergedCfg['passingScorePercent'] = (int) ($versionRow['passingScorePercent'] ?? $mergedCfg['passingScorePercent'] ?? 60);

            $seed = random_int(1, 2_000_000_000);
            if ($repeatAttemptId !== null) {
                $source = $this->db->createCommand(
                    "SELECT seed, runtime_config::text AS config, draft_state::text AS exercise
                     FROM activity.attempts WHERE id = CAST(:source AS uuid)
                       AND organization_id = CAST(:org AS uuid) AND participant_person_id = CAST(:person AS uuid)
                       AND activity_id = CAST(:activity AS uuid) AND version_id = CAST(:version AS uuid)
                       AND assignment_id IS NULL AND state NOT IN ('CANCELLED', 'INVALIDATED')",
                    [':source' => $repeatAttemptId, ':org' => $orgId, ':person' => $personId, ':activity' => $aid, ':version' => $versionId],
                )->queryOne();
                if (!is_array($source)) {
                    throw new HttpError(404, 'attempt_not_found');
                }
                $seed = (int) $source['seed'];
                $mergedCfg = ActivityPayload::decodeObject((string) $source['config']);
                $exercise = ActivityPayload::decodeObject((string) $source['exercise']);
            } else {
                $exercise = $plugin->generateExercise($mergedCfg, $seed, $cnt);
            }
            if ($pluginCode === 'platform-typing') {
                // The first accepted character starts the timer.
                $timeLimit = null;
            } elseif ($assignmentId !== null) {
                $timeLimit = $mergedCfg['timeLimitSeconds'] ?? $versionRow['timeLimitSeconds'] ?? null;
            } else {
                $timeLimit = $versionRow['timeLimitSeconds'] ?? $mergedCfg['timeLimitSeconds'] ?? null;
            }
            $expiresAt = is_numeric($timeLimit) && (int) $timeLimit > 0
                ? gmdate(DATE_ATOM, time() + (int) $timeLimit) : null;

            $attemptId = (string) $this->db->createCommand(
                "INSERT INTO activity.attempts (
                    organization_id, activity_id, version_id, assignment_id,
                    participant_person_id, participant_account_id,
                    state, revision, seed, idempotency_key, runtime_config, draft_state,
                    started_at, expires_at
                 ) VALUES (
                    CAST(:org AS uuid), CAST(:aid AS uuid), CAST(:vid AS uuid), CAST(:asgn AS uuid),
                    CAST(:person AS uuid), CAST(:account AS uuid),
                    'IN_PROGRESS', 1, :seed, :ik, CAST(:cfg AS jsonb), CAST(:ex AS jsonb),
                    clock_timestamp(), CAST(:exp AS timestamptz)
                 ) RETURNING id::text",
                [
                    ':org' => $orgId,
                    ':aid' => $aid,
                    ':vid' => $versionId,
                    ':asgn' => $assignmentId,
                    ':person' => $personId,
                    ':account' => $identity->accountId,
                    ':seed' => $seed,
                    ':ik' => $idempotencyKey,
                    ':cfg' => json_encode($mergedCfg, JSON_THROW_ON_ERROR),
                    ':ex' => $exercise === [] ? '{}' : json_encode($exercise, JSON_THROW_ON_ERROR),
                    ':exp' => $expiresAt,
                ],
            )->queryScalar();

            $this->rows->recordTransition($attemptId, 'CREATED', 'IN_PROGRESS', $personId, 'attempt_started');
            $this->realtime->publish(
                organizationId: $orgId,
                channel: 'user:' . $personId,
                eventType: 'activity.attempt.started',
                payload: ['attemptId' => $attemptId, 'activityId' => $aid, 'pluginCode' => $pluginCode],
                actorAccountId: $identity->accountId,
                actorPersonId: $personId,
                targetPersonIds: [$personId],
                aggregateType: 'activity_attempt',
                aggregateId: $attemptId,
            );

            return ['id' => $attemptId, 'isNew' => true];
        });

        if ($txResult['isNew']) {
            $this->realtime->relayCommittedPending(50);
        }

        return $this->getAttempt($identity, $orgId, $txResult['id']);
    }

    /**
     * @param array<string, mixed> $input
     * @return array{saved: bool, revision: int, serverNow: string, remainingSeconds: ?int, quiz?:array<string,mixed>,typingClock?:array{state:string,elapsedMs:int},expiresAt?:?string}
     */
    public function saveDraft(AuthenticatedIdentity $identity, string $organizationId, string $attemptId, array $input): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');

        $rawRev = $input['revision'] ?? null;
        if (!is_numeric($rawRev) || (int) $rawRev < 1) {
            throw new HttpError(422, 'revision_required');
        }
        $expectedRev = (int) $rawRev;
        $action = $input['typingAction'] ?? null;
        if ($action !== null && (!in_array($action, ['pause', 'resume'], true)
            || isset($input['answers']) || isset($input['telemetry']))) {
            throw new HttpError(422, 'invalid_input');
        }
        $rawAnswers = $input['answers'] ?? null;
        $rawTelemetry = $input['telemetry'] ?? null;
        $answers = is_array($rawAnswers) ? $rawAnswers : [];
        $telemetry = is_array($rawTelemetry) ? $rawTelemetry : [];

        /** @var array{expired: bool, revision: int, remainingSeconds: int|null, quiz?: array<string,mixed>,typingClock?:array{state:string,elapsedMs:int},expiresAt?:?string} $draftTx */
        $draftTx = $this->db->transaction(function () use ($identity, $orgId, $attId, $personId, $expectedRev, $answers, $telemetry, $action): array {
            $row = $this->db->createCommand(
                'SELECT a.state, a.revision, a.expires_at, a.typing_started_at, a.typing_paused_at, a.assignment_id::text AS "assignmentId",
                        a.runtime_config::text AS "cfgJson", a.draft_state::text AS "exJson",
                        a.answers::text AS "ansJson", a.telemetry::text AS "telJson",
                        i.plugin_code AS "pluginCode", v.passing_score_percent AS "passingScorePercent",
                        v.auto_publish_results AS "autoPublishResults"
                 FROM activity.attempts a
                 JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 LEFT JOIN activity.versions v ON v.id = a.version_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid) AND a.participant_person_id = CAST(:person AS uuid)
                 FOR UPDATE OF a',
                [':id' => $attId, ':org' => $orgId, ':person' => $personId],
            )->queryOne();

            if (!is_array($row)) {
                throw new HttpError(404, 'attempt_not_found');
            }
            $this->access->availability->lockEnabled($orgId, (string) $row['pluginCode'], $identity->accountId);
            if ((string) $row['state'] !== 'IN_PROGRESS') {
                throw new HttpError(409, 'attempt_not_editable');
            }
            $this->access->assertAttemptAssignmentAccess($identity, $orgId, $row['assignmentId'] ?? null);
            $plugin = $this->plugins->get((string) $row['pluginCode']);
            if (!in_array('supportsDrafts', $plugin->capabilities(), true)) {
                throw new HttpError(422, 'invalid_input');
            }
            if ($this->rows->expireLockedAttemptIfOverdue($orgId, $attId, $personId, $row, $identity->accountId)) {
                return ['expired' => true, 'revision' => 0, 'remainingSeconds' => 0];
            }
            $currentRev = (int) $row['revision'];
            if ($expectedRev !== $currentRev) {
                throw new HttpError(409, 'revision_conflict');
            }
            $timing = [];
            if ($plugin->code() === 'platform-typing') {
                $this->rows->typingClock->update($attId, ActivityPayload::assoc($row), $answers, $action);
                $timing = $this->rows->typingClock->snapshot($attId);
                $row['expires_at'] = $timing['expiresAt'];
            } elseif ($action !== null) {
                throw new HttpError(422, 'invalid_input');
            }
            $progress = $plugin instanceof QuizActivityPlugin
                ? $plugin->checkpoint(
                    ActivityPayload::decodeObject((string) $row['exJson']),
                    ActivityPayload::decodeObject((string) $row['ansJson']),
                    $answers,
                )
                : null;
            $newRev = $currentRev + 1;
            $this->db->createCommand(
                'UPDATE activity.attempts SET answers = CAST(:ans AS jsonb), telemetry = CAST(:tel AS jsonb), revision = :rev, updated_at = now()
                 WHERE id = CAST(:id AS uuid)',
                [
                    ':ans' => $action === null ? ($answers === [] ? '{}' : json_encode($answers, JSON_THROW_ON_ERROR)) : $row['ansJson'],
                    ':tel' => $action === null ? ($telemetry === [] ? '{}' : json_encode($telemetry, JSON_THROW_ON_ERROR)) : $row['telJson'],
                    ':rev' => $newRev,
                    ':id' => $attId,
                ],
            )->execute();
            $remaining = ActivityAttemptDeadline::fromStorage($row['expires_at'] ?? null)->remainingSeconds(time());
            return ['expired' => false, 'revision' => $newRev, 'remainingSeconds' => $remaining,
                ...$timing, ...($progress === null ? [] : ['quiz' => $progress])];
        });

        if ($draftTx['expired']) {
            throw new HttpError(409, 'attempt_expired');
        }

        $result = [
            'saved' => true,
            'revision' => $draftTx['revision'],
            'serverNow' => gmdate(DATE_ATOM, time()),
            'remainingSeconds' => $draftTx['remainingSeconds'],
        ];
        if (isset($draftTx['typingClock'])) {
            $result['typingClock'] = $draftTx['typingClock'];
            $result['expiresAt'] = $draftTx['expiresAt'] ?? null;
        }
        if (isset($draftTx['quiz'])) {
            $result['quiz'] = $draftTx['quiz'];
        }
        return $result;
    }

    /**
     * Lists attempts for an activity (for teachers/authors/reviewers), including manual review queue filtering.
     *
     * @param array<string, mixed> $query
     * @return array{items: list<array<string, mixed>>, offset:int, limit:int, nextOffset:?int}
     */
    public function listActivityAttempts(AuthenticatedIdentity $identity, string $organizationId, string $activityId, array $query = []): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.review');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $aid = Uuid::assertAny($activityId, 'activityId');

        $activity = $this->access->loadActivityRow($orgId, $aid);
        if (!is_array($activity)) {
            throw new HttpError(404, 'activity_not_found');
        }
        $activity['config'] = ActivityPayload::decodeObject((string) ($activity['configJson'] ?? '{}'));
        $isAuthorOrAdmin = ((string) ($activity['authorPersonId'] ?? '') === $personId) || $this->access->isOrgAdmin($identity->accountId);
        if (!$isAuthorOrAdmin && !$this->access->policy()->canAccessActivity($identity, $orgId, $activity)) {
            throw new HttpError(403, 'activity_forbidden');
        }

        $where = 'a.organization_id = CAST(:org AS uuid) AND a.activity_id = CAST(:aid AS uuid)';
        $params = [':org' => $orgId, ':aid' => $aid];
        $rawState = $query['state'] ?? null;
        if (is_string($rawState) && $rawState !== '') {
            $where .= ' AND a.state = :state';
            $params[':state'] = $rawState;
        }

        $rows = $this->db->createCommand(
            "SELECT
                a.id::text, a.activity_id::text AS \"activityId\", a.version_id::text AS \"versionId\",
                v.version_number AS \"versionNumber\",
                a.assignment_id::text AS \"assignmentId\",
                a.participant_person_id::text AS \"participantPersonId\",
                i.author_person_id::text AS \"authorPersonId\",
                a.state, a.raw_score AS \"rawScore\", a.max_score AS \"maxScore\",
                a.percentage, a.passed,
                a.started_at::text AS \"startedAt\", a.submitted_at::text AS \"submittedAt\",
                a.evaluated_at::text AS \"evaluatedAt\", a.results_published_at::text AS \"resultsPublishedAt\",
                a.review_notes AS \"reviewNotes\",
                COALESCE((a.evaluation->>'requiresManualReview')::boolean, false) AS \"requiresManualReview\"
             FROM activity.attempts a
             JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id AND i.deleted_at IS NULL
             WHERE {$where}
             ORDER BY COALESCE(a.submitted_at, a.started_at, a.created_at) DESC, a.id DESC",
            $params,
        )->query();

        [$offset, $limit] = ActivityPayload::pagination($query);
        $visible = [];
        $skip = $offset;
        $nextOffset = null;
        /** @var iterable<array<string, mixed>> $rows */
        foreach ($this->access->reviewableAttempts($identity, $orgId, $rows) as $r) {
            if ($skip > 0) {
                --$skip;
                continue;
            }
            if (count($visible) === $limit) {
                $nextOffset = $offset + $limit;
                break;
            }
            unset($r['authorPersonId']);
            $r['rawScore'] = $r['rawScore'] !== null ? (float) $r['rawScore'] : null;
            $r['maxScore'] = $r['maxScore'] !== null ? (float) $r['maxScore'] : null;
            $r['percentage'] = $r['percentage'] !== null ? (float) $r['percentage'] : null;
            $r['passed'] = $r['passed'] !== null ? (bool) $r['passed'] : null;
            $r['requiresManualReview'] = (bool) ($r['requiresManualReview'] ?? false);
            $visible[] = ActivityPayload::assoc($r);
        }

        return ['items' => $visible, 'offset' => $offset, 'limit' => $limit, 'nextOffset' => $nextOffset];
    }

    /** @return array<string, mixed> */
    public function getAttempt(AuthenticatedIdentity $identity, string $organizationId, string $attemptId): array
    {
        $personId = $this->access->assertAccess($identity, $organizationId, 'activity.use');
        $orgId = Uuid::assertAny($organizationId, 'organizationId');
        $attId = Uuid::assertAny($attemptId, 'attemptId');

        $row = $this->db->createCommand(
            'SELECT
                a.id::text, a.activity_id::text AS "activityId", a.version_id::text AS "versionId",
                a.assignment_id::text AS "assignmentId", a.participant_person_id::text AS "participantPersonId",
                a.state, a.revision, a.seed, a.runtime_config::text AS "cfgJson",
                a.draft_state::text AS "exJson", a.answers::text AS "ansJson",
                a.telemetry::text AS "telJson", a.evaluation::text AS "evJson",
                a.raw_score AS "rawScore", a.max_score AS "maxScore", a.percentage, a.passed,
                a.started_at::text AS "startedAt", a.expires_at::text AS "expiresAt",
                a.submitted_at::text AS "submittedAt", a.evaluated_at::text AS "evaluatedAt",
                a.results_published_at::text AS "resultsPublishedAt",
                a.review_notes AS "reviewNotes",
                i.plugin_code AS "pluginCode", i.title AS "activityTitle",
                i.author_person_id::text AS "authorPersonId",
                v.passing_score_percent AS "passingScorePercent",
                v.auto_publish_results AS "autoPublishResults",
                v.reveal_answers_policy AS "versionRevealPolicy",
                v.config::text AS "versionConfigJson",
                asg.due_at::text AS "assignmentDueAt"
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
             LEFT JOIN activity.assignments asg ON asg.id = a.assignment_id
               AND asg.organization_id = a.organization_id AND asg.activity_id = a.activity_id
             WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)',
            [':id' => $attId, ':org' => $orgId],
        )->queryOne();

        if (!is_array($row)) {
            throw new HttpError(404, 'attempt_not_found');
        }
        $this->access->availability->assertEnabled($orgId, (string) $row['pluginCode'], $identity->accountId);

        $participantId = (string) $row['participantPersonId'];
        $assignmentId = is_string($row['assignmentId']) && $row['assignmentId'] !== '' ? $row['assignmentId'] : null;
        $authorPersonId = is_string($row['authorPersonId']) && $row['authorPersonId'] !== '' ? $row['authorPersonId'] : null;

        $policy = $this->access->policy();
        if (!$this->access->participantActive($orgId, $participantId)
            || !$policy->canAccessParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId, $attId)) {
            throw new HttpError(403, 'attempt_forbidden');
        }

        $deadline = ActivityAttemptDeadline::fromStorage($row['expiresAt'] ?? null);
        if ($row['state'] === 'IN_PROGRESS') {
            if ($participantId === $personId) {
                $this->access->assertAttemptAssignmentAccess($identity, $orgId, $assignmentId);
            }
            if ($deadline->isOverdue(time())
                && $this->rows->expireAttemptIfOverdue($orgId, $attId, $identity->accountId)) {
                return $this->getAttempt($identity, $orgId, $attId);
            }
        }

        // An author or administrator can take the activity themselves. Their own attempt still follows
        // the participant disclosure policy, even when they can review other people's attempts.
        $row['canReview'] = $personId !== $participantId
            && $policy->canReviewParticipantAttempt($identity, $orgId, $participantId, $assignmentId, $authorPersonId);
        $isAuthorOrReviewer = $personId !== $participantId && ($authorPersonId === $personId || $row['canReview']);

        $versionCfg = ActivityPayload::decodeObject((string) ($row['versionConfigJson'] ?? '{}'));
        $revealPolicy = ActivityPayload::normalizeRevealPolicy($row['versionRevealPolicy'] ?? $versionCfg['revealAnswersPolicy'] ?? 'after_grading');
        $state = (string) $row['state'];
        $assignmentDueAt = is_string($row['assignmentDueAt']) && $row['assignmentDueAt'] !== '' ? $row['assignmentDueAt'] : null;
        $rawResultsPublishedAt = $row['resultsPublishedAt'] ?? null;
        $resultsPublishedAt = is_string($rawResultsPublishedAt) && $rawResultsPublishedAt !== '' ? $rawResultsPublishedAt : null;

        $canRevealAnswers = $this->shouldRevealAnswers($isAuthorOrReviewer, $revealPolicy, $state, $assignmentDueAt, $resultsPublishedAt);

        $exercise = ActivityPayload::decodeObject((string) ($row['exJson'] ?? '{}'));
        $evaluation = ActivityPayload::decodeObject((string) ($row['evJson'] ?? '{}'));
        unset($evaluation['manualTotal']);
        if ($row['pluginCode'] === QuizActivityPlugin::CODE
            && ($state === 'IN_PROGRESS' || $resultsPublishedAt !== null || $isAuthorOrReviewer)) {
            $plugin = $this->plugins->get(QuizActivityPlugin::CODE);
            if ($plugin instanceof QuizActivityPlugin) {
                $saved = ActivityPayload::decodeObject((string) $row['ansJson']);
                $row['quiz'] = $plugin->progress($exercise, ActivityPayload::assoc($saved['answers'] ?? $saved));
            }
        }

        if (!$isAuthorOrReviewer && $resultsPublishedAt === null && in_array($state, ['PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'], true)) {
            $row['rawScore'] = null;
            $row['maxScore'] = null;
            $row['percentage'] = null;
            $row['passed'] = null;
            $row['reviewNotes'] = null;
            $evaluation = [
                'resultsPublished' => false,
                'requiresManualReview' => $state === 'PENDING_REVIEW',
                'feedback' => 'Results are pending publication by your teacher.',
            ];
        }

        if (!$canRevealAnswers) {
            unset($exercise['_answerKey'], $exercise['_answerKeys'], $exercise['_explanations']);
            if (isset($exercise['questions']) && is_array($exercise['questions'])) {
                $exercise['questions'] = array_map(static function (mixed $q): mixed {
                    if (!is_array($q)) {
                        return $q;
                    }
                    unset($q['answerKey'], $q['answer_key'], $q['explanation']);
                    return $q;
                }, $exercise['questions']);
            }
            if (isset($evaluation['breakdown']) && is_array($evaluation['breakdown'])) {
                $evaluation['breakdown'] = array_map(static function (mixed $b): mixed {
                    if (!is_array($b)) {
                        return $b;
                    }
                    unset($b['expected'], $b['correctAnswer'], $b['answerKey'], $b['answer_key'], $b['explanation'], $b['comment']);
                    return $b;
                }, $evaluation['breakdown']);
            }
        }

        $historyRows = $this->db->createCommand(
            'SELECT e.id::text, e.from_state AS "fromState", e.to_state AS "toState",
                    e.actor_person_id::text AS "actorPersonId", e.reason,
                    e.metadata::text AS "metaJson", e.created_at::text AS "createdAt"
             FROM activity.attempt_events e
             WHERE e.attempt_id = CAST(:aid AS uuid)
             ORDER BY e.created_at ASC, e.id ASC
             LIMIT 100',
            [':aid' => $attId],
        )->queryAll();

        $history = [];
        foreach ($historyRows as $hr) {
            $meta = ActivityPayload::decodeObject((string) ($hr['metaJson'] ?? '{}'));
            unset($meta['submissionFingerprint']);
            // Earlier revisions may contain a private draft even after a later publication.
            if (!$isAuthorOrReviewer) {
                $meta = [];
            } elseif (!$canRevealAnswers) {
                unset($meta['questionOverrides']);
            }
            $history[] = [
                'id' => (string) $hr['id'],
                'fromState' => $hr['fromState'],
                'toState' => (string) $hr['toState'],
                'actorPersonId' => $hr['actorPersonId'],
                'reason' => (string) $hr['reason'],
                'metadata' => $meta,
                'createdAt' => (string) $hr['createdAt'],
            ];
        }

        $row['config'] = json_decode((string) ($row['cfgJson'] ?? '{}'), true) ?: [];
        $row['exercise'] = $exercise;
        $row['answers'] = json_decode((string) ($row['ansJson'] ?? '{}'), true) ?: [];
        $row['telemetry'] = json_decode((string) ($row['telJson'] ?? '{}'), true) ?: [];
        $row['evaluation'] = $evaluation;
        $row['revealAnswersPolicy'] = $revealPolicy;
        $row['canRevealAnswers'] = $canRevealAnswers;
        $row['resultsPublished'] = $resultsPublishedAt !== null;
        $row['resultHistory'] = $history;
        $nowTs = time();
        $row['serverNow'] = gmdate(DATE_ATOM, $nowTs);
        if ($row['pluginCode'] === 'platform-typing') {
            $row['typingClock'] = $this->rows->typingClock->snapshot($attId)['typingClock'];
        }
        $remaining = $deadline->remainingSeconds($nowTs);
        $row['remainingSeconds'] = $remaining !== null && !in_array($state, ['CREATED', 'IN_PROGRESS'], true)
            ? 0
            : $remaining;
        unset(
            $row['cfgJson'],
            $row['exJson'],
            $row['ansJson'],
            $row['telJson'],
            $row['evJson'],
            $row['authorPersonId'],
            $row['versionRevealPolicy'],
            $row['versionConfigJson'],
            $row['assignmentDueAt'],
        );

        return $row;
    }

    /** @return array<string, mixed> */
    private function loadStartableActivity(AuthenticatedIdentity $identity, string $orgId, string $aid): array
    {
        $activity = $this->access->loadActivityRow($orgId, $aid);
        if ($activity === null) {
            throw new HttpError(404, 'activity_not_found');
        }
        $activity['config'] = ActivityPayload::decodeObject((string) ($activity['configJson'] ?? '{}'));
        if (!$this->access->policy()->canAccessActivity($identity, $orgId, $activity)) {
            throw new HttpError(403, 'activity_forbidden');
        }
        if ($activity['status'] !== 'PUBLISHED') {
            throw new HttpError(409, 'activity_not_published');
        }
        return $activity;
    }

    private function shouldRevealAnswers(
        bool $isAuthorOrReviewer,
        string $revealPolicy,
        string $state,
        ?string $assignmentDueAt,
        ?string $resultsPublishedAt = null,
    ): bool {
        if ($isAuthorOrReviewer) {
            return true;
        }
        return match ($revealPolicy) {
            'never' => false,
            'immediate' => in_array($state, ['SUBMITTED', 'PENDING_REVIEW', 'EVALUATED', 'COMPLETED', 'EXPIRED'], true),
            'after_grading' => in_array($state, ['EVALUATED', 'COMPLETED', 'EXPIRED'], true) && $resultsPublishedAt !== null,
            'deadline' => in_array($state, ['EVALUATED', 'COMPLETED', 'EXPIRED'], true) && $resultsPublishedAt !== null
                && ($assignmentDueAt === null || strtotime($assignmentDueAt) <= time()),
            default => false,
        };
    }
}
