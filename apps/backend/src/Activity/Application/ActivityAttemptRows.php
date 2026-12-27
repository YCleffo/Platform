<?php

declare(strict_types=1);

namespace App\Activity\Application;

use App\Shared\Application\HttpError;
use App\Core\Settings\Application\SettingsService;
use Yiisoft\Db\Connection\ConnectionInterface;
use Yiisoft\Db\Exception\Exception as DbException;

/**
 * Shared attempt-row transition and deadline-finalization helpers used by the
 * attempt lifecycle and grading services.
 */
final readonly class ActivityAttemptRows
{
    public TypingAttemptClock $typingClock;

    public function __construct(
        private ConnectionInterface $db,
        private ActivityPluginRegistry $plugins,
        private ActivityPluginAvailability $availability,
        private ?ActivityResultListenerInterface $resultListener = null,
        private ?SettingsService $settings = null,
    ) {
        $this->typingClock = new TypingAttemptClock($db);
    }

    /**
     * Use whole seconds so the fractional part of the request time is not charged.
     * The original submission stays intact for idempotent retries and manual review.
     *
     * @param array<string, mixed> $exercise
     * @return array<string, mixed>
     */
    public function measuredExercise(string $attemptId, string $pluginCode, array $exercise): array
    {
        if (in_array($pluginCode, ['platform-typing', 'platform-math-sprint'], true)) {
            // FALSE is an unobserved start under the current rules. NULL is a
            // historical attempt whose first draft was never classified.
            $timing = $this->db->createCommand(
                <<<'SQL'
                SELECT typing_started_at, typing_first_key_observed,
                    extract(epoch FROM (least(expires_at, submitted_at, now()) - CASE
                        WHEN typing_first_key_observed IS NOT FALSE THEN typing_started_at ELSE coalesce(started_at, created_at) END
                        - typing_pause_duration)) AS elapsed
                FROM activity.attempts
                WHERE id = CAST(:id AS uuid) AND (typing_started_at IS NOT NULL OR expires_at IS NOT NULL
                    OR (CAST(:typing AS boolean) AND coalesce(draft_state->>'submode', 'time')='time'))
                SQL,
                [':id' => $attemptId, ':typing' => $pluginCode === 'platform-typing'],
            )->queryOne();
            if ($pluginCode === 'platform-typing') {
                unset($exercise['_recordedSpeed'], $exercise['_recordedPassed']);
                $exercise['_speedMeasured'] = is_array($timing) && $timing['typing_started_at'] !== null
                    && in_array($timing['typing_first_key_observed'], [true, null], true);
            }
            if (is_array($timing)) {
                if ($timing['typing_started_at'] !== null) {
                    $exercise['_activeSeconds'] = (float) $timing['elapsed'];
                } else {
                    $exercise['_serverElapsedSeconds'] = (int) $timing['elapsed'];
                }
            }
        }

        return $exercise;
    }

    public function processDue(int $limit): int
    {
        if (!$this->availability->canProcessAttempts()) {
            return 0;
        }
        $due = $this->db->createCommand(
            "SELECT a.organization_id::text AS org, a.id::text
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             JOIN activity.plugins p ON p.code = i.plugin_code AND p.enabled
             LEFT JOIN activity.organization_plugins o ON o.organization_id = a.organization_id AND o.plugin_code = i.plugin_code
             WHERE a.state = 'IN_PROGRESS' AND a.expires_at < now() AND COALESCE(o.enabled, true)
               AND (a.expiry_retry_at IS NULL OR a.expiry_retry_at < now())
             ORDER BY COALESCE(a.expiry_retry_at, a.expires_at), a.id LIMIT :limit",
            [':limit' => max(1, min(100, $limit))],
        )->queryAll();
        $count = 0;
        $failure = null;
        foreach ($due as $row) {
            try {
                // Recheck the deadline under the same lock as submission and draft saves.
                $count += (int) $this->expireAttemptIfOverdue((string) $row['org'], (string) $row['id']);
            } catch (\Throwable $error) {
                $this->deferExpiry((string) $row['id']);
                if (!$error instanceof HttpError || $error->reason !== 'module_unavailable') {
                    $failure ??= $error;
                }
            }
        }
        if ($failure !== null) {
            throw $failure;
        }
        return $count;
    }

    /** The wait grows with the age of the deadline, so a temporary failure is retried soon and a lasting one rarely. */
    private function deferExpiry(string $attemptId): void
    {
        $this->db->createCommand(
            "UPDATE activity.attempts
             SET expiry_retry_at = now() + LEAST(GREATEST(now() - expires_at, interval '1 minute'), interval '1 hour')
             WHERE id = CAST(:id AS uuid) AND state = 'IN_PROGRESS' AND expires_at < now()",
            [':id' => $attemptId],
        )->execute();
    }

    public function expireAttemptIfOverdue(string $orgId, string $attemptId, ?string $actorAccountId = null): bool
    {
        return $this->db->transaction(function () use ($orgId, $attemptId, $actorAccountId): bool {
            $row = $this->db->createCommand(
                "SELECT a.state, a.expires_at, a.participant_person_id::text AS \"participantPersonId\",
                        a.participant_account_id::text AS \"participantAccountId\",
                        a.runtime_config::text AS \"cfgJson\", a.draft_state::text AS \"exJson\",
                        a.answers::text AS \"ansJson\", a.telemetry::text AS \"telJson\",
                        i.plugin_code AS \"pluginCode\", v.passing_score_percent AS \"passingScorePercent\",
                        v.auto_publish_results AS \"autoPublishResults\"
                 FROM activity.attempts a
                 LEFT JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 LEFT JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                   AND a.state = 'IN_PROGRESS' AND a.expires_at IS NOT NULL AND a.expires_at < now()
                 FOR UPDATE OF a",
                [':id' => $attemptId, ':org' => $orgId],
            )->queryOne();
            if (!is_array($row)) {
                return false;
            }
            $participantAccountId = $row['participantAccountId'] ?? null;
            return $this->expireLockedAttemptIfOverdue(
                $orgId,
                $attemptId,
                (string) $row['participantPersonId'],
                $row,
                $actorAccountId ?? (is_string($participantAccountId) ? $participantAccountId : null),
            );
        });
    }

    public function expireOverdueAttemptsForParticipant(string $orgId, string $personId, string $activityId, string $accountId): void
    {
        $this->db->transaction(function () use ($orgId, $personId, $activityId, $accountId): void {
            $rows = $this->db->createCommand(
                "SELECT a.id::text AS id, a.state, a.expires_at,
                        a.runtime_config::text AS \"cfgJson\", a.draft_state::text AS \"exJson\",
                        a.answers::text AS \"ansJson\", a.telemetry::text AS \"telJson\",
                        i.plugin_code AS \"pluginCode\", v.passing_score_percent AS \"passingScorePercent\",
                        v.auto_publish_results AS \"autoPublishResults\"
                 FROM activity.attempts a
                 LEFT JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
                 LEFT JOIN activity.versions v ON v.id = a.version_id AND v.activity_id = a.activity_id
                 WHERE a.organization_id = CAST(:org AS uuid)
                   AND a.participant_person_id = CAST(:person AS uuid)
                   AND a.activity_id = CAST(:aid AS uuid)
                   AND a.state = 'IN_PROGRESS'
                   AND a.expires_at IS NOT NULL
                   AND a.expires_at < now()
                 FOR UPDATE OF a",
                [':org' => $orgId, ':person' => $personId, ':aid' => $activityId],
            )->queryAll();

            foreach ($rows as $row) {
                $attId = $row['id'] ?? null;
                if (!is_string($attId) || $attId === '') {
                    continue;
                }
                $this->expireLockedAttemptIfOverdue($orgId, $attId, $personId, ActivityPayload::assoc($row), $accountId);
            }
        });
    }

    /** @param array<string, mixed> $row A scoped attempt row locked by the caller's transaction. */
    public function expireLockedAttemptIfOverdue(
        string $orgId,
        string $attemptId,
        string $actorPersonId,
        array $row,
        ?string $accountId,
    ): bool {
        $deadline = ActivityAttemptDeadline::fromStorage($row['expires_at'] ?? null);
        if (($row['state'] ?? null) !== 'IN_PROGRESS' || !$deadline->isOverdue(time())) {
            return false;
        }
        $this->availability->lockEnabled($orgId, (string) $row['pluginCode'], $accountId);
        $this->finalizeExpiredAttemptRow($attemptId, $actorPersonId, $row);
        $this->projectResult($orgId, $attemptId);
        return true;
    }

    /** Call only after a result transition while the attempt row is locked. Never use a learner-masked HTTP DTO here. */
    public function projectResult(string $orgId, string $attemptId): void
    {
        if ($this->resultListener === null) {
            return;
        }
        $row = $this->db->createCommand(
            'SELECT a.state, a.revision, a.activity_id::text AS "activityId",
                    a.assignment_id::text AS "assignmentId", a.participant_person_id::text AS "participantPersonId",
                    a.participant_account_id::text AS "participantAccountId",
                    a.raw_score AS "rawScore", a.max_score AS "maxScore", a.percentage, a.passed,
                    a.evaluated_at IS NOT NULL AS "isEvaluated", a.results_published_at IS NOT NULL AS "resultsPublished",
                    i.title AS "activityTitle"
             FROM activity.attempts a
             JOIN activity.items i ON i.id = a.activity_id AND i.organization_id = a.organization_id
             WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)',
            [':id' => $attemptId, ':org' => $orgId],
        )->queryOne();
        if (!is_array($row)) {
            throw new \LogicException('Locked Activity result is missing.');
        }
        try {
            $this->resultListener->onResultChanged($orgId, $attemptId, $row);
        } catch (DbException $error) {
            if (in_array($error->errorInfo[0] ?? null, ['55P03', '40P01'], true)) {
                throw new HttpError(503, 'activity_result_retry');
            }
            throw $error;
        }
    }

    /**
     * Finalizes an overdue IN_PROGRESS attempt by evaluating ONLY previously saved DB answers
     * and transitioning it to EXPIRED.
     *
     * @param array<string, mixed> $row
     */
    private function finalizeExpiredAttemptRow(string $attemptId, string $actorPersonId, array $row): void
    {
        $pluginCode = isset($row['pluginCode']) && is_string($row['pluginCode']) ? $row['pluginCode'] : '';
        $plugin = $this->plugins->has($pluginCode) ? $this->plugins->get($pluginCode) : null;
        if ($plugin !== null && isset($row['exJson']) && in_array('supportsDrafts', $plugin->capabilities(), true)) {
            $cfg = ActivityPayload::decodeObject((string) ($row['cfgJson'] ?? '{}'));
            $cfg['passingScorePercent'] = (int) ($row['passingScorePercent'] ?? $cfg['passingScorePercent'] ?? 60);
            $exercise = ActivityPayload::decodeObject((string) ($row['exJson'] ?? '{}'));
            $savedAnswers = ActivityPayload::decodeObject((string) ($row['ansJson'] ?? '{}'));
            $telemetry = ActivityPayload::decodeObject((string) ($row['telJson'] ?? '{}'));
            $submission = ActivityPayload::draftSubmission($pluginCode, $savedAnswers);

            $exercise = $this->measuredExercise($attemptId, $pluginCode, $exercise);
            $eval = $plugin->evaluate($cfg, $exercise, $submission, $telemetry);
            if ($pluginCode === 'platform-typing') {
                $eval['metrics']['incentiveCurrency'] = TypingIncentive::award(
                    $this->settings?->getModuleSetting('activity', TypingIncentive::SETTING),
                    $eval,
                );
            }
            $this->db->createCommand(
                "UPDATE activity.attempts SET
                    state = 'EXPIRED',
                    revision = revision + 1,
                    evaluation = CAST(:ev AS jsonb),
                    raw_score = :raw,
                    max_score = :max,
                    percentage = :pct,
                    passed = :passed,
                    submitted_at = COALESCE(submitted_at, now()),
                    evaluated_at = CASE WHEN :isEvaluated THEN now() ELSE NULL END,
                    results_published_at = CASE WHEN :autoPublish THEN now() ELSE results_published_at END,
                    updated_at = now()
                 WHERE id = CAST(:id AS uuid)",
                [
                    ':ev' => json_encode($eval, JSON_THROW_ON_ERROR),
                    ':raw' => $eval['rawScore'],
                    ':max' => $eval['maxScore'],
                    ':pct' => $eval['percentage'],
                    ':passed' => $eval['passed'],
                    ':isEvaluated' => !$eval['requiresManualReview'],
                    ':autoPublish' => !$eval['requiresManualReview'] && (bool) ($row['autoPublishResults'] ?? false),
                    ':id' => $attemptId,
                ],
            )->execute();
        } else {
            $this->db->createCommand(
                "UPDATE activity.attempts SET state = 'EXPIRED', revision = revision + 1, updated_at = now() WHERE id = CAST(:id AS uuid)",
                [':id' => $attemptId],
            )->execute();
        }

        $this->recordTransition(
            $attemptId,
            'IN_PROGRESS',
            'EXPIRED',
            $actorPersonId,
            'deadline_exceeded',
        );
    }

    /** @param array<string, mixed> $metadata */
    public function recordTransition(
        string $attemptId,
        ?string $from,
        string $to,
        string $actorPersonId,
        string $reason,
        array $metadata = [],
    ): void {
        $this->db->createCommand(
            'INSERT INTO activity.attempt_events (attempt_id, from_state, to_state, actor_person_id, reason, metadata)
             VALUES (CAST(:aid AS uuid), :from, :to, CAST(:actor AS uuid), :reason, CAST(:meta AS jsonb))',
            [
                ':aid' => $attemptId,
                ':from' => $from,
                ':to' => $to,
                ':actor' => $actorPersonId,
                ':reason' => $reason,
                ':meta' => $metadata === [] ? '{}' : json_encode($metadata, JSON_THROW_ON_ERROR),
            ],
        )->execute();
    }
}
