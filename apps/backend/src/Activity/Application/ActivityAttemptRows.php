<?php

declare(strict_types=1);

namespace App\Activity\Application;

use Yiisoft\Db\Connection\ConnectionInterface;

/**
 * Shared attempt-row transition and deadline-finalization helpers used by the
 * attempt lifecycle and grading services.
 */
final readonly class ActivityAttemptRows
{
    public function __construct(
        private ConnectionInterface $db,
        private ActivityPluginRegistry $plugins,
    ) {}

    public function expireAttemptIfOverdue(string $orgId, string $attemptId): bool
    {
        return $this->db->transaction(function () use ($orgId, $attemptId): bool {
            $row = $this->db->createCommand(
                "SELECT a.state, a.expires_at, a.participant_person_id::text AS \"participantPersonId\",
                        a.runtime_config::text AS \"cfgJson\", a.draft_state::text AS \"exJson\",
                        a.answers::text AS \"ansJson\", a.telemetry::text AS \"telJson\",
                        i.plugin_code AS \"pluginCode\", v.passing_score_percent AS \"passingScorePercent\",
                        v.auto_publish_results AS \"autoPublishResults\"
                 FROM activity.attempts a
                 LEFT JOIN activity.items i ON i.id = a.activity_id
                 LEFT JOIN activity.versions v ON v.id = a.version_id
                 WHERE a.id = CAST(:id AS uuid) AND a.organization_id = CAST(:org AS uuid)
                   AND a.state = 'IN_PROGRESS' AND a.expires_at IS NOT NULL AND a.expires_at < now()
                 FOR UPDATE OF a",
                [':id' => $attemptId, ':org' => $orgId],
            )->queryOne();
            if (!is_array($row)) {
                return false;
            }
            return $this->expireLockedAttemptIfOverdue($attemptId, (string) $row['participantPersonId'], $row);
        });
    }

    public function expireOverdueAttemptsForParticipant(string $orgId, string $personId, string $activityId): void
    {
        $this->db->transaction(function () use ($orgId, $personId, $activityId): void {
            $rows = $this->db->createCommand(
                "SELECT a.id::text AS id, a.state, a.expires_at,
                        a.runtime_config::text AS \"cfgJson\", a.draft_state::text AS \"exJson\",
                        a.answers::text AS \"ansJson\", a.telemetry::text AS \"telJson\",
                        i.plugin_code AS \"pluginCode\", v.passing_score_percent AS \"passingScorePercent\",
                        v.auto_publish_results AS \"autoPublishResults\"
                 FROM activity.attempts a
                 LEFT JOIN activity.items i ON i.id = a.activity_id
                 LEFT JOIN activity.versions v ON v.id = a.version_id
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
                $this->expireLockedAttemptIfOverdue($attId, $personId, ActivityPayload::assoc($row));
            }
        });
    }

    /** @param array<string, mixed> $row A scoped attempt row locked by the caller's transaction. */
    public function expireLockedAttemptIfOverdue(string $attemptId, string $actorPersonId, array $row): bool
    {
        $deadline = ActivityAttemptDeadline::fromStorage($row['expires_at'] ?? null);
        if (($row['state'] ?? null) !== 'IN_PROGRESS' || !$deadline->isOverdue(time())) {
            return false;
        }
        $this->finalizeExpiredAttemptRow($attemptId, $actorPersonId, $row);
        return true;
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
        $plugin = null;
        if ($pluginCode !== '') {
            try {
                $plugin = $this->plugins->get($pluginCode);
            } catch (\Throwable) {
                $plugin = null;
            }
        }
        if ($plugin !== null && isset($row['exJson'])) {
            $cfg = ActivityPayload::decodeObject((string) ($row['cfgJson'] ?? '{}'));
            $cfg['passingScorePercent'] = (int) ($row['passingScorePercent'] ?? $cfg['passingScorePercent'] ?? 60);
            $exercise = ActivityPayload::decodeObject((string) ($row['exJson'] ?? '{}'));
            $savedAnswers = ActivityPayload::decodeObject((string) ($row['ansJson'] ?? '{}'));
            $telemetry = ActivityPayload::decodeObject((string) ($row['telJson'] ?? '{}'));
            $submission = isset($savedAnswers['answers']) && is_array($savedAnswers['answers'])
                ? $savedAnswers
                : ['answers' => $savedAnswers];

            $eval = $plugin->evaluate($cfg, $exercise, $submission, $telemetry);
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
                "UPDATE activity.attempts SET state = 'EXPIRED', updated_at = now() WHERE id = CAST(:id AS uuid)",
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
